<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Services\AllocationCalculationService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\CreditBalanceStatus;
use App\Domain\Receivable\Enums\CreditBalanceType;
use App\Domain\Receivable\Enums\CreditLedgerEventType;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentMethod;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\CreditBalanceNotFoundException;
use App\Domain\Receivable\Exceptions\CreditBalanceSelfApplicationException;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\InsufficientCreditBalanceException;
use App\Domain\Receivable\Exceptions\InsufficientOutstandingAmountException;
use App\Domain\Receivable\Exceptions\InsufficientReceiptBalanceException;
use App\Domain\Receivable\Exceptions\InvalidCreditBalanceUsageException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Exceptions\PaymentReceiptSelfApprovalException;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\CreditBalanceLedgerEntry;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CreditBalanceService
{
    public function __construct(
        protected JournalPostingService $postingService,
        protected FiscalPeriodService $fiscalPeriodService,
        protected ReceivableSubledgerService $subledgerService,
        protected AccountMappingResolver $accountResolver,
        protected ReceivableSubjectValidator $subjectValidator,
        protected UnappliedCashGlVerifier $unappliedGlVerifier
    ) {}

    /**
     * Reserves a collision-safe credit balance number under Canonical Lock Order Level 3
     * (counterparty_credit_balances) strictly before acquiring Level 4–6 locks.
     */
    public function reserveCreditNumber(int $organizationId, string $dateStr): string
    {
        return $this->generateCreditNumber($organizationId, $dateStr);
    }

    /**
     * Records a new CounterpartyCreditBalance generated from an overpayment allocation.
     * Intended to run inside the same DB transaction as PaymentAllocationEngine::allocate().
     */
    public function recordFromOverpayment(
        PaymentReceipt $receipt,
        Receivable $invoice,
        ReceivableAllocation $allocation,
        Money $overpaymentAmount,
        string $creditDate,
        ?int $journalEntryId,
        User $actor,
        bool $sourceAlreadyInGl = false,
        ?string $notes = null,
        ?string $preGeneratedCreditNumber = null
    ): CounterpartyCreditBalance {
        if (! $overpaymentAmount->isPositive()) {
            throw new InvalidArgumentException('Nominal overpayment untuk saldo kredit harus lebih besar dari Rp 0,00.');
        }

        $orgId = (int) $receipt->organization_id;

        // Prevent duplicate credit balance for the same allocation
        $existing = CounterpartyCreditBalance::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('source_allocation_id', $allocation->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $creditNumber = $preGeneratedCreditNumber ?? $this->generateCreditNumber($orgId, $creditDate);
        $amountStr = $overpaymentAmount->getAmount();

        $credit = CounterpartyCreditBalance::create([
            'organization_id' => $orgId,
            'counterparty_id' => $invoice->counterparty_id,
            'credit_number' => $creditNumber,
            'credit_type' => CreditBalanceType::OVERPAYMENT_CREDIT,
            'source_payment_receipt_id' => $receipt->id,
            'source_bank_transaction_id' => $receipt->bank_transaction_id,
            'source_business_transaction_id' => $receipt->business_transaction_id,
            'source_receivable_id' => $invoice->id,
            'source_allocation_id' => $allocation->id,
            'source_journal_entry_id' => $journalEntryId,
            'currency' => $receipt->currency ?? 'IDR',
            'original_amount' => $amountStr,
            'applied_amount' => '0.00',
            'reversed_amount' => '0.00',
            'available_amount' => $amountStr,
            'status' => CreditBalanceStatus::AVAILABLE,
            'credit_date' => $creditDate,
            'notes' => $notes ?? "Saldo kredit kelebihan pembayaran dari {$receipt->receipt_number} atas tagihan {$invoice->receivable_number}",
            'metadata' => [
                'source_already_in_gl' => $sourceAlreadyInGl,
                'liability_account_code' => '2200',
                'refund_execution_policy' => 'DEFERRED_PENDING_AUTHORIZATION',
            ],
            'created_by' => $actor->id,
            'approved_by' => null,
            'approved_at' => null,
        ]);

        CreditBalanceLedgerEntry::create([
            'organization_id' => $orgId,
            'credit_balance_id' => $credit->id,
            'counterparty_id' => $invoice->counterparty_id,
            'payment_receipt_id' => $receipt->id,
            'bank_transaction_id' => $receipt->bank_transaction_id,
            'receivable_id' => $invoice->id,
            'receivable_allocation_id' => $allocation->id,
            'journal_entry_id' => $journalEntryId,
            'entry_date' => $creditDate,
            'event_type' => CreditLedgerEventType::OVERPAYMENT_CREATED,
            'credit_amount' => $amountStr,
            'debit_amount' => '0.00',
            'running_balance' => $amountStr,
            'currency' => $credit->currency,
            'notes' => "Pembentukan saldo kredit overpayment Rp {$amountStr} dari {$receipt->receipt_number}",
            'metadata' => [
                'source_allocation_number' => $allocation->allocation_number,
                'source_already_in_gl' => $sourceAlreadyInGl,
            ],
            'created_by' => $actor->id,
            'created_at' => now(),
        ]);

        AuditService::log(
            action: 'CREDIT_BALANCE_CREATED',
            modelType: CounterpartyCreditBalance::class,
            modelId: $credit->id,
            newValues: $credit->toArray(),
            notes: "Saldo kredit {$credit->credit_number} sebesar Rp {$amountStr} dibentuk dari overpayment {$receipt->receipt_number}",
            userId: $actor->id,
            organizationId: $orgId
        );

        return $credit->fresh(['counterparty', 'sourcePaymentReceipt', 'sourceReceivable', 'ledgerEntries']);
    }

    /**
     * Parks unallocated funds from a verified PaymentReceipt into a CounterpartyCreditBalance (Account 2200).
     * Never double-debits Bank when the source receipt is already posted in GL Account 2200.
     */
    public function recordFromUnappliedReceipt(
        int $paymentReceiptId,
        int $counterpartyId,
        string $amount,
        User $actor,
        ?string $creditDate = null,
        ?string $notes = null,
        ?string $idempotencyKey = null
    ): CounterpartyCreditBalance {
        return DB::transaction(function () use ($paymentReceiptId, $counterpartyId, $amount, $actor, $creditDate, $notes, $idempotencyKey) {
            $requested = Money::of($amount);
            if (! $requested->isPositive()) {
                throw new InvalidArgumentException('Nominal saldo kredit harus lebih besar dari Rp 0,00.');
            }

            // Non-locking probe so Level 0 fiscal_periods lock precedes Level 1 payment_receipts (P21.3 order)
            $probeReceipt = PaymentReceipt::withoutGlobalScopes()->find($paymentReceiptId);
            if (! $probeReceipt) {
                throw new PaymentReceiptNotFoundException($paymentReceiptId);
            }

            $orgId = (int) $probeReceipt->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            $effectiveDate = $creditDate ?? $probeReceipt->receipt_date->format('Y-m-d');

            // Canonical Lock Order Level 0: fiscal_periods (with FOR UPDATE against TOCTOU)
            $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveDate, $orgId, lockForUpdate: true);

            // Canonical Lock Order Level 1: payment_receipts
            $receipt = PaymentReceipt::withoutGlobalScopes()
                ->where('id', $paymentReceiptId)
                ->lockForUpdate()
                ->firstOrFail();

            // DEC-P214-02: Unverified non-cash transfers cannot be parked into GL Account 2200
            if ($receipt->payment_method !== PaymentMethod::CASH && $receipt->bank_transaction_id === null) {
                throw new InvalidCreditBalanceUsageException(
                    "Bukti penerimaan transfer bank {$receipt->receipt_number} belum terhubung ke mutasi bank Cash-In yang terverifikasi (DEC-P214-02)."
                );
            }
            if ($receipt->bank_transaction_id !== null) {
                $bankTx = BankTransaction::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('id', $receipt->bank_transaction_id)
                    ->first();
                if (! $bankTx || ! $bankTx->isCashIn()) {
                    throw new InvalidCreditBalanceUsageException(
                        "Mutasi bank #{$receipt->bank_transaction_id} pada {$receipt->receipt_number} tidak valid atau bukan Cash-In."
                    );
                }
            }

            // Idempotency check with strict parameter verification (M-03)
            if ($idempotencyKey !== null) {
                $existingEntry = CreditBalanceLedgerEntry::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingEntry) {
                    $existingCredit = CounterpartyCreditBalance::withoutGlobalScopes()
                        ->with(['counterparty', 'sourcePaymentReceipt', 'ledgerEntries'])
                        ->findOrFail($existingEntry->credit_balance_id);

                    if (
                        (int) $existingCredit->source_payment_receipt_id !== $paymentReceiptId
                        || (int) $existingCredit->counterparty_id !== $counterpartyId
                        || bccomp((string) $existingCredit->original_amount, $requested->getAmount(), 2) !== 0
                    ) {
                        throw new InvalidCreditBalanceUsageException(
                            "Idempotency-Key '{$idempotencyKey}' sudah digunakan untuk parameter saldo kredit yang berbeda."
                        );
                    }

                    return $existingCredit;
                }
            }

            // Maker-Checker guard (DEC-002): Fail-closed, tenant-scoped, NO SuperAdmin bypass, NO cross-tenant fallback
            $draftMaker = $this->resolveJournalMaker($receipt->created_by, $orgId, $actor, forReceipt: true);

            // Validate counterparty is active ROLE_SCHOOL in same tenant
            $counterparty = Counterparty::withoutGlobalScopes()->find($counterpartyId);
            if (! $counterparty) {
                throw new InvalidArgumentException("Lembaga / Counterparty #{$counterpartyId} tidak ditemukan.");
            }
            $this->subjectValidator->validate($counterparty, $orgId);

            if ($receipt->counterparty_id && (int) $receipt->counterparty_id !== $counterpartyId) {
                throw new InvalidCreditBalanceUsageException(
                    "Bukti penerimaan {$receipt->receipt_number} sudah terikat pada lembaga #{$receipt->counterparty_id}, tidak dapat dialihkan ke #{$counterpartyId}."
                );
            }

            $availableReceipt = Money::of($receipt->unallocated_amount);
            if ($requested->isGreaterThan($availableReceipt)) {
                throw new InsufficientReceiptBalanceException(
                    $requested->getAmount(),
                    $availableReceipt->getAmount(),
                    $receipt->receipt_number
                );
            }

            // Verify via actual posted GL journal lines whether source is already posted to Account 2200
            $glSourceState = $this->unappliedGlVerifier->assertValidGlSourceForAllocation($receipt, $orgId);
            $sourceAlreadyInGl = $glSourceState['is_posted_in_2200'];
            $journalEntryId = $glSourceState['journal_entry_id'] ?? $receipt->gl_journal_entry_id;

            // Canonical Lock Order Level 3: counterparty_credit_balances
            $creditNumber = $this->generateCreditNumber($orgId, $effectiveDate);

            if (! $sourceAlreadyInGl) {
                // Condition A: Cash not yet posted in GL -> Dr Bank (1120) / Cr Unapplied Cash (2200)
                $bankCoa = $this->accountResolver->resolveBankAccount($receipt->bank_account_id, $orgId);
                $unappliedCoa = $this->accountResolver->resolveUnappliedCashAccount($orgId);

                $draft = $this->postingService->createDraft([
                    'organization_id' => $orgId,
                    'entry_date' => $effectiveDate,
                    'entry_type' => JournalEntry::TYPE_RECEIPT,
                    'reference' => $receipt->receipt_number,
                    'description' => "Pencatatan Titipan Kas / Saldo Kredit {$counterparty->name} dari {$receipt->receipt_number}",
                    'lines' => [
                        [
                            'account_id' => $bankCoa->id,
                            'debit' => $requested->getAmount(),
                            'credit' => '0.00',
                            'description' => "Penerimaan dana titipan kas {$receipt->receipt_number}",
                            'bank_account_id' => $receipt->bank_account_id,
                            'counterparty_id' => $counterparty->id,
                        ],
                        [
                            'account_id' => $unappliedCoa->id,
                            'debit' => '0.00',
                            'credit' => $requested->getAmount(),
                            'description' => "Liabilitas titipan kas lembaga {$counterparty->name}",
                            'counterparty_id' => $counterparty->id,
                        ],
                    ],
                ], $draftMaker);

                $posted = $this->postingService->post($draft, $actor);
                $journalEntryId = $posted->id;
            }

            $amountStr = $requested->getAmount();

            $credit = CounterpartyCreditBalance::create([
                'organization_id' => $orgId,
                'counterparty_id' => $counterparty->id,
                'credit_number' => $creditNumber,
                'credit_type' => CreditBalanceType::UNAPPLIED_CREDIT,
                'source_payment_receipt_id' => $receipt->id,
                'source_bank_transaction_id' => $receipt->bank_transaction_id,
                'source_business_transaction_id' => $receipt->business_transaction_id,
                'source_journal_entry_id' => $journalEntryId,
                'currency' => $receipt->currency ?? 'IDR',
                'original_amount' => $amountStr,
                'applied_amount' => '0.00',
                'reversed_amount' => '0.00',
                'available_amount' => $amountStr,
                'status' => CreditBalanceStatus::AVAILABLE,
                'credit_date' => $effectiveDate,
                'notes' => $notes ?? "Saldo kredit dana belum teralokasi dari {$receipt->receipt_number}",
                'metadata' => [
                    'source_already_in_gl' => $sourceAlreadyInGl,
                    'liability_account_code' => '2200',
                    'refund_execution_policy' => 'DEFERRED_PENDING_AUTHORIZATION',
                ],
                'created_by' => $actor->id,
                'approved_by' => null,
                'approved_at' => null,
            ]);

            if (! $sourceAlreadyInGl && $journalEntryId) {
                JournalEntrySource::create([
                    'organization_id' => $orgId,
                    'journal_entry_id' => $journalEntryId,
                    'source_type' => 'credit_balance',
                    'source_id' => $credit->id,
                    'business_transaction_id' => $receipt->business_transaction_id,
                    'leg_role' => JournalEntrySource::ROLE_PRIMARY,
                ]);
            }

            CreditBalanceLedgerEntry::create([
                'organization_id' => $orgId,
                'credit_balance_id' => $credit->id,
                'counterparty_id' => $counterparty->id,
                'payment_receipt_id' => $receipt->id,
                'bank_transaction_id' => $receipt->bank_transaction_id,
                'journal_entry_id' => $journalEntryId,
                'entry_date' => $effectiveDate,
                'event_type' => CreditLedgerEventType::UNAPPLIED_CREDIT_CREATED,
                'credit_amount' => $amountStr,
                'debit_amount' => '0.00',
                'running_balance' => $amountStr,
                'currency' => $credit->currency,
                'idempotency_key' => $idempotencyKey,
                'notes' => "Pembentukan saldo kredit titipan Rp {$amountStr} dari {$receipt->receipt_number}",
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            // Update receipt balances
            $newOverpayment = Money::of($receipt->overpayment_amount)->add($requested);
            $newUnallocated = $availableReceipt->subtract($requested);
            $receipt->counterparty_id = $counterparty->id;
            $receipt->overpayment_amount = $newOverpayment->getAmount();
            $receipt->unallocated_amount = $newUnallocated->getAmount();
            $receipt->review_reason = null;
            $receipt->status = $newUnallocated->isZero()
                ? PaymentReceiptStatus::ALLOCATED
                : PaymentReceiptStatus::PARTIALLY_ALLOCATED;
            $receipt->confirmed_by = $actor->id;
            $receipt->confirmed_at = now();
            $receipt->save();

            AuditService::log(
                action: 'UNAPPLIED_CREDIT_BALANCE_CREATED',
                modelType: CounterpartyCreditBalance::class,
                modelId: $credit->id,
                newValues: $credit->toArray(),
                notes: "Saldo kredit titipan {$credit->credit_number} sebesar Rp {$amountStr} dicatat dari {$receipt->receipt_number}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $credit->fresh(['counterparty', 'sourcePaymentReceipt', 'ledgerEntries']);
        });
    }

    /**
     * Explicitly approves a CounterpartyCreditBalance enforcing strict Maker-Checker (DEC-002).
     * Creator (created_by) is strictly prohibited from approving their own credit balance.
     */
    public function approve(int $creditBalanceId, User $approver): CounterpartyCreditBalance
    {
        return DB::transaction(function () use ($creditBalanceId, $approver) {
            $credit = CounterpartyCreditBalance::withoutGlobalScopes()
                ->where('id', $creditBalanceId)
                ->lockForUpdate()
                ->first();

            if (! $credit) {
                throw new CreditBalanceNotFoundException($creditBalanceId);
            }

            $orgId = (int) $credit->organization_id;
            $this->assertTenantAndActiveActor($approver, $orgId);

            if ($credit->created_by === null) {
                throw new InactiveActorException(
                    "Identitas pembuat saldo kredit {$credit->credit_number} (created_by) tidak tersedia; persetujuan ditolak (DEC-002)."
                );
            }

            if ((int) $credit->created_by === (int) $approver->id) {
                throw new CreditBalanceSelfApplicationException($approver->id);
            }

            if ($credit->status === CreditBalanceStatus::REVERSED) {
                throw new InvalidCreditBalanceUsageException(
                    "Saldo kredit {$credit->credit_number} berstatus REVERSED dan tidak dapat disetujui."
                );
            }

            if ($credit->approved_by !== null) {
                return $credit->fresh(['counterparty', 'sourcePaymentReceipt', 'ledgerEntries']);
            }

            $this->assertLedgerSynchronized($credit);

            $credit->approved_by = $approver->id;
            $credit->approved_at = now();
            $credit->save();

            AuditService::log(
                action: 'CREDIT_BALANCE_APPROVED',
                modelType: CounterpartyCreditBalance::class,
                modelId: $credit->id,
                newValues: [
                    'approved_by' => $approver->id,
                    'approved_at' => $credit->approved_at?->toIso8601String(),
                ],
                notes: "Saldo kredit {$credit->credit_number} disetujui oleh Checker User #{$approver->id}",
                userId: $approver->id,
                organizationId: $orgId
            );

            return $credit->fresh(['counterparty', 'sourcePaymentReceipt', 'ledgerEntries']);
        });
    }

    /**
     * Applies an authorized CounterpartyCreditBalance against an eligible invoice of the same counterparty.
     * Posts Dr 2200 (Unapplied Cash) / Cr 1210 (Piutang Madrasah) with ZERO Bank debit.
     */
    public function applyToInvoice(ApplyCreditBalanceDTO $dto, User $actor): ReceivableAllocation
    {
        return DB::transaction(function () use ($dto, $actor) {
            $requested = Money::of($dto->amount);
            if (! $requested->isPositive()) {
                throw new InvalidCreditBalanceUsageException('Nominal penggunaan saldo kredit harus lebih besar dari Rp 0,00.');
            }

            // Non-locking probes so row locks are acquired strictly in canonical deadlock-free order:
            // Level 0: fiscal_periods -> Level 2: receivables -> Level 3: counterparty_credit_balances -> Level 4: receivable_allocations -> Level 5: receivable_ledger_entries -> Level 6: allocation_entitlements
            $probeInvoice = Receivable::withoutGlobalScopes()->find($dto->invoiceId);
            if (! $probeInvoice) {
                throw new InvalidArgumentException("Tagihan / Invoice #{$dto->invoiceId} tidak ditemukan.");
            }

            $probeCredit = CounterpartyCreditBalance::withoutGlobalScopes()->find($dto->creditBalanceId);
            if (! $probeCredit) {
                throw new CreditBalanceNotFoundException($dto->creditBalanceId);
            }

            $orgId = (int) $probeCredit->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Idempotency replay check
            if ($dto->idempotencyKey !== null) {
                $existingAlloc = ReceivableAllocation::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('idempotency_key', $dto->idempotencyKey)
                    ->first();

                if ($existingAlloc) {
                    if (
                        (int) $existingAlloc->credit_balance_id !== (int) $probeCredit->id
                        || (int) $existingAlloc->receivable_id !== (int) $probeInvoice->id
                        || bccomp((string) $existingAlloc->amount, $requested->getAmount(), 2) !== 0
                    ) {
                        throw new InvalidCreditBalanceUsageException(
                            "Idempotency-Key '{$dto->idempotencyKey}' sudah digunakan untuk parameter penggunaan kredit yang berbeda."
                        );
                    }

                    return $existingAlloc->fresh(['receivable', 'creditBalance', 'journalEntry']);
                }
            }

            // Cross-tenant check between credit balance and invoice
            if ((int) $probeInvoice->organization_id !== $orgId) {
                throw new CrossTenantPaymentAllocationException(
                    "Invoice #{$probeInvoice->id} berada di organisasi #{$probeInvoice->organization_id}, sedangkan saldo kredit #{$probeCredit->id} berada di organisasi #{$orgId}."
                );
            }

            $applicationDate = $dto->applicationDate ?? now()->format('Y-m-d');

            // Canonical Lock Order Level 0: fiscal_periods (with FOR UPDATE against TOCTOU & Fund-domain deadlocks)
            $this->fiscalPeriodService->ensureDateInOpenPeriod($applicationDate, $orgId, lockForUpdate: true);

            // Canonical Lock Order Level 2: receivables -> Level 3: counterparty_credit_balances
            $invoice = Receivable::withoutGlobalScopes()
                ->where('id', $dto->invoiceId)
                ->lockForUpdate()
                ->firstOrFail();

            $credit = CounterpartyCreditBalance::withoutGlobalScopes()
                ->where('id', $dto->creditBalanceId)
                ->lockForUpdate()
                ->firstOrFail();

            // Re-check idempotency under lock in case a concurrent worker committed while we waited
            if ($dto->idempotencyKey !== null) {
                $existingAlloc = ReceivableAllocation::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('idempotency_key', $dto->idempotencyKey)
                    ->first();
                if ($existingAlloc) {
                    return $existingAlloc->fresh(['receivable', 'creditBalance', 'journalEntry']);
                }
            }

            // Maker-Checker guard (DEC-002): Fail-closed, tenant-scoped, NO SuperAdmin bypass, NO cross-tenant fallback
            $draftMaker = $this->resolveJournalMaker($credit->created_by, $orgId, $actor, forReceipt: false);

            // Mandatory prior explicit approval by distinct Checker before applying credit balance (M-05 / Governance 2A)
            if ($credit->approved_by === null || $credit->approved_at === null) {
                throw new InvalidCreditBalanceUsageException(
                    "Saldo kredit {$credit->credit_number} belum disetujui secara eksplisit oleh Checker. Jalankan persetujuan (POST /api/v1/credit-balances/{$credit->id}/approve) terlebih dahulu sebelum penggunaan."
                );
            }

            // Counterparty isolation: credit balance cannot be transferred to another school
            if ((int) $credit->counterparty_id !== (int) $invoice->counterparty_id) {
                throw new InvalidCreditBalanceUsageException(
                    "Saldo kredit milik lembaga #{$credit->counterparty_id} tidak dapat digunakan untuk tagihan milik lembaga #{$invoice->counterparty_id}."
                );
            }

            // Currency guard
            if ($credit->currency !== 'IDR') {
                throw new InvalidCreditBalanceUsageException("Mata uang saldo kredit '{$credit->currency}' tidak didukung.");
            }

            // Credit status & available balance check
            if (! $credit->hasAvailableBalance()) {
                throw new InvalidCreditBalanceUsageException(
                    "Saldo kredit {$credit->credit_number} berstatus '{$credit->status->value}' dan tidak memiliki saldo tersedia."
                );
            }

            // Single Source of Truth verification: available balance MUST match append-only credit_balance_ledger_entries
            $availableCredit = $this->assertLedgerSynchronized($credit);
            if ($requested->isGreaterThan($availableCredit)) {
                throw new InsufficientCreditBalanceException(
                    $requested->getAmount(),
                    $availableCredit->getAmount(),
                    $credit->credit_number
                );
            }

            // Invoice eligibility & outstanding check
            $eligibleStatuses = [
                InvoiceStatus::ISSUED,
                InvoiceStatus::PARTIALLY_PAID,
                InvoiceStatus::OVERDUE,
                InvoiceStatus::OUTSTANDING,
            ];
            if (! in_array($invoice->status, $eligibleStatuses, true)) {
                throw new InvoiceNotEligibleForPaymentException(
                    $invoice->receivable_number,
                    "Status invoice adalah '{$invoice->status->value}', tidak dapat menerima penggunaan saldo kredit."
                );
            }

            $invoiceOutstanding = Money::of($invoice->outstanding_amount);
            if (! $invoiceOutstanding->isPositive() || $requested->isGreaterThan($invoiceOutstanding)) {
                throw new InsufficientOutstandingAmountException(
                    $requested->getAmount(),
                    $invoiceOutstanding->getAmount(),
                    $invoice->receivable_number
                );
            }

            // GL Posting via Single Accounting Core: Dr 2200 / Cr 1210 (ZERO Bank Debit!)
            $unappliedAccount = $this->accountResolver->resolveUnappliedCashAccount($orgId);
            $receivableAccount = $this->resolveReceivableAccountForInvoice($invoice, $orgId);
            $amountStr = $requested->getAmount();

            // Canonical Lock Order Level 4: receivable_allocations
            $allocationNumber = $this->generateAllocationNumber($orgId, $applicationDate);

            // Canonical Lock Order Level 5: receivable_ledger_entries
            $this->subledgerService->lockLatestEntry($orgId, (int) $invoice->counterparty_id);

            $journalDraft = $this->postingService->createDraft([
                'organization_id' => $orgId,
                'entry_date' => $applicationDate,
                'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
                'reference' => $credit->credit_number,
                'description' => "Penggunaan Saldo Kredit {$credit->credit_number} untuk Tagihan {$invoice->receivable_number} - {$invoice->counterparty->name}",
                'lines' => [
                    [
                        'account_id' => $unappliedAccount->id,
                        'line_number' => 1,
                        'debit' => $amountStr,
                        'credit' => '0.00',
                        'description' => "Pemakaian saldo kredit {$credit->credit_number} (Akun 2200) ke {$invoice->receivable_number}",
                        'counterparty_id' => $invoice->counterparty_id,
                    ],
                    [
                        'account_id' => $receivableAccount->id,
                        'line_number' => 2,
                        'debit' => '0.00',
                        'credit' => $amountStr,
                        'description' => "Pengurangan piutang {$invoice->receivable_number} dari saldo kredit {$credit->credit_number}",
                        'receivable_id' => $invoice->id,
                        'counterparty_id' => $invoice->counterparty_id,
                    ],
                ],
            ], $draftMaker);

            $postedJournal = $this->postingService->post($journalDraft, $actor);

            // Create ReceivableAllocation record
            $allocation = ReceivableAllocation::create([
                'organization_id' => $orgId,
                'receivable_id' => $invoice->id,
                'payment_receipt_id' => null,
                'credit_balance_id' => $credit->id,
                'business_transaction_id' => $credit->source_business_transaction_id,
                'journal_entry_id' => $postedJournal->id,
                'allocation_number' => $allocationNumber,
                'idempotency_key' => $dto->idempotencyKey,
                'allocation_date' => $applicationDate,
                'amount' => $amountStr,
                'overpayment_amount' => '0.00',
                'allocation_type' => 'credit_application',
                'status' => AllocationStatus::ALLOCATED,
                'notes' => $dto->notes ?? "Penggunaan saldo kredit {$credit->credit_number} untuk tagihan {$invoice->receivable_number}",
                'created_by' => $actor->id,
            ]);

            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $postedJournal->id,
                'source_type' => 'credit_application',
                'source_id' => $allocation->id,
                'business_transaction_id' => $credit->source_business_transaction_id,
                'leg_role' => JournalEntrySource::ROLE_PRIMARY,
            ]);

            // Append receivable subledger credit entry
            $this->subledgerService->recordPaymentAllocation(
                invoice: $invoice,
                amount: $amountStr,
                allocationDate: $applicationDate,
                referenceNumber: $credit->credit_number,
                journalEntryId: $postedJournal->id,
                actor: $actor,
                notes: "Penggunaan saldo kredit {$credit->credit_number} ke tagihan {$invoice->receivable_number}",
                allocationId: $allocation->id
            );

            // Append credit balance ledger debit entry (immutable, append-only)
            $newCreditAvailable = $availableCredit->subtract($requested);
            $newCreditApplied = Money::of($credit->applied_amount)->add($requested);

            CreditBalanceLedgerEntry::create([
                'organization_id' => $orgId,
                'credit_balance_id' => $credit->id,
                'counterparty_id' => $credit->counterparty_id,
                'payment_receipt_id' => $credit->source_payment_receipt_id,
                'bank_transaction_id' => $credit->source_bank_transaction_id,
                'receivable_id' => $invoice->id,
                'receivable_allocation_id' => $allocation->id,
                'journal_entry_id' => $postedJournal->id,
                'entry_date' => $applicationDate,
                'event_type' => CreditLedgerEventType::CREDIT_APPLIED,
                'credit_amount' => '0.00',
                'debit_amount' => $amountStr,
                'running_balance' => $newCreditAvailable->getAmount(),
                'currency' => $credit->currency,
                'idempotency_key' => $dto->idempotencyKey ? "app:{$dto->idempotencyKey}" : null,
                'notes' => "Penggunaan saldo kredit Rp {$amountStr} ke tagihan {$invoice->receivable_number}",
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            // Update credit balance projection (strictly derived from append-only ledger; explicit approval already enforced)
            $credit->applied_amount = $newCreditApplied->getAmount();
            $credit->available_amount = $newCreditAvailable->getAmount();
            $credit->status = $newCreditAvailable->isZero()
                ? CreditBalanceStatus::FULLY_APPLIED
                : CreditBalanceStatus::PARTIALLY_APPLIED;
            $credit->save();

            // Update invoice balance & status deterministically
            $newPaid = Money::of($invoice->paid_amount)->add($requested);
            $waived = Money::of($invoice->waived_amount ?? '0.00');
            $newOutstanding = Money::of($invoice->original_amount)->subtract($newPaid)->subtract($waived);
            $invoice->paid_amount = $newPaid->getAmount();
            $invoice->outstanding_amount = $newOutstanding->getAmount();
            $invoice->status = $newOutstanding->isZero() ? InvoiceStatus::PAID : InvoiceStatus::PARTIALLY_PAID;
            $invoice->save();

            // P21.3 Full-Settlement Gate: release waiting internal allocation entitlements upon LUNAS via credit balance
            if ($invoice->status === InvoiceStatus::PAID) {
                app(AllocationCalculationService::class)
                    ->releaseGatesForPaidReceivable((int) $invoice->id, $orgId);
            }

            AuditService::log(
                action: 'CREDIT_BALANCE_APPLIED_TO_INVOICE',
                modelType: ReceivableAllocation::class,
                modelId: $allocation->id,
                newValues: [
                    'allocation' => $allocation->toArray(),
                    'credit_balance_id' => $credit->id,
                    'credit_remaining_available' => $credit->available_amount,
                    'invoice_remaining_outstanding' => $invoice->outstanding_amount,
                ],
                notes: "Saldo kredit {$credit->credit_number} sebesar Rp {$amountStr} digunakan untuk {$invoice->receivable_number}. Jurnal: {$postedJournal->entry_number}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $allocation->fresh(['receivable', 'creditBalance', 'journalEntry']);
        });
    }

    /**
     * Restores a credit balance when a credit-application allocation is reversed.
     * Intended to run inside PaymentAllocationEngine::reverse() transaction with locks already held.
     */
    public function reverseApplication(
        CounterpartyCreditBalance $lockedCredit,
        ReceivableAllocation $lockedAllocation,
        string $reversalDate,
        ?int $reversalJournalId,
        string $reason,
        User $actor
    ): CounterpartyCreditBalance {
        $ledgerAvailable = $this->assertLedgerSynchronized($lockedCredit);
        $amount = Money::of($lockedAllocation->amount);
        $newApplied = Money::of($lockedCredit->applied_amount)->subtract($amount);
        if ($newApplied->isNegative()) {
            $newApplied = Money::zero();
        }
        $newAvailable = $ledgerAvailable->add($amount);

        CreditBalanceLedgerEntry::create([
            'organization_id' => $lockedCredit->organization_id,
            'credit_balance_id' => $lockedCredit->id,
            'counterparty_id' => $lockedCredit->counterparty_id,
            'payment_receipt_id' => $lockedCredit->source_payment_receipt_id,
            'bank_transaction_id' => $lockedCredit->source_bank_transaction_id,
            'receivable_id' => $lockedAllocation->receivable_id,
            'receivable_allocation_id' => $lockedAllocation->id,
            'journal_entry_id' => $reversalJournalId,
            'entry_date' => $reversalDate,
            'event_type' => CreditLedgerEventType::CREDIT_APPLICATION_REVERSED,
            'credit_amount' => $amount->getAmount(),
            'debit_amount' => '0.00',
            'running_balance' => $newAvailable->getAmount(),
            'currency' => $lockedCredit->currency,
            'notes' => "Pembalikan penggunaan saldo kredit {$lockedAllocation->allocation_number}: {$reason}",
            'created_by' => $actor->id,
            'created_at' => now(),
        ]);

        $lockedCredit->applied_amount = $newApplied->getAmount();
        $lockedCredit->available_amount = $newAvailable->getAmount();
        $lockedCredit->status = $newApplied->isZero()
            ? CreditBalanceStatus::AVAILABLE
            : CreditBalanceStatus::PARTIALLY_APPLIED;
        $lockedCredit->save();

        AuditService::log(
            action: 'CREDIT_BALANCE_APPLICATION_REVERSED',
            modelType: CounterpartyCreditBalance::class,
            modelId: $lockedCredit->id,
            newValues: $lockedCredit->toArray(),
            notes: "Saldo kredit {$lockedCredit->credit_number} dipulihkan sebesar Rp {$amount->getAmount()} akibat pembalikan alokasi #{$lockedAllocation->id}",
            userId: $actor->id,
            organizationId: $lockedCredit->organization_id
        );

        return $lockedCredit;
    }

    /**
     * Reverses an unused overpayment credit balance when its originating allocation is reversed.
     */
    public function reverseUnusedCredit(
        CounterpartyCreditBalance $lockedCredit,
        string $reversalDate,
        ?int $reversalJournalId,
        string $reason,
        User $actor
    ): CounterpartyCreditBalance {
        if (Money::of($lockedCredit->applied_amount)->isPositive()) {
            throw new InvalidCreditBalanceUsageException(
                "Saldo kredit {$lockedCredit->credit_number} sudah digunakan sebesar Rp {$lockedCredit->applied_amount}. Balikkan alokasi penggunaan kredit terlebih dahulu sebelum membalik alokasi sumber."
            );
        }

        if ($lockedCredit->status === CreditBalanceStatus::REVERSED) {
            return $lockedCredit;
        }

        $available = $this->assertLedgerSynchronized($lockedCredit);

        CreditBalanceLedgerEntry::create([
            'organization_id' => $lockedCredit->organization_id,
            'credit_balance_id' => $lockedCredit->id,
            'counterparty_id' => $lockedCredit->counterparty_id,
            'payment_receipt_id' => $lockedCredit->source_payment_receipt_id,
            'bank_transaction_id' => $lockedCredit->source_bank_transaction_id,
            'receivable_id' => $lockedCredit->source_receivable_id,
            'receivable_allocation_id' => $lockedCredit->source_allocation_id,
            'journal_entry_id' => $reversalJournalId,
            'entry_date' => $reversalDate,
            'event_type' => CreditLedgerEventType::CREDIT_REVERSED,
            'credit_amount' => '0.00',
            'debit_amount' => $available->getAmount(),
            'running_balance' => '0.00',
            'currency' => $lockedCredit->currency,
            'notes' => "Pembalikan saldo kredit {$lockedCredit->credit_number}: {$reason}",
            'created_by' => $actor->id,
            'created_at' => now(),
        ]);

        $lockedCredit->reversed_amount = Money::of($lockedCredit->reversed_amount)->add($available)->getAmount();
        $lockedCredit->available_amount = '0.00';
        $lockedCredit->status = CreditBalanceStatus::REVERSED;
        $lockedCredit->save();

        AuditService::log(
            action: 'CREDIT_BALANCE_REVERSED',
            modelType: CounterpartyCreditBalance::class,
            modelId: $lockedCredit->id,
            newValues: $lockedCredit->toArray(),
            notes: "Saldo kredit {$lockedCredit->credit_number} dibalikkan penuh sebesar Rp {$available->getAmount()}",
            userId: $actor->id,
            organizationId: $lockedCredit->organization_id
        );

        return $lockedCredit;
    }

    /**
     * Reverses an unused UNAPPLIED_CREDIT balance, restoring its source PaymentReceipt
     * and reversing the GL journal if created under Condition A.
     */
    public function reverseUnappliedCredit(
        int $creditBalanceId,
        string $reason,
        User $actor,
        ?string $reversalDate = null
    ): CounterpartyCreditBalance {
        return DB::transaction(function () use ($creditBalanceId, $reason, $actor, $reversalDate) {
            $probe = CounterpartyCreditBalance::withoutGlobalScopes()->find($creditBalanceId);
            if (! $probe) {
                throw new CreditBalanceNotFoundException($creditBalanceId);
            }

            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order: Level 1 (payment_receipts) -> Level 3 (counterparty_credit_balances) -> Level 6 (fiscal_periods)
            $receipt = $probe->source_payment_receipt_id
                ? PaymentReceipt::withoutGlobalScopes()->where('id', $probe->source_payment_receipt_id)->lockForUpdate()->first()
                : null;

            $lockedCredit = CounterpartyCreditBalance::withoutGlobalScopes()
                ->where('id', $creditBalanceId)
                ->lockForUpdate()
                ->firstOrFail();

            // Maker-Checker guard (DEC-002): Creator cannot self-reverse their own unapplied credit
            if ($lockedCredit->created_by === null) {
                throw new InactiveActorException(
                    "Identitas pembuat saldo kredit {$lockedCredit->credit_number} (created_by) tidak tersedia; pembalikan ditolak (DEC-002)."
                );
            }

            if ((int) $lockedCredit->created_by === (int) $actor->id) {
                throw new CreditBalanceSelfApplicationException($actor->id);
            }

            if ($lockedCredit->credit_type !== CreditBalanceType::UNAPPLIED_CREDIT) {
                throw new InvalidCreditBalanceUsageException(
                    "Saldo kredit {$lockedCredit->credit_number} berasal dari overpayment alokasi. Balikkan melalui pembalikan alokasi sumber #{$lockedCredit->source_allocation_id}."
                );
            }

            if ($lockedCredit->status === CreditBalanceStatus::REVERSED) {
                throw new InvalidCreditBalanceUsageException(
                    "Saldo kredit {$lockedCredit->credit_number} telah dibalikkan sebelumnya."
                );
            }

            if (Money::of($lockedCredit->applied_amount)->isPositive()) {
                throw new InvalidCreditBalanceUsageException(
                    "Saldo kredit {$lockedCredit->credit_number} sudah digunakan sebesar Rp {$lockedCredit->applied_amount}. Balikkan alokasi penggunaan kredit terlebih dahulu."
                );
            }

            $effectiveDate = $reversalDate ?? $lockedCredit->credit_date->format('Y-m-d');
            $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveDate, $orgId, lockForUpdate: true);

            $available = $this->assertLedgerSynchronized($lockedCredit);

            // Reverse Condition A GL journal (Dr 1120 / Cr 2200) if created by recordFromUnappliedReceipt()
            $reversalJournalId = null;
            $sourceAlreadyInGl = (bool) ($lockedCredit->metadata['source_already_in_gl'] ?? false);
            if (! $sourceAlreadyInGl && $lockedCredit->source_journal_entry_id) {
                $journal = JournalEntry::withoutGlobalScopes()->find($lockedCredit->source_journal_entry_id);
                if ($journal && ! $journal->isReversed() && $journal->isPosted()) {
                    $reversalJournal = $this->postingService->reverse(
                        $journal,
                        $actor,
                        $effectiveDate,
                        "Pembalikan saldo kredit titipan {$lockedCredit->credit_number}: {$reason}"
                    );
                    $reversalJournalId = $reversalJournal->id;
                }
            }

            $this->reverseUnusedCredit(
                lockedCredit: $lockedCredit,
                reversalDate: $effectiveDate,
                reversalJournalId: $reversalJournalId,
                reason: $reason,
                actor: $actor
            );

            // Restore PaymentReceipt balance cleanly
            if ($receipt) {
                $newOverpay = Money::of($receipt->overpayment_amount)->subtract($available);
                if ($newOverpay->isNegative()) {
                    $newOverpay = Money::zero();
                }
                $newUnalloc = Money::of($receipt->unallocated_amount)->add($available);
                $receiptTotal = Money::of($receipt->amount);
                if ($newUnalloc->isGreaterThan($receiptTotal)) {
                    $newUnalloc = $receiptTotal;
                }

                $receipt->overpayment_amount = $newOverpay->getAmount();
                $receipt->unallocated_amount = $newUnalloc->getAmount();
                $receipt->status = $newUnalloc->equals($receiptTotal)
                    ? ($receipt->counterparty_id ? PaymentReceiptStatus::IDENTIFIED : PaymentReceiptStatus::RECEIVED)
                    : PaymentReceiptStatus::PARTIALLY_ALLOCATED;
                $receipt->save();
            }

            return $lockedCredit->fresh(['counterparty', 'sourcePaymentReceipt', 'ledgerEntries']);
        });
    }

    /**
     * Reconstructs available balance strictly from append-only credit_balance_ledger_entries
     * effective on or before $asOfDate (point-in-time Account 2200 credit subledger correctness).
     */
    public function reconstructAvailableBalance(CounterpartyCreditBalance $credit, ?string $asOfDate = null): string
    {
        $query = CreditBalanceLedgerEntry::withoutGlobalScopes()
            ->with('journalEntry:id,status')
            ->where('organization_id', (int) $credit->organization_id)
            ->where('credit_balance_id', $credit->id)
            ->orderBy('entry_date')
            ->orderBy('id');

        if ($asOfDate !== null) {
            $query->where('entry_date', '<=', $asOfDate);
        }

        $credits = '0.00';
        $debits = '0.00';

        foreach ($query->get() as $entry) {
            if ($entry->journalEntry && $entry->journalEntry->status === JournalEntry::STATUS_DRAFT) {
                continue;
            }
            $credits = bcadd($credits, (string) $entry->credit_amount, 2);
            $debits = bcadd($debits, (string) $entry->debit_amount, 2);
        }

        $balance = bcsub($credits, $debits, 2);

        return bccomp($balance, '0.00', 2) < 0 ? '0.00' : $balance;
    }

    /**
     * Reconstructs historical Account 2200 counterparty credit balance as of a cutoff date,
     * derived strictly from append-only credit_balance_ledger_entries with entry_date <= $asOfDate.
     *
     * @return array{
     *     organization_id: int,
     *     counterparty_id: int,
     *     as_of_date: string,
     *     overpayment_credit_as_of: string,
     *     unapplied_credit_as_of: string,
     *     total_available_credit_as_of: string,
     *     credits: list<array{credit_balance_id: int, credit_number: string, credit_type: string, available_as_of: string}>
     * }
     */
    public function reconstructCounterpartyCreditBalanceAsOf(int $organizationId, int $counterpartyId, string $asOfDate): array
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Cross-tenant access denied for organization #{$organizationId}.");
        }

        $entries = CreditBalanceLedgerEntry::withoutGlobalScopes()
            ->with(['creditBalance:id,credit_number,credit_type', 'journalEntry:id,status'])
            ->where('organization_id', $organizationId)
            ->where('counterparty_id', $counterpartyId)
            ->where('entry_date', '<=', $asOfDate)
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        $byCredit = [];
        foreach ($entries as $entry) {
            if ($entry->journalEntry && $entry->journalEntry->status === JournalEntry::STATUS_DRAFT) {
                continue;
            }
            $cbId = (int) $entry->credit_balance_id;
            if (! isset($byCredit[$cbId])) {
                $byCredit[$cbId] = [
                    'credit_balance_id' => $cbId,
                    'credit_number' => $entry->creditBalance?->credit_number ?? "CRD-{$cbId}",
                    'credit_type' => $entry->creditBalance?->credit_type?->value ?? CreditBalanceType::OVERPAYMENT_CREDIT->value,
                    'credits' => '0.00',
                    'debits' => '0.00',
                ];
            }
            $byCredit[$cbId]['credits'] = bcadd($byCredit[$cbId]['credits'], (string) $entry->credit_amount, 2);
            $byCredit[$cbId]['debits'] = bcadd($byCredit[$cbId]['debits'], (string) $entry->debit_amount, 2);
        }

        $overpaymentTotal = '0.00';
        $unappliedTotal = '0.00';
        $totalAvailable = '0.00';
        $details = [];

        foreach ($byCredit as $row) {
            $bal = bcsub($row['credits'], $row['debits'], 2);
            if (bccomp($bal, '0.00', 2) <= 0) {
                continue;
            }
            $totalAvailable = bcadd($totalAvailable, $bal, 2);
            if ($row['credit_type'] === CreditBalanceType::OVERPAYMENT_CREDIT->value) {
                $overpaymentTotal = bcadd($overpaymentTotal, $bal, 2);
            } else {
                $unappliedTotal = bcadd($unappliedTotal, $bal, 2);
            }
            $details[] = [
                'credit_balance_id' => $row['credit_balance_id'],
                'credit_number' => $row['credit_number'],
                'credit_type' => $row['credit_type'],
                'available_as_of' => $bal,
            ];
        }

        return [
            'organization_id' => $organizationId,
            'counterparty_id' => $counterpartyId,
            'as_of_date' => $asOfDate,
            'overpayment_credit_as_of' => $overpaymentTotal,
            'unapplied_credit_as_of' => $unappliedTotal,
            'total_available_credit_as_of' => $totalAvailable,
            'credits' => $details,
        ];
    }

    /**
     * Enforces single-source-of-truth invariant: cached projection on counterparty_credit_balances
     * MUST equal the balance reconstructed from immutable credit_balance_ledger_entries.
     */
    private function assertLedgerSynchronized(CounterpartyCreditBalance $lockedCredit): Money
    {
        $ledgerAvailable = $this->reconstructAvailableBalance($lockedCredit);
        $cachedAvailable = Money::of($lockedCredit->available_amount)->getAmount();

        if (bccomp($ledgerAvailable, $cachedAvailable, 2) !== 0) {
            throw new InvalidCreditBalanceUsageException(
                "Inkonsistensi saldo kredit {$lockedCredit->credit_number}: proyeksi cache (Rp {$cachedAvailable}) berbeda dari ledger append-only (Rp {$ledgerAvailable})."
            );
        }

        return Money::of($ledgerAvailable);
    }

    /**
     * Returns explicit domain separation for a counterparty's unapplied cash vs overpayment credit vs available & refundable balances.
     */
    public function getCounterpartyCreditSummary(int $organizationId, int $counterpartyId): array
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Cross-tenant access denied for organization #{$organizationId}.");
        }

        $unappliedReceipts = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('counterparty_id', $counterpartyId)
            ->whereIn('status', [
                PaymentReceiptStatus::RECEIVED->value,
                PaymentReceiptStatus::IDENTIFIED->value,
                PaymentReceiptStatus::PARTIALLY_ALLOCATED->value,
                PaymentReceiptStatus::REQUIRES_REVIEW->value,
            ])
            ->where('unallocated_amount', '>', '0.00')
            ->get();

        $unappliedCashAmount = '0.00';
        foreach ($unappliedReceipts as $r) {
            $unappliedCashAmount = bcadd($unappliedCashAmount, (string) $r->unallocated_amount, 2);
        }

        $creditBalances = CounterpartyCreditBalance::withoutGlobalScopes()
            ->with(['sourcePaymentReceipt', 'sourceReceivable'])
            ->where('organization_id', $organizationId)
            ->where('counterparty_id', $counterpartyId)
            ->orderByDesc('credit_date')
            ->orderByDesc('id')
            ->get();

        $overpaymentCreditAmount = '0.00';
        $unappliedCreditAmount = '0.00';
        $availableCreditBalance = '0.00';
        $refundableBalance = '0.00';

        foreach ($creditBalances as $cb) {
            if (! $cb->hasAvailableBalance()) {
                continue;
            }
            $avail = (string) $cb->available_amount;
            $availableCreditBalance = bcadd($availableCreditBalance, $avail, 2);
            $refundableBalance = bcadd($refundableBalance, (string) $cb->refundable_amount, 2);

            if ($cb->credit_type === CreditBalanceType::OVERPAYMENT_CREDIT) {
                $overpaymentCreditAmount = bcadd($overpaymentCreditAmount, $avail, 2);
            } else {
                $unappliedCreditAmount = bcadd($unappliedCreditAmount, $avail, 2);
            }
        }

        return [
            'organization_id' => $organizationId,
            'counterparty_id' => $counterpartyId,
            'unapplied_cash_amount' => $unappliedCashAmount,
            'overpayment_credit_amount' => $overpaymentCreditAmount,
            'unapplied_credit_amount' => $unappliedCreditAmount,
            'available_credit_balance' => $availableCreditBalance,
            'refundable_balance' => $refundableBalance,
            'refund_execution_status' => 'DEFERRED_OUT_OF_SCOPE_P85',
            'credit_balances' => $creditBalances,
        ];
    }

    /**
     * Lists credit balances with tenant-scoped filters.
     */
    public function list(array $filters): LengthAwarePaginator
    {
        $query = CounterpartyCreditBalance::withoutGlobalScopes()
            ->with(['counterparty', 'sourcePaymentReceipt', 'sourceReceivable', 'creator']);

        if (! empty($filters['organization_id'])) {
            $query->where('organization_id', (int) $filters['organization_id']);
        }

        if (! empty($filters['counterparty_id'])) {
            $query->where('counterparty_id', (int) $filters['counterparty_id']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['credit_type'])) {
            $query->where('credit_type', $filters['credit_type']);
        }

        if (! empty($filters['source_payment_receipt_id'])) {
            $query->where('source_payment_receipt_id', (int) $filters['source_payment_receipt_id']);
        }

        if (! empty($filters['only_available'])) {
            $query->available();
        }

        $perPage = (int) ($filters['per_page'] ?? 25);

        return $query->orderByDesc('credit_date')->orderByDesc('id')->paginate($perPage);
    }

    /**
     * Gets a single credit balance with full traceability and append-only ledger entries.
     */
    public function getCreditBalance(int $id, int $organizationId): CounterpartyCreditBalance
    {
        $credit = CounterpartyCreditBalance::withoutGlobalScopes()
            ->with([
                'counterparty',
                'sourcePaymentReceipt',
                'sourceBankTransaction',
                'sourceReceivable',
                'sourceAllocation',
                'sourceJournalEntry',
                'ledgerEntries.journalEntry',
                'applications.receivable',
                'creator',
            ])
            ->where('organization_id', $organizationId)
            ->where('id', $id)
            ->first();

        if (! $credit) {
            throw new CreditBalanceNotFoundException($id);
        }

        return $credit;
    }

    private function assertTenantAndActiveActor(User $actor, int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Operasi untuk organisasi #{$organizationId} ditolak pada tenant aktif #".TenantContext::getTenantId()
            );
        }

        if (! $actor->is_active) {
            throw new InactiveActorException("Pengguna #{$actor->id} berstatus tidak aktif dan dilarang mengeksekusi operasi keuangan.");
        }

        $org = Organization::withoutGlobalScopes()->find($organizationId);
        if (! $org || ! $org->is_active) {
            throw new InactiveActorException("Organisasi #{$organizationId} berstatus tidak aktif.");
        }
    }

    /**
     * Resolves the Maker user strictly within the same tenant (fail-closed, DEC-002).
     * Prohibits null-creator bypass and cross-tenant user fallback.
     */
    private function resolveJournalMaker(?int $creatorId, int $organizationId, User $actor, bool $forReceipt): User
    {
        if ($creatorId === null) {
            throw new InactiveActorException(
                "Identitas pembuat sumber transaksi (created_by) tidak tersedia pada organisasi #{$organizationId}; operasi ditolak (DEC-002)."
            );
        }

        if ((int) $creatorId === (int) $actor->id) {
            throw $forReceipt
                ? new PaymentReceiptSelfApprovalException($actor->id)
                : new CreditBalanceSelfApplicationException($actor->id);
        }

        $draftMaker = User::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('id', $creatorId)
            ->first();

        if (! $draftMaker) {
            throw new InactiveActorException(
                "Pembuat sumber transaksi (#{$creatorId}) tidak ditemukan pada organisasi #{$organizationId}; fallback lintas tenant dilarang (DEC-002)."
            );
        }

        return $draftMaker;
    }

    private function resolveReceivableAccountForInvoice(Receivable $invoice, int $organizationId): Account
    {
        $firstItem = $invoice->items()->with('billingType')->first();
        if ($firstItem && $firstItem->billingType && $firstItem->billingType->receivable_account_id) {
            $account = Account::withoutGlobalScopes()->find($firstItem->billingType->receivable_account_id);
            if ($account && (int) $account->organization_id === $organizationId) {
                return $account;
            }
        }

        return $this->accountResolver->resolveReceivableAccount($organizationId);
    }

    private function generateCreditNumber(int $organizationId, string $dateStr): string
    {
        $date = Carbon::parse($dateStr);
        $prefix = sprintf('CRD/LPM/%d/%s/%s/', $organizationId, $date->format('Y'), $date->format('m'));

        $latest = CounterpartyCreditBalance::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('credit_number', 'LIKE', $prefix.'%')
            ->orderByDesc('credit_number')
            ->lockForUpdate()
            ->first();

        $nextSeq = 1;
        if ($latest) {
            $parts = explode('/', $latest->credit_number);
            $lastNum = (int) end($parts);
            $nextSeq = $lastNum + 1;
        }

        return $prefix.str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }

    private function generateAllocationNumber(int $organizationId, string $dateStr): string
    {
        $date = Carbon::parse($dateStr);
        $prefix = sprintf('ALLOC/%d/%s/%s/', $organizationId, $date->format('Y'), $date->format('m'));

        $latest = ReceivableAllocation::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('allocation_number', 'LIKE', $prefix.'%')
            ->orderByDesc('allocation_number')
            ->lockForUpdate()
            ->first();

        $nextSeq = 1;
        if ($latest) {
            $parts = explode('/', (string) $latest->allocation_number);
            $lastNum = (int) end($parts);
            $nextSeq = $lastNum + 1;
        }

        return $prefix.str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }
}
