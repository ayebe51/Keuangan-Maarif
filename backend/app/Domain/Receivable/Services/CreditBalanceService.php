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
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\CreditBalanceStatus;
use App\Domain\Receivable\Enums\CreditBalanceType;
use App\Domain\Receivable\Enums\CreditLedgerEventType;
use App\Domain\Receivable\Enums\InvoiceStatus;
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

            // Canonical Lock Order Level 1: payment_receipts
            $receipt = PaymentReceipt::withoutGlobalScopes()
                ->where('id', $paymentReceiptId)
                ->lockForUpdate()
                ->first();

            if (! $receipt) {
                throw new PaymentReceiptNotFoundException($paymentReceiptId);
            }

            $orgId = (int) $receipt->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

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

            $effectiveDate = $creditDate ?? $receipt->receipt_date->format('Y-m-d');

            // Verify via actual posted GL journal lines whether source is already posted to Account 2200
            $glSourceState = $this->unappliedGlVerifier->assertValidGlSourceForAllocation($receipt, $orgId);
            $sourceAlreadyInGl = $glSourceState['is_posted_in_2200'];
            $journalEntryId = $glSourceState['journal_entry_id'] ?? $receipt->gl_journal_entry_id;

            // Canonical Lock Order Level 3: counterparty_credit_balances (strictly before Level 6 fiscal_periods)
            $creditNumber = $this->generateCreditNumber($orgId, $effectiveDate);

            // Canonical Lock Order Level 6: fiscal_periods (with FOR UPDATE against TOCTOU)
            $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveDate, $orgId, lockForUpdate: true);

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
}
