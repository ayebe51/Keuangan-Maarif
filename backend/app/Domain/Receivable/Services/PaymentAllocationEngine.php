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
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\InsufficientOutstandingAmountException;
use App\Domain\Receivable\Exceptions\InsufficientReceiptBalanceException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\PaymentAlreadyAllocatedException;
use App\Domain\Receivable\Exceptions\PaymentAmountMismatchException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Exceptions\PaymentReceiptSelfApprovalException;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PaymentAllocationEngine
{
    public function __construct(
        protected JournalPostingService $postingService,
        protected FiscalPeriodService $fiscalPeriodService,
        protected ReceivableSubledgerService $subledgerService,
        protected AccountMappingResolver $accountResolver,
        protected PaymentReceiptService $receiptService,
        protected CreditBalanceService $creditBalanceService,
        protected UnappliedCashGlVerifier $unappliedGlVerifier
    ) {}

    /**
     * Executes payment allocation of a PaymentReceipt to an eligible invoice.
     * Supports:
     * - P8.4 Exact / Full Settlement (default when no explicit amount, allowPartial=false, allowOverpayment=false)
     * - P8.5 Partial Payment Allocation (multiple receipts per invoice, single receipt split across invoices)
     * - P8.5 Overpayment Handling (capped receivable allocation + atomic Account 2200 credit balance)
     *
     * Guaranteed atomic, double-entry balanced, zero duplicate Bank debit, and subledger integrated.
     */
    public function allocate(AllocatePaymentDTO $dto, User $actor): ReceivableAllocation
    {
        $isExactModeOnly = $dto->allocationAmount === null && ! $dto->allowPartial && ! $dto->allowOverpayment;

        try {
            return DB::transaction(function () use ($dto, $actor) {
                // Canonical Lock Order Level 1: Lock PaymentReceipt
                $receipt = PaymentReceipt::withoutGlobalScopes()
                    ->where('id', $dto->paymentReceiptId)
                    ->lockForUpdate()
                    ->first();

                if (! $receipt) {
                    throw new PaymentReceiptNotFoundException($dto->paymentReceiptId);
                }

                $orgId = (int) $receipt->organization_id;

                // Tenant Isolation & Active Actor/Organization Guard
                $this->assertTenantAndActiveActor($actor, $orgId);

                // Idempotency Replay Check (backed by PostgreSQL partial unique index uk_alloc_org_idempotency)
                if ($dto->idempotencyKey !== null) {
                    $existingAlloc = ReceivableAllocation::withoutGlobalScopes()
                        ->where('organization_id', $orgId)
                        ->where('idempotency_key', $dto->idempotencyKey)
                        ->first();

                    if ($existingAlloc) {
                        $existingTotal = bcadd(
                            (string) $existingAlloc->amount,
                            (string) ($existingAlloc->overpayment_amount ?? '0.00'),
                            2
                        );
                        $requestedMismatch = $dto->allocationAmount !== null
                            && bccomp(Money::of($dto->allocationAmount)->getAmount(), $existingTotal, 2) !== 0;
                        $overpayModeMismatch = ! $dto->allowOverpayment
                            && bccomp((string) ($existingAlloc->overpayment_amount ?? '0.00'), '0.00', 2) > 0;

                        if (
                            (int) $existingAlloc->payment_receipt_id !== (int) $receipt->id
                            || (int) $existingAlloc->receivable_id !== (int) $dto->invoiceId
                            || $requestedMismatch
                            || $overpayModeMismatch
                        ) {
                            throw new InvalidArgumentException(
                                "Idempotency-Key '{$dto->idempotencyKey}' sudah digunakan untuk parameter alokasi yang berbeda."
                            );
                        }

                        return $existingAlloc->fresh(['receivable', 'paymentReceipt', 'journalEntry', 'generatedOverpaymentCredit']);
                    }
                }

                // Receipt eligibility
                if ($receipt->isFullyAllocated()) {
                    throw new PaymentAlreadyAllocatedException($receipt->receipt_number);
                }

                if ($receipt->status === PaymentReceiptStatus::REJECTED) {
                    throw new InvalidArgumentException(
                        "Bukti penerimaan {$receipt->receipt_number} berstatus REJECTED dan tidak dapat dialokasikan."
                    );
                }

                // Maker-Checker validation (DEC-002): Fail-closed, tenant-scoped, NO SuperAdmin bypass, NO cross-tenant fallback
                $draftMaker = $this->resolveJournalMaker($receipt->created_by, $orgId, $actor);

                // Canonical Lock Order Level 2: Lock Receivable
                $invoice = Receivable::withoutGlobalScopes()
                    ->where('id', $dto->invoiceId)
                    ->lockForUpdate()
                    ->first();

                if (! $invoice) {
                    throw new InvalidArgumentException("Tagihan / Invoice #{$dto->invoiceId} tidak ditemukan.");
                }

                // Cross-tenant check
                if ((int) $invoice->organization_id !== $orgId) {
                    throw new CrossTenantPaymentAllocationException(
                        "Invoice #{$invoice->id} belongs to organization {$invoice->organization_id}, while payment belongs to {$orgId}."
                    );
                }

                // Invoice status eligibility
                $eligibleStatuses = [
                    InvoiceStatus::ISSUED,
                    InvoiceStatus::PARTIALLY_PAID,
                    InvoiceStatus::OVERDUE,
                    InvoiceStatus::OUTSTANDING,
                ];
                if (! in_array($invoice->status, $eligibleStatuses, true)) {
                    throw new InvoiceNotEligibleForPaymentException(
                        $invoice->receivable_number,
                        "Status invoice adalah '{$invoice->status->value}', hanya invoice aktif (issued/partially_paid/overdue) yang dapat menerima alokasi pembayaran."
                    );
                }

                $invoiceOutstanding = Money::of($invoice->outstanding_amount);
                if (! $invoiceOutstanding->isPositive()) {
                    throw new InvoiceNotEligibleForPaymentException(
                        $invoice->receivable_number,
                        'Tagihan sudah tidak memiliki sisa saldo piutang (outstanding Rp 0.00).'
                    );
                }

                // Counterparty check: if receipt has counterparty, must match invoice counterparty
                if ($receipt->counterparty_id && (int) $receipt->counterparty_id !== (int) $invoice->counterparty_id) {
                    throw new InvoiceNotEligibleForPaymentException(
                        $invoice->receivable_number,
                        "Lembaga pembayar pada bukti penerimaan (#{$receipt->counterparty_id}) tidak cocok dengan lembaga pada tagihan (#{$invoice->counterparty_id})."
                    );
                }

                // Currency check
                if ($receipt->currency !== 'IDR') {
                    throw new InvalidArgumentException("Mata uang pembayaran '{$receipt->currency}' tidak didukung.");
                }

                // Effective allocation date (locked at Canonical Level 6 strictly after Levels 3–5)
                $allocationDate = $dto->allocationDate ?? $receipt->receipt_date->format('Y-m-d');

                // Resolve allocatedAmount vs overpaymentAmount according to mode
                $availableReceipt = Money::of($receipt->unallocated_amount);
                [$allocatedAmount, $overpaymentAmount] = $this->resolveAllocationAmounts(
                    dto: $dto,
                    availableReceipt: $availableReceipt,
                    invoiceOutstanding: $invoiceOutstanding,
                    receipt: $receipt,
                    invoice: $invoice
                );

                // Resolve Accounting Treatment (Condition A vs Condition B) via verified posted GL lines
                $glSourceState = $this->unappliedGlVerifier->assertValidGlSourceForAllocation($receipt, $orgId);
                $isUnappliedCashSource = $glSourceState['is_posted_in_2200'];
                $receivableAccount = $this->resolveReceivableAccountForInvoice($invoice, $orgId);

                if ($isUnappliedCashSource) {
                    // Condition B: Payment ALREADY posted in GL Account 2200
                    // Dr 2200 (Unapplied Cash) = allocatedAmount
                    // Cr 1210 (Piutang Madrasah) = allocatedAmount
                    // STRICT INVARIANT: ZERO SECOND DEBIT TO BANK!
                    // Any overpayment remains safely in Account 2200 liability without re-posting Bank!
                    $unappliedCashAccount = $this->accountResolver->resolveUnappliedCashAccount($orgId);

                    $journalDraftData = [
                        'organization_id' => $orgId,
                        'entry_date' => $allocationDate,
                        'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
                        'reference' => $receipt->receipt_number,
                        'description' => "Reklasifikasi Titipan Kas ke Piutang Tagihan {$invoice->receivable_number} - {$invoice->counterparty->name}",
                        'lines' => [
                            [
                                'account_id' => $unappliedCashAccount->id,
                                'line_number' => 1,
                                'debit' => $allocatedAmount->getAmount(),
                                'credit' => '0.00',
                                'description' => "Pengurangan titipan kas (Unapplied Cash) untuk pelunasan {$invoice->receivable_number}",
                                'counterparty_id' => $invoice->counterparty_id,
                            ],
                            [
                                'account_id' => $receivableAccount->id,
                                'line_number' => 2,
                                'debit' => '0.00',
                                'credit' => $allocatedAmount->getAmount(),
                                'description' => "Pelunasan piutang tagihan {$invoice->receivable_number}",
                                'receivable_id' => $invoice->id,
                                'counterparty_id' => $invoice->counterparty_id,
                            ],
                        ],
                    ];
                } else {
                    // Condition A: Direct Bank Payment (Not previously posted in GL)
                    $bankAccountCoa = $this->accountResolver->resolveBankAccount($receipt->bank_account_id, $orgId);

                    if ($overpaymentAmount->isPositive()) {
                        // Compound Balanced Entry:
                        // Dr Bank (1120) = allocatedAmount + overpaymentAmount
                        // Cr Piutang (1210) = allocatedAmount
                        // Cr Unapplied Cash / Titipan Kas (2200) = overpaymentAmount
                        $totalCash = $allocatedAmount->add($overpaymentAmount);
                        $unappliedCashAccount = $this->accountResolver->resolveUnappliedCashAccount($orgId);

                        $journalDraftData = [
                            'organization_id' => $orgId,
                            'entry_date' => $allocationDate,
                            'entry_type' => JournalEntry::TYPE_PAYMENT,
                            'reference' => $receipt->receipt_number,
                            'description' => "Pelunasan & Kelebihan Pembayaran Tagihan {$invoice->receivable_number} - {$invoice->counterparty->name}",
                            'lines' => [
                                [
                                    'account_id' => $bankAccountCoa->id,
                                    'line_number' => 1,
                                    'debit' => $totalCash->getAmount(),
                                    'credit' => '0.00',
                                    'description' => "Penerimaan bank (termasuk overpayment Rp {$overpaymentAmount->getAmount()}) untuk {$invoice->receivable_number}",
                                    'bank_account_id' => $receipt->bank_account_id,
                                    'counterparty_id' => $invoice->counterparty_id,
                                ],
                                [
                                    'account_id' => $receivableAccount->id,
                                    'line_number' => 2,
                                    'debit' => '0.00',
                                    'credit' => $allocatedAmount->getAmount(),
                                    'description' => "Pelunasan pokok piutang tagihan {$invoice->receivable_number}",
                                    'receivable_id' => $invoice->id,
                                    'counterparty_id' => $invoice->counterparty_id,
                                ],
                                [
                                    'account_id' => $unappliedCashAccount->id,
                                    'line_number' => 3,
                                    'debit' => '0.00',
                                    'credit' => $overpaymentAmount->getAmount(),
                                    'description' => "Titipan kas kelebihan pembayaran (Overpayment) {$receipt->receipt_number}",
                                    'counterparty_id' => $invoice->counterparty_id,
                                ],
                            ],
                        ];
                    } else {
                        // Standard 2-line Entry (Full or Partial Settlement):
                        // Dr Bank (1120) = allocatedAmount
                        // Cr Piutang (1210) = allocatedAmount
                        $journalDraftData = [
                            'organization_id' => $orgId,
                            'entry_date' => $allocationDate,
                            'entry_type' => JournalEntry::TYPE_PAYMENT,
                            'reference' => $receipt->receipt_number,
                            'description' => "Pelunasan tagihan {$invoice->receivable_number} via Bank - {$invoice->counterparty->name}",
                            'lines' => [
                                [
                                    'account_id' => $bankAccountCoa->id,
                                    'line_number' => 1,
                                    'debit' => $allocatedAmount->getAmount(),
                                    'credit' => '0.00',
                                    'description' => "Penerimaan bank pelunasan tagihan {$invoice->receivable_number}",
                                    'bank_account_id' => $receipt->bank_account_id,
                                    'counterparty_id' => $invoice->counterparty_id,
                                ],
                                [
                                    'account_id' => $receivableAccount->id,
                                    'line_number' => 2,
                                    'debit' => '0.00',
                                    'credit' => $allocatedAmount->getAmount(),
                                    'description' => "Pelunasan piutang tagihan {$invoice->receivable_number}",
                                    'receivable_id' => $invoice->id,
                                    'counterparty_id' => $invoice->counterparty_id,
                                ],
                            ],
                        ];
                    }
                }

                // Canonical Lock Order Level 3: counterparty_credit_balances (only if overpayment credit will be created)
                $preGeneratedCreditNumber = $overpaymentAmount->isPositive()
                    ? $this->creditBalanceService->reserveCreditNumber($orgId, $allocationDate)
                    : null;

                // Canonical Lock Order Level 4: receivable_allocations (collision-safe sequential number)
                $allocationNumber = $this->generateAllocationNumber($orgId, $allocationDate);

                // Canonical Lock Order Level 5: receivable_ledger_entries
                $this->subledgerService->lockLatestEntry($orgId, (int) $invoice->counterparty_id);

                // Canonical Lock Order Level 6: fiscal_periods (with FOR UPDATE against TOCTOU)
                $this->fiscalPeriodService->ensureDateInOpenPeriod($allocationDate, $orgId, lockForUpdate: true);

                $draft = $this->postingService->createDraft($journalDraftData, $draftMaker);
                $postedJournal = $this->postingService->post($draft, $actor);

                $allocation = ReceivableAllocation::create([
                    'organization_id' => $orgId,
                    'receivable_id' => $invoice->id,
                    'payment_receipt_id' => $receipt->id,
                    'business_transaction_id' => $receipt->business_transaction_id,
                    'journal_entry_id' => $postedJournal->id,
                    'allocation_number' => $allocationNumber,
                    'idempotency_key' => $dto->idempotencyKey,
                    'allocation_date' => $allocationDate,
                    'amount' => $allocatedAmount->getAmount(),
                    'overpayment_amount' => $overpaymentAmount->getAmount(),
                    'allocation_type' => 'payment',
                    'status' => AllocationStatus::ALLOCATED,
                    'notes' => $dto->notes ?? ($overpaymentAmount->isPositive()
                        ? "Pelunasan tagihan {$invoice->receivable_number} dengan kelebihan pembayaran Rp {$overpaymentAmount->getAmount()}"
                        : ($allocatedAmount->equals($invoiceOutstanding)
                            ? "Pelunasan penuh tagihan {$invoice->receivable_number}"
                            : "Pembayaran sebagian tagihan {$invoice->receivable_number}")),
                    'created_by' => $actor->id,
                ]);

                // Record journal entry source linkage
                JournalEntrySource::create([
                    'organization_id' => $orgId,
                    'journal_entry_id' => $postedJournal->id,
                    'source_type' => 'receivable_allocation',
                    'source_id' => $allocation->id,
                    'business_transaction_id' => $receipt->business_transaction_id,
                    'leg_role' => JournalEntrySource::ROLE_PRIMARY,
                ]);

                // Subledger Credit Update (Strictly capped at allocatedAmount — never negative!)
                $this->subledgerService->recordPaymentAllocation(
                    invoice: $invoice,
                    amount: $allocatedAmount->getAmount(),
                    allocationDate: $allocationDate,
                    referenceNumber: $receipt->receipt_number,
                    journalEntryId: $postedJournal->id,
                    actor: $actor,
                    notes: "Alokasi pembayaran tagihan {$invoice->receivable_number} via {$receipt->receipt_number}",
                    allocationId: $allocation->id
                );

                // Update Invoice Balance & Status Deterministically
                $newPaid = Money::of($invoice->paid_amount)->add($allocatedAmount);
                $newOutstanding = Money::of($invoice->original_amount)->subtract($newPaid);
                if ($newOutstanding->isNegative()) {
                    throw new InsufficientOutstandingAmountException(
                        $allocatedAmount->getAmount(),
                        $invoiceOutstanding->getAmount(),
                        $invoice->receivable_number
                    );
                }

                $invoice->paid_amount = $newPaid->getAmount();
                $invoice->outstanding_amount = $newOutstanding->getAmount();
                $invoice->status = $newOutstanding->isZero()
                    ? InvoiceStatus::PAID
                    : InvoiceStatus::PARTIALLY_PAID;
                $invoice->save();

                // Update Payment Receipt Balances & Status
                $consumed = $allocatedAmount->add($overpaymentAmount);
                $newReceiptAllocated = Money::of($receipt->allocated_amount)->add($allocatedAmount);
                $newReceiptOverpayment = Money::of($receipt->overpayment_amount)->add($overpaymentAmount);
                $newReceiptUnallocated = $availableReceipt->subtract($consumed);

                $receipt->allocated_amount = $newReceiptAllocated->getAmount();
                $receipt->overpayment_amount = $newReceiptOverpayment->getAmount();
                $receipt->unallocated_amount = $newReceiptUnallocated->getAmount();
                $receipt->status = $newReceiptUnallocated->isZero()
                    ? PaymentReceiptStatus::ALLOCATED
                    : PaymentReceiptStatus::PARTIALLY_ALLOCATED;

                if (! $receipt->counterparty_id) {
                    $receipt->counterparty_id = $invoice->counterparty_id;
                }
                if (! $receipt->gl_journal_entry_id) {
                    $receipt->gl_journal_entry_id = $postedJournal->id;
                }
                $receipt->confirmed_by = $actor->id;
                $receipt->confirmed_at = now();
                $receipt->save();

                // Atomically record Overpayment Credit Balance if excess exists
                if ($overpaymentAmount->isPositive()) {
                    $creditSourceJournalId = $isUnappliedCashSource
                        ? ($glSourceState['journal_entry_id'] ?? $postedJournal->id)
                        : $postedJournal->id;

                    $this->creditBalanceService->recordFromOverpayment(
                        receipt: $receipt,
                        invoice: $invoice,
                        allocation: $allocation,
                        overpaymentAmount: $overpaymentAmount,
                        creditDate: $allocationDate,
                        journalEntryId: $creditSourceJournalId,
                        actor: $actor,
                        sourceAlreadyInGl: $isUnappliedCashSource,
                        preGeneratedCreditNumber: $preGeneratedCreditNumber
                    );
                }

                AuditService::log(
                    action: 'PAYMENT_ALLOCATED_TO_INVOICE',
                    modelType: ReceivableAllocation::class,
                    modelId: $allocation->id,
                    newValues: array_merge($allocation->toArray(), [
                        'invoice_status' => $invoice->status->value,
                        'invoice_outstanding' => $invoice->outstanding_amount,
                        'receipt_unallocated' => $receipt->unallocated_amount,
                        'overpayment_amount' => $overpaymentAmount->getAmount(),
                    ]),
                    notes: "Pembayaran {$receipt->receipt_number} dialokasikan Rp {$allocatedAmount->getAmount()} ke tagihan {$invoice->receivable_number}"
                        .($overpaymentAmount->isPositive() ? " (Overpayment Rp {$overpaymentAmount->getAmount()} dicatat ke Akun 2200)" : '')
                        .". Jurnal: {$postedJournal->entry_number}",
                    userId: $actor->id,
                    organizationId: $orgId
                );

                return $allocation->fresh(['receivable', 'paymentReceipt', 'journalEntry', 'generatedOverpaymentCredit']);
            });
        } catch (PaymentAmountMismatchException $e) {
            if ($isExactModeOnly) {
                $receipt = PaymentReceipt::withoutGlobalScopes()->find($dto->paymentReceiptId);
                if ($receipt) {
                    $this->receiptService->markRequiresReview(
                        $receipt,
                        "AMOUNT_MISMATCH: Pembayaran Rp {$receipt->unallocated_amount} tidak cocok",
                        $actor
                    );
                }
            }
            throw $e;
        }
    }

    /**
     * Convenience method for explicit partial payment allocation (P8.5).
     */
    public function allocatePartial(AllocatePaymentDTO $dto, User $actor): ReceivableAllocation
    {
        $partialDto = new AllocatePaymentDTO(
            paymentReceiptId: $dto->paymentReceiptId,
            invoiceId: $dto->invoiceId,
            allocationDate: $dto->allocationDate,
            notes: $dto->notes,
            allocationAmount: $dto->allocationAmount,
            allowPartial: true,
            allowOverpayment: $dto->allowOverpayment,
            idempotencyKey: $dto->idempotencyKey
        );

        return $this->allocate($partialDto, $actor);
    }

    /**
     * Convenience method for explicit overpayment-enabled settlement (P8.5).
     */
    public function allocateWithOverpayment(AllocatePaymentDTO $dto, User $actor): ReceivableAllocation
    {
        $overpaymentDto = new AllocatePaymentDTO(
            paymentReceiptId: $dto->paymentReceiptId,
            invoiceId: $dto->invoiceId,
            allocationDate: $dto->allocationDate,
            notes: $dto->notes,
            allocationAmount: $dto->allocationAmount,
            allowPartial: $dto->allowPartial,
            allowOverpayment: true,
            idempotencyKey: $dto->idempotencyKey
        );

        return $this->allocate($overpaymentDto, $actor);
    }

    /**
     * Reverses an existing payment allocation.
     * Reverses the GL journal, restores invoice balance, and restores receipt balance.
     */
    public function reverse(int $allocationId, string $reason, User $actor, ?string $reversalDate = null): ReceivableAllocation
    {
        return DB::transaction(function () use ($allocationId, $reason, $actor, $reversalDate) {
            $allocation = ReceivableAllocation::withoutGlobalScopes()
                ->where('id', $allocationId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $allocation->organization_id;

            if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                throw new CrossTenantViolationException(
                    "Allocation #{$allocation->id} belongs to organization {$orgId}, not active tenant ".TenantContext::getTenantId()
                );
            }

            if ($allocation->isReversed()) {
                throw new InvalidArgumentException("Alokasi pembayaran #{$allocationId} telah dibalikkan (reversed) sebelumnya.");
            }

            $invoice = Receivable::withoutGlobalScopes()
                ->where('id', $allocation->receivable_id)
                ->lockForUpdate()
                ->firstOrFail();

            $receipt = PaymentReceipt::withoutGlobalScopes()
                ->where('id', $allocation->payment_receipt_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Check period lock (default to allocation date in open period)
            $date = $reversalDate ?? $allocation->allocation_date->format('Y-m-d');
            $this->fiscalPeriodService->ensureDateInOpenPeriod($date, $orgId);

            // Reverse GL Journal Entry via Single Accounting Core
            $journal = $allocation->journalEntry;
            $reversalJournal = null;
            if ($journal && ! $journal->isReversed()) {
                $reversalJournal = $this->postingService->reverse($journal, $actor, $date, "Pembalikan alokasi #{$allocation->id}: {$reason}");
            }

            // Subledger debit mutation (reversing previous credit)
            $this->subledgerService->recordAllocationReversal(
                invoice: $invoice,
                amount: (string) $allocation->amount,
                referenceNumber: $receipt->receipt_number,
                journalEntryId: $reversalJournal?->id,
                actor: $actor,
                notes: "Pembalikan alokasi {$allocation->allocation_number}: {$reason}",
                allocationId: $allocation->id
            );

            // Restore invoice balance
            $invoice->paid_amount = bcsub((string) $invoice->paid_amount, (string) $allocation->amount, 2);
            if (bccomp((string) $invoice->paid_amount, '0.00', 2) < 0) {
                $invoice->paid_amount = '0.00';
            }
            $invoice->outstanding_amount = bcadd((string) $invoice->outstanding_amount, (string) $allocation->amount, 2);
            $invoice->status = InvoiceStatus::ISSUED;
            $invoice->save();

            // Restore receipt balance
            $receipt->unallocated_amount = bcadd((string) $receipt->unallocated_amount, (string) $allocation->amount, 2);
            $receipt->status = PaymentReceiptStatus::IDENTIFIED;
            $receipt->confirmed_by = null;
            $receipt->confirmed_at = null;
            $receipt->save();

            // Update allocation record
            $allocation->status = AllocationStatus::REVERSED;
            $allocation->reversal_journal_entry_id = $reversalJournal?->id;
            $allocation->reversed_at = now();
            $allocation->reversed_by = $actor->id;
            $allocation->save();

            AuditService::log(
                action: 'PAYMENT_ALLOCATION_REVERSED',
                modelType: ReceivableAllocation::class,
                modelId: $allocation->id,
                notes: "Alokasi pembayaran #{$allocation->id} dibalikkan: {$reason}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $allocation->fresh();
        });
    }

    /**
     * Resolves candidate invoices for a given payment receipt.
     * Identifies ambiguous matches vs exact candidates.
     */
    public function resolveCandidates(PaymentReceipt $receipt): array
    {
        $orgId = (int) $receipt->organization_id;
        $unallocated = (string) $receipt->unallocated_amount;

        $query = Receivable::withoutGlobalScopes()
            ->with(['counterparty'])
            ->where('organization_id', $orgId)
            ->whereIn('status', [InvoiceStatus::ISSUED->value, InvoiceStatus::OUTSTANDING->value]);

        // If receipt has a counterparty, filter by it
        if ($receipt->counterparty_id) {
            $query->where('counterparty_id', $receipt->counterparty_id);
        }

        // Match exact outstanding amount
        $candidates = $query->where('outstanding_amount', $unallocated)->get();

        if ($candidates->count() === 1) {
            return [
                'status' => 'exact_match',
                'candidate' => $candidates->first(),
                'candidate_count' => 1,
            ];
        }

        if ($candidates->count() > 1) {
            return [
                'status' => 'ambiguous',
                'candidates' => $candidates,
                'candidate_count' => $candidates->count(),
                'reason' => 'Terdapat lebih dari satu tagihan dengan nominal persis sama.',
            ];
        }

        // Check if there are invoices matching counterparty but different amount
        $otherInvoices = Receivable::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('counterparty_id', $receipt->counterparty_id)
            ->whereIn('status', [InvoiceStatus::ISSUED->value, InvoiceStatus::OUTSTANDING->value])
            ->get();

        if ($otherInvoices->isNotEmpty()) {
            return [
                'status' => 'amount_mismatch',
                'candidates' => $otherInvoices,
                'candidate_count' => $otherInvoices->count(),
                'reason' => 'Nominal tagihan yang belum lunas tidak cocok dengan nominal bukti pembayaran.',
            ];
        }

        return [
            'status' => 'no_match',
            'candidates' => [],
            'candidate_count' => 0,
            'reason' => 'Tidak ditemukan tagihan berstatus issued untuk kriteria ini.',
        ];
    }

    /**
     * Lists payment allocations with filters and pagination.
     */
    public function listAllocations(array $filters): LengthAwarePaginator
    {
        $query = ReceivableAllocation::withoutGlobalScopes()
            ->with(['receivable.counterparty', 'paymentReceipt', 'journalEntry', 'creator']);

        if (! empty($filters['organization_id'])) {
            $query->where('organization_id', (int) $filters['organization_id']);
        }

        if (! empty($filters['receivable_id'])) {
            $query->where('receivable_id', (int) $filters['receivable_id']);
        }

        if (! empty($filters['payment_receipt_id'])) {
            $query->where('payment_receipt_id', (int) $filters['payment_receipt_id']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $perPage = (int) ($filters['per_page'] ?? 15);

        return $query->orderByDesc('allocation_date')->orderByDesc('id')->paginate($perPage);
    }

    /**
     * Gets an allocation by ID.
     */
    public function getAllocation(int $id, int $organizationId): ReceivableAllocation
    {
        return ReceivableAllocation::withoutGlobalScopes()
            ->with(['receivable.counterparty', 'paymentReceipt', 'journalEntry', 'creator'])
            ->where('organization_id', $organizationId)
            ->where('id', $id)
            ->firstOrFail();
    }

    private function getAccountByCode(int $organizationId, string $code): Account
    {
        $account = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', $code)
            ->first();

        if (! $account) {
            throw new InvalidArgumentException("Akun COA dengan kode {$code} tidak ditemukan untuk organisasi #{$organizationId}.");
        }

        return $account;
    }
}
