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
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Fund\Services\AllocationCalculationService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocateMultiPaymentDTO;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentMethod;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Exceptions\BatchIdempotencyConflictException;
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
use Illuminate\Database\QueryException;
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
                // Non-locking probes so row locks are acquired strictly in canonical deadlock-free order:
                // Level 0: fiscal_periods -> Level 1: payment_receipts -> Level 2: receivables -> Level 3: credit_balances -> Level 4: receivable_allocations -> Level 5: receivable_ledger_entries -> Level 6: allocation_entitlements
                $probeReceipt = PaymentReceipt::withoutGlobalScopes()->find($dto->paymentReceiptId);

                if (! $probeReceipt) {
                    throw new PaymentReceiptNotFoundException($dto->paymentReceiptId);
                }

                $orgId = (int) $probeReceipt->organization_id;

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
                            (int) $existingAlloc->payment_receipt_id !== (int) $probeReceipt->id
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

                $probeInvoice = Receivable::withoutGlobalScopes()->find($dto->invoiceId);
                if (! $probeInvoice) {
                    throw new InvalidArgumentException("Tagihan / Invoice #{$dto->invoiceId} tidak ditemukan.");
                }
                if ((int) $probeInvoice->organization_id !== $orgId) {
                    throw new CrossTenantPaymentAllocationException(
                        "Invoice #{$probeInvoice->id} belongs to organization {$probeInvoice->organization_id}, while payment belongs to {$orgId}."
                    );
                }

                $allocationDate = $dto->allocationDate ?? $probeReceipt->receipt_date->format('Y-m-d');

                // Canonical Lock Order Level 0: fiscal_periods (with FOR UPDATE against TOCTOU & Fund-domain deadlocks)
                $this->fiscalPeriodService->ensureDateInOpenPeriod($allocationDate, $orgId, lockForUpdate: true);

                // Canonical Lock Order Level 1: Lock PaymentReceipt
                $receipt = PaymentReceipt::withoutGlobalScopes()
                    ->where('id', $dto->paymentReceiptId)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Re-check idempotency under lock in case a concurrent worker committed while we waited
                if ($dto->idempotencyKey !== null) {
                    $existingAlloc = ReceivableAllocation::withoutGlobalScopes()
                        ->where('organization_id', $orgId)
                        ->where('idempotency_key', $dto->idempotencyKey)
                        ->first();
                    if ($existingAlloc) {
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

                // DEC-P214-02: Bank transfers MUST be linked to a verified Cash-In BankTransaction before allocation
                $this->assertReceiptVerifiedForAllocation($receipt, $orgId);

                // Maker-Checker validation (DEC-002): Fail-closed, tenant-scoped, NO SuperAdmin bypass, NO cross-tenant fallback
                $draftMaker = $this->resolveJournalMaker($receipt->created_by, $orgId, $actor);

                // Canonical Lock Order Level 2: Lock Receivable
                $invoice = Receivable::withoutGlobalScopes()
                    ->where('id', $dto->invoiceId)
                    ->lockForUpdate()
                    ->firstOrFail();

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
                $waived = Money::of($invoice->waived_amount ?? '0.00');
                $newOutstanding = Money::of($invoice->original_amount)->subtract($newPaid)->subtract($waived);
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

                // P20.6 Full-Settlement Gate: release waiting internal allocation entitlements upon LUNAS
                if ($invoice->status === InvoiceStatus::PAID) {
                    app(AllocationCalculationService::class)
                        ->releaseGatesForPaidReceivable((int) $invoice->id, $orgId);
                }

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
     * Atomic all-or-nothing multi-invoice orchestrator (DEC-P214-03) built exclusively atop
     * PaymentAllocationEngine::allocate() and CreditBalanceService::recordFromUnappliedReceipt().
     *
     * Guarantees:
     * - Zero parallel payment/accounting engine: every invoice settlement flows through allocate()
     * - Strict same-madrasah invariant (RSK-06) validated before any mutation
     * - Canonical deadlock-free lock order (P21.3): fiscal_periods (L0) -> payment_receipts (L1) -> receivables ORDER BY id ASC (L2)
     * - Batch-level idempotency with canonical payload SHA-256 fingerprint (409 on payload conflict)
     * - Exclusive remaining handling: keep_unallocated OR park_as_credit (Account 2200), never both
     *
     * @return array{
     *     payment_receipt: PaymentReceipt,
     *     allocations: list<ReceivableAllocation>,
     *     credit_balance: ?CounterpartyCreditBalance,
     *     allocated_count: int,
     *     total_allocated_amount: string,
     *     parked_credit_amount: string,
     *     remaining_unallocated_amount: string,
     *     remaining_action: string,
     *     replayed: bool
     * }
     */
    public function allocateMulti(AllocateMultiPaymentDTO $dto, User $actor): array
    {
        // 1. Validate & normalize input lines before acquiring any lock
        $seenIds = [];
        $normalizedLines = [];
        $totalRequested = Money::zero();

        foreach ($dto->allocations as $line) {
            $invId = (int) $line['receivable_id'];
            if (isset($seenIds[$invId])) {
                throw new InvalidArgumentException("Tagihan #{$invId} tercantum lebih dari satu kali dalam satu batch alokasi.");
            }
            $seenIds[$invId] = true;

            $lineAmt = Money::of($line['amount']);
            if (! $lineAmt->isPositive()) {
                throw new InvalidArgumentException("Nominal alokasi untuk tagihan #{$invId} harus lebih besar dari Rp 0,00.");
            }

            $normalizedLines[$invId] = $lineAmt->getAmount();
            $totalRequested = $totalRequested->add($lineAmt);
        }

        // Deterministic ordering by receivable_id ASC prevents deadlocks across concurrent batches
        ksort($normalizedLines, SORT_NUMERIC);
        $sortedInvoiceIds = array_keys($normalizedLines);

        // 2. Non-locking probe of receipt so advisory lock & Level 0 fiscal_periods lock are acquired first
        $probeReceipt = PaymentReceipt::withoutGlobalScopes()->find($dto->paymentReceiptId);
        if (! $probeReceipt) {
            throw new PaymentReceiptNotFoundException($dto->paymentReceiptId);
        }

        $orgId = (int) $probeReceipt->organization_id;
        $this->assertTenantAndActiveActor($actor, $orgId);

        $allocationDate = $dto->allocationDate ?? $probeReceipt->receipt_date->format('Y-m-d');

        $batchKeyHash = $dto->idempotencyKey !== null
            ? substr(hash('sha256', $dto->idempotencyKey), 0, 24)
            : null;

        $canonicalAllocationsForHash = [];
        foreach ($normalizedLines as $invId => $amtStr) {
            $canonicalAllocationsForHash[] = ['receivable_id' => $invId, 'amount' => $amtStr];
        }

        $payloadFingerprint = hash('sha256', json_encode([
            'payment_receipt_id' => $dto->paymentReceiptId,
            'allocations' => $canonicalAllocationsForHash,
            'remaining_action' => $dto->remainingAction,
            'allocation_date' => $allocationDate,
        ], JSON_UNESCAPED_SLASHES));

        try {
            return DB::transaction(function () use (
                $dto,
                $actor,
                $orgId,
                $allocationDate,
                $batchKeyHash,
                $payloadFingerprint,
                $normalizedLines,
                $sortedInvoiceIds,
                $totalRequested
            ) {
                // C-M2: Serialize concurrent batches sharing the same (org, Idempotency-Key) on PostgreSQL
                // strictly BEFORE Level 0 fiscal_periods so cross-period / cross-receipt / disjoint-invoice
                // duplicate keys never race into HTTP 500 or partial commits (zero DDL, auto-released on commit/rollback).
                if ($batchKeyHash !== null && DB::getDriverName() === 'pgsql') {
                    $lockInt = unpack('l', hex2bin(substr($batchKeyHash, 0, 8)))[1];
                    DB::selectOne('SELECT pg_advisory_xact_lock(?, ?)', [$orgId, $lockInt]);
                }

                // 3. Canonical Lock Order Level 0: fiscal_periods (serializes batch idempotency & period close cleanly)
                $this->fiscalPeriodService->ensureDateInOpenPeriod($allocationDate, $orgId, lockForUpdate: true);

                // 4. Canonical Lock Order Level 1: payment_receipts
                $receipt = PaymentReceipt::withoutGlobalScopes()
                    ->where('id', $dto->paymentReceiptId)
                    ->lockForUpdate()
                    ->firstOrFail();

                // 5. Batch-Level Idempotency Verification under advisory + L0 + L1 lock
                if ($batchKeyHash !== null) {
                    $replayed = $this->resolveExistingMultiBatchIdempotency(
                        orgId: $orgId,
                        batchKeyHash: $batchKeyHash,
                        dto: $dto,
                        receipt: $receipt,
                        normalizedLines: $normalizedLines,
                        payloadFingerprint: $payloadFingerprint
                    );
                    if ($replayed !== null) {
                        return $replayed;
                    }
                }

                // 6. Receipt Eligibility, Maker-Checker (DEC-002), & Bank Verification (DEC-P214-02)
                if ($receipt->isFullyAllocated()) {
                    throw new PaymentAlreadyAllocatedException($receipt->receipt_number);
                }

                if ($receipt->status === PaymentReceiptStatus::REJECTED) {
                    throw new InvalidArgumentException(
                        "Bukti penerimaan {$receipt->receipt_number} berstatus REJECTED dan tidak dapat dialokasikan."
                    );
                }

                $this->assertReceiptVerifiedForAllocation($receipt, $orgId);
                $this->resolveJournalMaker($receipt->created_by, $orgId, $actor);

                $availableReceipt = Money::of($receipt->unallocated_amount);
                if ($totalRequested->isGreaterThan($availableReceipt)) {
                    throw new InsufficientReceiptBalanceException(
                        $totalRequested->getAmount(),
                        $availableReceipt->getAmount(),
                        $receipt->receipt_number
                    );
                }

                // 7. Canonical Lock Order Level 2: Lock ALL target receivables strictly ORDER BY id ASC
                $lockedInvoices = Receivable::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->whereIn('id', $sortedInvoiceIds)
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $eligibleStatuses = [
                    InvoiceStatus::ISSUED,
                    InvoiceStatus::PARTIALLY_PAID,
                    InvoiceStatus::OVERDUE,
                    InvoiceStatus::OUTSTANDING,
                ];

                $expectedCounterpartyId = $receipt->counterparty_id ? (int) $receipt->counterparty_id : $dto->counterpartyId;

                foreach ($sortedInvoiceIds as $invId) {
                    /** @var ?Receivable $inv */
                    $inv = $lockedInvoices->get($invId);
                    if (! $inv) {
                        $foreign = Receivable::withoutGlobalScopes()->find($invId);
                        if ($foreign && (int) $foreign->organization_id !== $orgId) {
                            throw new CrossTenantPaymentAllocationException(
                                "Invoice #{$invId} belongs to organization {$foreign->organization_id}, while payment belongs to {$orgId}."
                            );
                        }
                        throw new InvalidArgumentException("Tagihan / Invoice #{$invId} tidak ditemukan pada organisasi aktif.");
                    }

                    if ($expectedCounterpartyId === null) {
                        $expectedCounterpartyId = (int) $inv->counterparty_id;
                    } elseif ((int) $inv->counterparty_id !== $expectedCounterpartyId) {
                        throw new InvoiceNotEligibleForPaymentException(
                            $inv->receivable_number,
                            "Tagihan {$inv->receivable_number} milik lembaga #{$inv->counterparty_id}, tidak cocok dengan lembaga pembayaran #{$expectedCounterpartyId} (RSK-06)."
                        );
                    }

                    if (! in_array($inv->status, $eligibleStatuses, true)) {
                        throw new InvoiceNotEligibleForPaymentException(
                            $inv->receivable_number,
                            "Status invoice {$inv->receivable_number} adalah '{$inv->status->value}' dan tidak dapat menerima alokasi pembayaran."
                        );
                    }

                    $invOutstanding = Money::of($inv->outstanding_amount);
                    $lineAmount = Money::of($normalizedLines[$invId]);
                    if (! $invOutstanding->isPositive() || $lineAmount->isGreaterThan($invOutstanding)) {
                        throw new InsufficientOutstandingAmountException(
                            $lineAmount->getAmount(),
                            $invOutstanding->getAmount(),
                            $inv->receivable_number
                        );
                    }
                }

                if ($expectedCounterpartyId === null) {
                    throw new InvalidArgumentException('Identitas madrasah (counterparty_id) tidak dapat ditentukan untuk batch alokasi.');
                }

                // 8. Execute each invoice settlement exclusively via $this->allocate() (Zero Second Engine)
                $allocations = [];
                foreach ($sortedInvoiceIds as $invId) {
                    $lineKey = $batchKeyHash !== null ? "mb:{$batchKeyHash}:{$invId}" : null;

                    $singleDto = new AllocatePaymentDTO(
                        paymentReceiptId: $receipt->id,
                        invoiceId: $invId,
                        allocationDate: $allocationDate,
                        notes: $dto->notes ?? "Alokasi multi-tagihan {$receipt->receipt_number}",
                        allocationAmount: $normalizedLines[$invId],
                        allowPartial: true,
                        allowOverpayment: false,
                        idempotencyKey: $lineKey
                    );

                    $allocations[] = $this->allocate($singleDto, $actor);
                }

                // 9. Handle remaining payment amount exclusively (keep_unallocated OR park_as_credit)
                $receipt->refresh();
                $creditBalance = null;
                $remainingMoney = Money::of($receipt->unallocated_amount);

                if ($dto->remainingAction === AllocateMultiPaymentDTO::REMAINING_PARK_AS_CREDIT && $remainingMoney->isPositive()) {
                    $creditKey = $batchKeyHash !== null ? "mb:{$batchKeyHash}:credit" : null;
                    $creditBalance = $this->creditBalanceService->recordFromUnappliedReceipt(
                        paymentReceiptId: $receipt->id,
                        counterpartyId: $expectedCounterpartyId,
                        amount: $remainingMoney->getAmount(),
                        actor: $actor,
                        creditDate: $allocationDate,
                        notes: $dto->notes
                            ? "{$dto->notes} (Sisa diparkir ke Saldo Kredit 2200)"
                            : "Sisa pembayaran {$receipt->receipt_number} diparkir ke Saldo Kredit Madrasah (2200)",
                        idempotencyKey: $creditKey
                    );
                    $receipt->refresh();
                }

                // 10. Persist compact batch provenance metadata for exact idempotency replay & conflict checks
                if ($batchKeyHash !== null) {
                    $meta = is_array($receipt->metadata) ? $receipt->metadata : [];
                    $meta['multi_batches'][$batchKeyHash] = [
                        'idempotency_key' => $dto->idempotencyKey,
                        'payload_hash' => $payloadFingerprint,
                        'remaining_action' => $dto->remainingAction,
                        'allocation_ids' => array_map(fn (ReceivableAllocation $a) => $a->id, $allocations),
                        'credit_balance_id' => $creditBalance?->id,
                        'executed_at' => now()->toIso8601String(),
                    ];
                    $receipt->metadata = $meta;
                    $receipt->save();
                }

                $freshReceipt = $receipt->fresh(['bankAccount', 'counterparty', 'bankTransaction', 'creator']);
                $result = $this->formatMultiAllocationResult(
                    receipt: $freshReceipt,
                    allocations: $allocations,
                    creditBalance: $creditBalance,
                    remainingAction: $dto->remainingAction,
                    replayed: false
                );

                AuditService::log(
                    action: 'MULTI_INVOICE_PAYMENT_ALLOCATED',
                    modelType: PaymentReceipt::class,
                    modelId: $receipt->id,
                    newValues: [
                        'receipt_number' => $receipt->receipt_number,
                        'counterparty_id' => $expectedCounterpartyId,
                        'allocation_ids' => array_map(fn (ReceivableAllocation $a) => $a->id, $allocations),
                        'allocated_count' => $result['allocated_count'],
                        'total_allocated_amount' => $result['total_allocated_amount'],
                        'parked_credit_amount' => $result['parked_credit_amount'],
                        'remaining_unallocated_amount' => $result['remaining_unallocated_amount'],
                        'remaining_action' => $dto->remainingAction,
                        'credit_balance_id' => $creditBalance?->id,
                    ],
                    notes: "Alokasi multi-tagihan {$receipt->receipt_number} ke {$result['allocated_count']} tagihan (total Rp {$result['total_allocated_amount']}, kredit 2200 Rp {$result['parked_credit_amount']}, sisa unallocated Rp {$result['remaining_unallocated_amount']})",
                    userId: $actor->id,
                    organizationId: $orgId
                );

                return $result;
            });
        } catch (QueryException $e) {
            // C-M2 Defense-in-depth: Catch ONLY uk_alloc_org_idempotency unique violation after clean rollback.
            // Never swallow unrelated DB errors; always verify payload fingerprint before returning replay.
            if ($batchKeyHash === null || ! $this->isAllocationIdempotencyUniqueViolation($e)) {
                throw $e;
            }

            $freshReceipt = PaymentReceipt::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->find($dto->paymentReceiptId);

            if (! $freshReceipt) {
                throw $e;
            }

            $replayed = $this->resolveExistingMultiBatchIdempotency(
                orgId: $orgId,
                batchKeyHash: $batchKeyHash,
                dto: $dto,
                receipt: $freshReceipt,
                normalizedLines: $normalizedLines,
                payloadFingerprint: $payloadFingerprint
            );

            if ($replayed !== null) {
                return $replayed;
            }

            throw $e;
        }
    }

    /**
     * Resolves an existing multi-invoice batch by (organization_id, batchKeyHash), verifying
     * receipt identity, canonical payload fingerprint, and persisted allocation amounts.
     * Throws BatchIdempotencyConflictException (409) on any mismatch.
     *
     * @param  array<int, string>  $normalizedLines
     * @return ?array<string, mixed>
     */
    private function resolveExistingMultiBatchIdempotency(
        int $orgId,
        string $batchKeyHash,
        AllocateMultiPaymentDTO $dto,
        PaymentReceipt $receipt,
        array $normalizedLines,
        string $payloadFingerprint
    ): ?array {
        $keyPrefix = "mb:{$batchKeyHash}:%";
        $existingRows = ReceivableAllocation::withoutGlobalScopes()
            ->with(['receivable.counterparty', 'paymentReceipt', 'journalEntry', 'generatedOverpaymentCredit'])
            ->where('organization_id', $orgId)
            ->where('idempotency_key', 'LIKE', $keyPrefix)
            ->orderBy('receivable_id', 'asc')
            ->get();

        if ($existingRows->isEmpty()) {
            return null;
        }

        $belongsToSameReceipt = $existingRows->every(
            fn (ReceivableAllocation $a) => (int) $a->payment_receipt_id === (int) $receipt->id
        );

        if (! $belongsToSameReceipt) {
            throw new BatchIdempotencyConflictException(
                (string) $dto->idempotencyKey,
                "Idempotency-Key '{$dto->idempotencyKey}' sudah digunakan untuk bukti penerimaan pembayaran lain."
            );
        }

        $storedMeta = is_array($receipt->metadata)
            ? ($receipt->metadata['multi_batches'][$batchKeyHash] ?? null)
            : null;

        $storedHash = is_array($storedMeta) ? ($storedMeta['payload_hash'] ?? null) : null;

        $actualRowsMap = [];
        foreach ($existingRows as $row) {
            $actualRowsMap[(int) $row->receivable_id] = Money::of($row->amount)->getAmount();
        }
        ksort($actualRowsMap, SORT_NUMERIC);

        if (($storedHash !== null && $storedHash !== $payloadFingerprint) || $actualRowsMap !== $normalizedLines) {
            throw new BatchIdempotencyConflictException((string) $dto->idempotencyKey);
        }

        $replayedCredit = null;
        if (is_array($storedMeta) && ! empty($storedMeta['credit_balance_id'])) {
            $replayedCredit = CounterpartyCreditBalance::withoutGlobalScopes()
                ->with(['counterparty', 'sourcePaymentReceipt', 'ledgerEntries'])
                ->where('organization_id', $orgId)
                ->find((int) $storedMeta['credit_balance_id']);
        }

        return $this->formatMultiAllocationResult(
            receipt: $receipt->fresh(['bankAccount', 'counterparty', 'bankTransaction', 'creator']),
            allocations: $existingRows->all(),
            creditBalance: $replayedCredit,
            remainingAction: $dto->remainingAction,
            replayed: true
        );
    }

    /**
     * Narrowly identifies unique constraint violations specifically on receivable_allocations idempotency key.
     */
    private function isAllocationIdempotencyUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $message = $e->getMessage();

        if ($sqlState === '23505') {
            return str_contains($message, 'uk_alloc_org_idempotency');
        }

        if ($sqlState === '23000' || $sqlState === '19') {
            return str_contains($message, 'uk_alloc_org_idempotency')
                || (str_contains($message, 'receivable_allocations') && str_contains($message, 'idempotency_key'));
        }

        return false;
    }

    /**
     * Atomically settles the Receivable Subledger after JournalPostingService::postSystemAutomated()
     * has verified all 11 Phase 7 gates and posted the GL journal (posted_by = NULL, posted_by_rule_id = $ruleId).
     * Intended to run inside the SAME DB::transaction() as AutoPostExecutionCoordinator::execute().
     */
    public function recordAutomatedAllocation(
        BusinessTransaction $transaction,
        JournalEntry $postedJournal,
        int $ruleId,
        ?User $receiptMaker = null
    ): ReceivableAllocation {
        return DB::transaction(function () use ($transaction, $postedJournal, $ruleId, $receiptMaker) {
            $orgId = (int) $transaction->organization_id;

            // Idempotency check: if allocation already exists for this automated journal, return it
            $existing = ReceivableAllocation::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('journal_entry_id', $postedJournal->id)
                ->where('status', AllocationStatus::ALLOCATED->value)
                ->first();

            if ($existing) {
                return $existing->fresh(['receivable', 'paymentReceipt', 'journalEntry']);
            }

            if (! $transaction->matched_receivable_id) {
                throw new InvalidArgumentException("BusinessTransaction #{$transaction->id} tidak memiliki matched_receivable_id.");
            }

            // DEC-P214-02: Automated receivable settlement MUST be backed by a verified Cash-In BankTransaction
            if (! $transaction->bank_transaction_id) {
                throw new InvalidArgumentException(
                    "BusinessTransaction #{$transaction->id} tidak terhubung ke mutasi bank Cash-In yang sah (DEC-P214-02)."
                );
            }

            $verifiedBankTx = BankTransaction::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('id', $transaction->bank_transaction_id)
                ->first();

            if (! $verifiedBankTx || ! $verifiedBankTx->isCashIn()) {
                throw new InvalidArgumentException(
                    "Mutasi bank #{$transaction->bank_transaction_id} pada BusinessTransaction #{$transaction->id} tidak valid atau bukan Cash-In."
                );
            }

            // Canonical Lock Order: Level 0 fiscal_periods already held by postSystemAutomated()
            // Level 1: payment_receipts (if already exists) -> Level 2: receivables
            $probeReceiptId = PaymentReceipt::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where(function ($q) use ($transaction) {
                    $q->where('business_transaction_id', $transaction->id);
                    if ($transaction->bank_transaction_id) {
                        $q->orWhere('bank_transaction_id', $transaction->bank_transaction_id);
                    }
                })
                ->value('id');

            $receipt = $probeReceiptId
                ? PaymentReceipt::withoutGlobalScopes()->where('id', $probeReceiptId)->lockForUpdate()->first()
                : null;

            // Level 2: Lock Receivable & verify exact match invariants
            $invoice = Receivable::withoutGlobalScopes()
                ->where('id', $transaction->matched_receivable_id)
                ->where('organization_id', $orgId)
                ->lockForUpdate()
                ->firstOrFail();

            $allocatedAmount = Money::of($transaction->amount);
            $invoiceOutstanding = Money::of($invoice->outstanding_amount);

            if (! $allocatedAmount->equals($invoiceOutstanding)) {
                throw new PaymentAmountMismatchException($allocatedAmount->getAmount(), $invoiceOutstanding->getAmount());
            }

            $allocationDate = $postedJournal->entry_date instanceof Carbon
                ? $postedJournal->entry_date->format('Y-m-d')
                : (string) $postedJournal->entry_date;

            if (! $receipt) {
                $bankTx = $transaction->bankTransaction;
                $bankAccountId = $bankTx?->bank_account_id
                    ?? $invoice->bank_account_id
                    ?? BankAccount::withoutGlobalScopes()->where('organization_id', $orgId)->value('id');

                $receiptNumber = app(PaymentReceiptNumberGenerator::class)->generate($orgId, Carbon::parse($allocationDate));

                $receipt = PaymentReceipt::create([
                    'organization_id' => $orgId,
                    'receipt_number' => $receiptNumber,
                    'bank_transaction_id' => $transaction->bank_transaction_id,
                    'business_transaction_id' => $transaction->id,
                    'gl_journal_entry_id' => $postedJournal->id,
                    'bank_account_id' => $bankAccountId,
                    'counterparty_id' => $invoice->counterparty_id,
                    'receipt_date' => $allocationDate,
                    'amount' => $allocatedAmount->getAmount(),
                    'allocated_amount' => $allocatedAmount->getAmount(),
                    'overpayment_amount' => '0.00',
                    'unallocated_amount' => '0.00',
                    'currency' => 'IDR',
                    'payment_method' => PaymentMethod::BANK_TRANSFER,
                    'status' => PaymentReceiptStatus::ALLOCATED,
                    'reference_number' => $bankTx?->reference_number ?? $transaction->transaction_number,
                    'payer_name' => $bankTx?->raw_counterparty_name ?? $invoice->counterparty?->name,
                    'description' => $transaction->description,
                    'metadata' => [
                        'source' => 'auto_post_receivable_payment',
                        'classification_rule_id' => $ruleId,
                        'business_transaction_id' => $transaction->id,
                    ],
                    'created_by' => $receiptMaker?->id,
                    'confirmed_by' => null,
                    'confirmed_at' => now(),
                ]);
            } else {
                $receipt->business_transaction_id = $transaction->id;
                $receipt->gl_journal_entry_id = $postedJournal->id;
                $receipt->counterparty_id = $invoice->counterparty_id;
                $receipt->allocated_amount = Money::of($receipt->allocated_amount)->add($allocatedAmount)->getAmount();
                $receipt->unallocated_amount = '0.00';
                $receipt->status = PaymentReceiptStatus::ALLOCATED;
                $receipt->review_reason = null;
                $receipt->confirmed_by = null;
                $receipt->confirmed_at = now();
                $receipt->save();
            }

            $allocationNumber = $this->generateAllocationNumber($orgId, $allocationDate);

            // Create Allocation Record (created_by = NULL: ZERO IDENTITY SPOOFING for automated system posting)
            $allocation = ReceivableAllocation::create([
                'organization_id' => $orgId,
                'receivable_id' => $invoice->id,
                'payment_receipt_id' => $receipt->id,
                'business_transaction_id' => $transaction->id,
                'journal_entry_id' => $postedJournal->id,
                'allocation_number' => $allocationNumber,
                'allocation_date' => $allocationDate,
                'amount' => $allocatedAmount->getAmount(),
                'overpayment_amount' => '0.00',
                'allocation_type' => 'automated_payment',
                'status' => AllocationStatus::ALLOCATED,
                'notes' => "Alokasi otomatis (Rule #{$ruleId}) pelunasan penuh tagihan {$invoice->receivable_number}",
                'created_by' => null,
            ]);

            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $postedJournal->id,
                'source_type' => 'receivable_allocation',
                'source_id' => $allocation->id,
                'business_transaction_id' => $transaction->id,
                'leg_role' => JournalEntrySource::ROLE_SECONDARY,
            ]);

            // Append immutable subledger credit entry (created_by = NULL: SYSTEM_DAEMON)
            $this->subledgerService->recordPaymentAllocation(
                invoice: $invoice,
                amount: $allocatedAmount->getAmount(),
                allocationDate: $allocationDate,
                referenceNumber: $receipt->receipt_number,
                journalEntryId: $postedJournal->id,
                actor: null,
                notes: "Alokasi otomatis (Rule #{$ruleId}) tagihan {$invoice->receivable_number} via {$receipt->receipt_number}",
                allocationId: $allocation->id
            );

            // Deterministically settle invoice to PAID (outstanding = 0.00)
            $newPaid = Money::of($invoice->paid_amount)->add($allocatedAmount);
            $waived = Money::of($invoice->waived_amount ?? '0.00');
            $newOutstanding = Money::of($invoice->original_amount)->subtract($newPaid)->subtract($waived);
            if ($newOutstanding->isNegative()) {
                throw new InsufficientOutstandingAmountException(
                    $allocatedAmount->getAmount(),
                    $invoiceOutstanding->getAmount(),
                    $invoice->receivable_number
                );
            }

            $invoice->paid_amount = $newPaid->getAmount();
            $invoice->outstanding_amount = $newOutstanding->getAmount();
            $invoice->status = $newOutstanding->isZero() ? InvoiceStatus::PAID : InvoiceStatus::PARTIALLY_PAID;
            $invoice->save();

            // P21.3 Full-Settlement Gate: release waiting internal allocation entitlements upon automated PAID
            if ($invoice->status === InvoiceStatus::PAID) {
                app(AllocationCalculationService::class)
                    ->releaseGatesForPaidReceivable((int) $invoice->id, $orgId);
            }

            // Mark BusinessTransaction match status as AUTO_ALLOCATED
            $transaction->receivable_match_status = ReceivableMatchStatus::AUTO_ALLOCATED->value;
            $transaction->save();

            AuditService::logSystem(
                action: 'RECEIVABLE_PAYMENT_AUTO_ALLOCATED',
                modelType: ReceivableAllocation::class,
                modelId: $allocation->id,
                newValues: [
                    'allocation_id' => $allocation->id,
                    'allocation_number' => $allocation->allocation_number,
                    'receivable_id' => $invoice->id,
                    'payment_receipt_id' => $receipt->id,
                    'business_transaction_id' => $transaction->id,
                    'journal_entry_id' => $postedJournal->id,
                    'posted_by_rule_id' => $ruleId,
                    'amount' => $allocatedAmount->getAmount(),
                ],
                notes: "Pelunasan piutang otomatis tagihan {$invoice->receivable_number} via Rule #{$ruleId} (Jurnal {$postedJournal->entry_number})",
                organizationId: $orgId
            );

            return $allocation->fresh(['receivable', 'paymentReceipt', 'journalEntry']);
        });
    }

    /**
     * Reverses an existing payment allocation (exact, partial, overpayment, or credit application).
     * Reverses the GL journal, restores invoice balance & status, restores receipt or credit balance.
     */
    public function reverse(int $allocationId, string $reason, User $actor, ?string $reversalDate = null): ReceivableAllocation
    {
        return DB::transaction(function () use ($allocationId, $reason, $actor, $reversalDate) {
            // Non-locking read to discover IDs so we acquire locks in canonical deadlock-free order
            $probe = ReceivableAllocation::withoutGlobalScopes()->findOrFail($allocationId);
            $orgId = (int) $probe->organization_id;

            $this->assertTenantAndActiveActor($actor, $orgId);

            $date = $reversalDate ?? $probe->allocation_date->format('Y-m-d');

            // Canonical Lock Order:
            // Level 0: fiscal_periods (with FOR UPDATE against TOCTOU & Fund-domain deadlocks)
            $this->fiscalPeriodService->ensureDateInOpenPeriod($date, $orgId, lockForUpdate: true);

            // Level 1: payment_receipts
            $receipt = $probe->payment_receipt_id
                ? PaymentReceipt::withoutGlobalScopes()->where('id', $probe->payment_receipt_id)->lockForUpdate()->firstOrFail()
                : null;

            // Level 2: receivables
            $invoice = Receivable::withoutGlobalScopes()
                ->where('id', $probe->receivable_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Level 3: counterparty_credit_balances (funding credit OR generated overpayment credit)
            $fundingCredit = $probe->credit_balance_id
                ? CounterpartyCreditBalance::withoutGlobalScopes()->where('id', $probe->credit_balance_id)->lockForUpdate()->firstOrFail()
                : null;

            $generatedCredit = CounterpartyCreditBalance::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('source_allocation_id', $probe->id)
                ->lockForUpdate()
                ->first();

            // Level 4: receivable_allocations
            $allocation = ReceivableAllocation::withoutGlobalScopes()
                ->where('id', $allocationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($allocation->isReversed()) {
                throw new InvalidArgumentException("Alokasi pembayaran #{$allocationId} telah dibalikkan (reversed) sebelumnya.");
            }

            // Level 5: receivable_ledger_entries
            $this->subledgerService->lockLatestEntry($orgId, (int) $invoice->counterparty_id);

            // If this allocation created an overpayment credit that was already applied elsewhere, reject reversal
            if ($generatedCredit && Money::of($generatedCredit->applied_amount)->isPositive()) {
                throw new InvalidArgumentException(
                    "Alokasi #{$allocation->id} menghasilkan saldo kredit {$generatedCredit->credit_number} yang sudah digunakan sebesar Rp {$generatedCredit->applied_amount}. Balikkan penggunaan kredit terlebih dahulu."
                );
            }

            // Reverse GL Journal Entry via Single Accounting Core
            $journal = $allocation->journalEntry;
            $reversalJournal = null;
            if ($journal && ! $journal->isReversed()) {
                $reversalJournal = $this->postingService->reverse(
                    $journal,
                    $actor,
                    $date,
                    "Pembalikan alokasi #{$allocation->id}: {$reason}"
                );
            }

            // Subledger debit mutation (reversing previous credit on reversalDate)
            $referenceNumber = $receipt?->receipt_number ?? $fundingCredit?->credit_number ?? $allocation->allocation_number ?? "ALLOC-{$allocation->id}";
            $this->subledgerService->recordAllocationReversal(
                invoice: $invoice,
                amount: (string) $allocation->amount,
                referenceNumber: $referenceNumber,
                journalEntryId: $reversalJournal?->id,
                actor: $actor,
                notes: "Pembalikan alokasi {$allocation->allocation_number}: {$reason}",
                allocationId: $allocation->id,
                reversalDate: $date
            );

            // Restore invoice balance & status deterministically (PAID -> PARTIALLY_PAID or ISSUED)
            $allocAmount = Money::of($allocation->amount);
            $newPaid = Money::of($invoice->paid_amount)->subtract($allocAmount);
            if ($newPaid->isNegative()) {
                $newPaid = Money::zero();
            }
            $waived = Money::of($invoice->waived_amount ?? '0.00');
            $newOutstanding = Money::of($invoice->original_amount)->subtract($newPaid)->subtract($waived);
            $invoice->paid_amount = $newPaid->getAmount();
            $invoice->outstanding_amount = $newOutstanding->getAmount();
            $invoice->status = $newPaid->isZero() ? InvoiceStatus::ISSUED : InvoiceStatus::PARTIALLY_PAID;
            $invoice->save();

            // P21.3 Full-Settlement Gate: relock undisbursed entitlements when receivable reverts from PAID
            if ($invoice->status !== InvoiceStatus::PAID) {
                app(AllocationCalculationService::class)
                    ->relockGatesForUnpaidReceivable((int) $invoice->id, $orgId);
            }

            // Reverse generated overpayment credit if any
            if ($generatedCredit) {
                $this->creditBalanceService->reverseUnusedCredit(
                    lockedCredit: $generatedCredit,
                    reversalDate: $date,
                    reversalJournalId: $reversalJournal?->id,
                    reason: $reason,
                    actor: $actor
                );
            }

            // Restore funding credit balance if allocation came from credit application
            if ($fundingCredit) {
                $this->creditBalanceService->reverseApplication(
                    lockedCredit: $fundingCredit,
                    lockedAllocation: $allocation,
                    reversalDate: $date,
                    reversalJournalId: $reversalJournal?->id,
                    reason: $reason,
                    actor: $actor
                );
            }

            // Restore payment receipt balance & status if allocation came from payment receipt
            if ($receipt) {
                $overpay = Money::of($allocation->overpayment_amount ?? '0.00');
                $restoredTotal = $allocAmount->add($overpay);

                $newReceiptAllocated = Money::of($receipt->allocated_amount)->subtract($allocAmount);
                if ($newReceiptAllocated->isNegative()) {
                    $newReceiptAllocated = Money::zero();
                }

                $newReceiptOverpayment = Money::of($receipt->overpayment_amount)->subtract($overpay);
                if ($newReceiptOverpayment->isNegative()) {
                    $newReceiptOverpayment = Money::zero();
                }

                $newReceiptUnallocated = Money::of($receipt->unallocated_amount)->add($restoredTotal);
                $receiptTotal = Money::of($receipt->amount);
                if ($newReceiptUnallocated->isGreaterThan($receiptTotal)) {
                    $newReceiptUnallocated = $receiptTotal;
                }

                $receipt->allocated_amount = $newReceiptAllocated->getAmount();
                $receipt->overpayment_amount = $newReceiptOverpayment->getAmount();
                $receipt->unallocated_amount = $newReceiptUnallocated->getAmount();

                if ($newReceiptUnallocated->equals($receiptTotal)) {
                    $receipt->status = $receipt->counterparty_id
                        ? PaymentReceiptStatus::IDENTIFIED
                        : PaymentReceiptStatus::RECEIVED;
                    $receipt->confirmed_by = null;
                    $receipt->confirmed_at = null;
                } else {
                    $receipt->status = PaymentReceiptStatus::PARTIALLY_ALLOCATED;
                }
                $receipt->save();
            }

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

            return $allocation->fresh(['receivable', 'paymentReceipt', 'creditBalance', 'reversalJournalEntry']);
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

        $eligibleStatusValues = [
            InvoiceStatus::ISSUED->value,
            InvoiceStatus::PARTIALLY_PAID->value,
            InvoiceStatus::OVERDUE->value,
            InvoiceStatus::OUTSTANDING->value,
        ];

        $query = Receivable::withoutGlobalScopes()
            ->with(['counterparty'])
            ->where('organization_id', $orgId)
            ->whereIn('status', $eligibleStatusValues);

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

        // Check if there are invoices matching counterparty with different amount (partial or overpayment candidates)
        $otherInvoices = Receivable::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('counterparty_id', $receipt->counterparty_id)
            ->whereIn('status', $eligibleStatusValues)
            ->where('outstanding_amount', '>', '0.00')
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
            ->with(['receivable.counterparty', 'paymentReceipt', 'creditBalance', 'journalEntry', 'creator']);

        if (! empty($filters['organization_id'])) {
            $query->where('organization_id', (int) $filters['organization_id']);
        }

        if (! empty($filters['receivable_id'])) {
            $query->where('receivable_id', (int) $filters['receivable_id']);
        }

        if (! empty($filters['payment_receipt_id'])) {
            $query->where('payment_receipt_id', (int) $filters['payment_receipt_id']);
        }

        if (! empty($filters['credit_balance_id'])) {
            $query->where('credit_balance_id', (int) $filters['credit_balance_id']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $perPage = (int) ($filters['per_page'] ?? 15);

        return $query->orderByDesc('allocation_date')->orderByDesc('id')->paginate($perPage);
    }

    /**
     * Gets full allocation history for a specific invoice.
     */
    public function getInvoiceAllocationHistory(int $invoiceId, int $organizationId): Collection
    {
        return ReceivableAllocation::withoutGlobalScopes()
            ->with(['paymentReceipt', 'creditBalance', 'journalEntry', 'reversalJournalEntry', 'creator'])
            ->where('organization_id', $organizationId)
            ->where('receivable_id', $invoiceId)
            ->orderBy('allocation_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Gets full allocation history for a specific payment receipt.
     */
    public function getReceiptAllocationHistory(int $receiptId, int $organizationId): Collection
    {
        return ReceivableAllocation::withoutGlobalScopes()
            ->with(['receivable.counterparty', 'generatedOverpaymentCredit', 'journalEntry', 'reversalJournalEntry', 'creator'])
            ->where('organization_id', $organizationId)
            ->where('payment_receipt_id', $receiptId)
            ->orderBy('allocation_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Gets an allocation by ID.
     */
    public function getAllocation(int $id, int $organizationId): ReceivableAllocation
    {
        return ReceivableAllocation::withoutGlobalScopes()
            ->with(['receivable.counterparty', 'paymentReceipt', 'creditBalance', 'generatedOverpaymentCredit', 'journalEntry', 'creator'])
            ->where('organization_id', $organizationId)
            ->where('id', $id)
            ->firstOrFail();
    }

    /**
     * Resolves exact allocated amount and overpayment amount enforcing strict P8.4 + P8.5 invariants.
     *
     * @return array{0: Money, 1: Money}
     */
    private function resolveAllocationAmounts(
        AllocatePaymentDTO $dto,
        Money $availableReceipt,
        Money $invoiceOutstanding,
        PaymentReceipt $receipt,
        Receivable $invoice
    ): array {
        // Case 1: P8.4 Exact Settlement Mode (no explicit amount, partial & overpayment both disabled)
        if ($dto->allocationAmount === null && ! $dto->allowPartial && ! $dto->allowOverpayment) {
            if (! $availableReceipt->equals($invoiceOutstanding)) {
                throw new PaymentAmountMismatchException($availableReceipt->getAmount(), $invoiceOutstanding->getAmount());
            }

            return [$availableReceipt, Money::zero()];
        }

        // Determine requested disbursement from receipt
        $requested = $dto->allocationAmount !== null
            ? Money::of($dto->allocationAmount)
            : $availableReceipt;

        if (! $requested->isPositive()) {
            throw new InvalidArgumentException('Nominal alokasi pembayaran harus lebih besar dari Rp 0,00.');
        }

        if ($requested->isGreaterThan($availableReceipt)) {
            throw new InsufficientReceiptBalanceException(
                $requested->getAmount(),
                $availableReceipt->getAmount(),
                $receipt->receipt_number
            );
        }

        // Requested > Invoice Outstanding => Overpayment check
        if ($requested->isGreaterThan($invoiceOutstanding)) {
            if (! $dto->allowOverpayment) {
                throw new InsufficientOutstandingAmountException(
                    $requested->getAmount(),
                    $invoiceOutstanding->getAmount(),
                    $invoice->receivable_number
                );
            }

            return [$invoiceOutstanding, $requested->subtract($invoiceOutstanding)];
        }

        // Requested < Invoice Outstanding => Partial payment check
        if ($requested->isLessThan($invoiceOutstanding) && ! $dto->allowPartial && $dto->allocationAmount === null) {
            throw new PaymentAmountMismatchException($requested->getAmount(), $invoiceOutstanding->getAmount());
        }

        return [$requested, Money::zero()];
    }

    /**
     * Enforces DEC-P214-02: Non-cash payment receipts MUST be linked to an authoritative Cash-In BankTransaction,
     * cash payments MUST use an active cash account (type 'cash'), and unverified transfer claims cannot settle invoices.
     */
    private function assertReceiptVerifiedForAllocation(PaymentReceipt $receipt, int $organizationId): void
    {
        if ($receipt->payment_method !== PaymentMethod::CASH && $receipt->bank_transaction_id === null) {
            throw new InvalidArgumentException(
                "Bukti penerimaan transfer bank {$receipt->receipt_number} belum terhubung ke mutasi bank Cash-In yang terverifikasi (DEC-P214-02). Hubungkan ke mutasi bank terlebih dahulu sebelum melunasi tagihan."
            );
        }

        if ($receipt->payment_method === PaymentMethod::CASH) {
            $cashAccount = BankAccount::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $receipt->bank_account_id)
                ->first();
            if (! $cashAccount || $cashAccount->type !== BankAccount::TYPE_CASH) {
                throw new InvalidArgumentException(
                    "Bukti penerimaan tunai {$receipt->receipt_number} wajib terhubung ke rekening Kas Tunai (type 'cash')."
                );
            }
        }

        if (
            $receipt->status === PaymentReceiptStatus::REQUIRES_REVIEW
            && (
                $receipt->bank_transaction_id === null
                || str_starts_with((string) $receipt->review_reason, 'UNVERIFIED_BANK_TRANSFER')
            )
        ) {
            throw new InvalidArgumentException(
                "Bukti penerimaan {$receipt->receipt_number} berstatus PERLU PEMERIKSAAN (requires_review) dan tidak dapat dialokasikan sebelum diverifikasi."
            );
        }

        if ($receipt->bank_transaction_id !== null) {
            $bankTx = BankTransaction::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $receipt->bank_transaction_id)
                ->first();

            if (! $bankTx || ! $bankTx->isCashIn()) {
                throw new InvalidArgumentException(
                    "Mutasi bank #{$receipt->bank_transaction_id} pada bukti penerimaan {$receipt->receipt_number} tidak valid atau bukan transaksi Cash-In."
                );
            }
        }
    }

    /**
     * @param  list<ReceivableAllocation>  $allocations
     * @return array{
     *     payment_receipt: PaymentReceipt,
     *     allocations: list<ReceivableAllocation>,
     *     credit_balance: ?CounterpartyCreditBalance,
     *     allocated_count: int,
     *     total_allocated_amount: string,
     *     parked_credit_amount: string,
     *     remaining_unallocated_amount: string,
     *     remaining_action: string,
     *     replayed: bool
     * }
     */
    private function formatMultiAllocationResult(
        PaymentReceipt $receipt,
        array $allocations,
        ?CounterpartyCreditBalance $creditBalance,
        string $remainingAction,
        bool $replayed
    ): array {
        $totalAllocated = '0.00';
        foreach ($allocations as $alloc) {
            $totalAllocated = bcadd($totalAllocated, Money::of($alloc->amount)->getAmount(), 2);
        }

        return [
            'payment_receipt' => $receipt,
            'allocations' => $allocations,
            'credit_balance' => $creditBalance,
            'allocated_count' => count($allocations),
            'total_allocated_amount' => $totalAllocated,
            'parked_credit_amount' => $creditBalance ? Money::of($creditBalance->original_amount)->getAmount() : '0.00',
            'remaining_unallocated_amount' => Money::of($receipt->unallocated_amount)->getAmount(),
            'remaining_action' => $remainingAction,
            'replayed' => $replayed,
        ];
    }

    /**
     * Resolves the Maker user strictly within the same tenant (fail-closed, DEC-002).
     * Prohibits null-creator bypass and cross-tenant user fallback.
     */
    private function resolveJournalMaker(?int $creatorId, int $organizationId, User $actor): User
    {
        if ($creatorId === null) {
            throw new InactiveActorException(
                "Identitas pembuat bukti penerimaan (created_by) tidak tersedia pada organisasi #{$organizationId}; alokasi ditolak (DEC-002)."
            );
        }

        if ((int) $creatorId === (int) $actor->id) {
            throw new PaymentReceiptSelfApprovalException($actor->id);
        }

        $draftMaker = User::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('id', $creatorId)
            ->first();

        if (! $draftMaker) {
            throw new InactiveActorException(
                "Pembuat bukti penerimaan (#{$creatorId}) tidak ditemukan pada organisasi #{$organizationId}; fallback lintas tenant dilarang (DEC-002)."
            );
        }

        return $draftMaker;
    }

    private function assertTenantAndActiveActor(User $actor, int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Operasi untuk organisasi #{$organizationId} tidak sesuai dengan tenant aktif #".TenantContext::getTenantId()
            );
        }

        if (! $actor->is_active) {
            throw new InactiveActorException("Pengguna #{$actor->id} berstatus tidak aktif dan dilarang memproses alokasi pembayaran.");
        }

        $org = Organization::withoutGlobalScopes()->find($organizationId);
        if (! $org || ! $org->is_active) {
            throw new InactiveActorException("Organisasi #{$organizationId} berstatus tidak aktif.");
        }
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
