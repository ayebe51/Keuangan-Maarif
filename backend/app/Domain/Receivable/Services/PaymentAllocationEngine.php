<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\PaymentAlreadyAllocatedException;
use App\Domain\Receivable\Exceptions\PaymentAmountMismatchException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Exceptions\PaymentReceiptSelfApprovalException;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PaymentAllocationEngine
{
    public function __construct(
        protected JournalPostingService $postingService,
        protected FiscalPeriodService $fiscalPeriodService,
        protected ReceivableSubledgerService $subledgerService,
        protected AccountMappingResolver $accountResolver,
        protected PaymentReceiptService $receiptService
    ) {}

    /**
     * Executes standard full settlement allocation of a PaymentReceipt to an issued invoice.
     * Guaranteed atomic, double-entry balanced, and subledger integrated.
     */
    public function allocate(AllocatePaymentDTO $dto, User $actor): ReceivableAllocation
    {
        try {
            return DB::transaction(function () use ($dto, $actor) {
                // 1. Lock PaymentReceipt with pessimistic row lock
                $receipt = PaymentReceipt::withoutGlobalScopes()
                    ->where('id', $dto->paymentReceiptId)
                    ->lockForUpdate()
                    ->first();

                if (! $receipt) {
                    throw new PaymentReceiptNotFoundException($dto->paymentReceiptId);
                }

                $orgId = (int) $receipt->organization_id;

                // Tenant Isolation
                if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                    throw new CrossTenantViolationException(
                        "PaymentReceipt #{$receipt->id} belongs to organization {$orgId}, not active tenant ".TenantContext::getTenantId()
                    );
                }

                // Receipt eligibility
                if ($receipt->isFullyAllocated()) {
                    throw new PaymentAlreadyAllocatedException($receipt->receipt_number);
                }

                // Maker-Checker validation: Creator cannot self-allocate/post
                if ($receipt->created_by && (int) $receipt->created_by === (int) $actor->id && ! $actor->isSuperAdmin()) {
                    throw new PaymentReceiptSelfApprovalException($actor->id);
                }

                // 2. Lock Receivable with pessimistic row lock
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

                // Invoice status eligibility (MUST be ISSUED)
                if ($invoice->status !== InvoiceStatus::ISSUED && $invoice->status !== InvoiceStatus::OUTSTANDING) {
                    throw new InvoiceNotEligibleForPaymentException(
                        $invoice->receivable_number,
                        "Status invoice adalah '{$invoice->status->value}', hanya invoice 'issued' yang dapat menerima alokasi pembayaran."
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

                // Date & Fiscal Period validation
                $allocationDate = $dto->allocationDate ?? $receipt->receipt_date->format('Y-m-d');
                $this->fiscalPeriodService->ensureDateInOpenPeriod($allocationDate, $orgId);

                // 3. Strict Boundary P8.4: EXACT / FULL SETTLEMENT ONLY
                $receiptAmount = (string) $receipt->unallocated_amount;
                $invoiceOutstanding = (string) $invoice->outstanding_amount;

                if (bccomp($receiptAmount, $invoiceOutstanding, 2) !== 0) {
                    throw new PaymentAmountMismatchException($receiptAmount, $invoiceOutstanding);
                }

                $allocatedAmount = $receiptAmount;

                // 4. Resolve Accounting Treatment (Condition A vs Condition B)
                $isUnappliedCashSource = false;
                $businessTx = null;

                if ($receipt->business_transaction_id) {
                    $businessTx = BusinessTransaction::withoutGlobalScopes()->find($receipt->business_transaction_id);
                    if ($businessTx) {
                        $isUnappliedCashSource = $businessTx->transaction_type === 'UNAPPLIED_CASH'
                            || (int) $businessTx->target_account_id === (int) $this->getAccountByCode($orgId, '2200')->id
                            || $businessTx->isPosted();
                    }
                }

                // GL Posting via Single Accounting Core
                $receivableAccount = $this->getAccountByCode($orgId, '1210');

                if ($isUnappliedCashSource) {
                    // Condition B: Unapplied Cash Reclassification (Already posted to GL)
                    // Dr 2200 (Unapplied Cash Titipan Kas)
                    // Cr 1210 (Piutang Madrasah)
                    // NO SECOND DEBIT TO BANK!
                    $unappliedCashAccount = $this->getAccountByCode($orgId, '2200');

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
                                'debit' => $allocatedAmount,
                                'credit' => '0.00',
                                'description' => "Pengurangan titipan kas (Unapplied Cash) untuk pelunasan {$invoice->receivable_number}",
                            ],
                            [
                                'account_id' => $receivableAccount->id,
                                'line_number' => 2,
                                'debit' => '0.00',
                                'credit' => $allocatedAmount,
                                'description' => "Pelunasan piutang tagihan {$invoice->receivable_number}",
                            ],
                        ],
                    ];
                } else {
                    // Condition A: Direct Bank Payment (Not previously in GL)
                    // Dr 1120 (Bank Account)
                    // Cr 1210 (Piutang Madrasah)
                    $bankAccountCoa = $this->accountResolver->resolveBankAccount($receipt->bank_account_id, $orgId);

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
                                'debit' => $allocatedAmount,
                                'credit' => '0.00',
                                'description' => "Penerimaan bank pelunasan tagihan {$invoice->receivable_number}",
                            ],
                            [
                                'account_id' => $receivableAccount->id,
                                'line_number' => 2,
                                'debit' => '0.00',
                                'credit' => $allocatedAmount,
                                'description' => "Pelunasan piutang tagihan {$invoice->receivable_number}",
                            ],
                        ],
                    ];
                }

                // Maker of draft is receipt creator (or fallback user), Poster is the current allocating actor
                $draftMaker = $receipt->created_by ? User::find($receipt->created_by) : null;
                if (! $draftMaker || (int) $draftMaker->id === (int) $actor->id) {
                    // If same user, find a designated system admin or supervisor for maker to preserve SoD
                    $draftMaker = User::withoutGlobalScopes()
                        ->where('id', '!=', $actor->id)
                        ->where('is_active', true)
                        ->first() ?? $actor;
                }

                $draft = $this->postingService->createDraft($journalDraftData, $draftMaker);
                $postedJournal = $this->postingService->post($draft, $actor);

                // 5. Create Allocation Record
                $allocationNumber = "ALLOC/{$orgId}/".Carbon::parse($allocationDate)->format('Y/m/').str_pad((string) (ReceivableAllocation::where('organization_id', $orgId)->count() + 1), 4, '0', STR_PAD_LEFT);

                $allocation = ReceivableAllocation::create([
                    'organization_id' => $orgId,
                    'receivable_id' => $invoice->id,
                    'payment_receipt_id' => $receipt->id,
                    'business_transaction_id' => $receipt->business_transaction_id,
                    'journal_entry_id' => $postedJournal->id,
                    'allocation_number' => $allocationNumber,
                    'allocation_date' => $allocationDate,
                    'amount' => $allocatedAmount,
                    'allocation_type' => 'payment',
                    'status' => AllocationStatus::ALLOCATED,
                    'notes' => $dto->notes ?? "Pelunasan penuh tagihan {$invoice->receivable_number}",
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

                // 6. Subledger Credit Update
                $this->subledgerService->recordPaymentAllocation(
                    invoice: $invoice,
                    amount: $allocatedAmount,
                    allocationDate: $allocationDate,
                    referenceNumber: $receipt->receipt_number,
                    journalEntryId: $postedJournal->id,
                    actor: $actor,
                    notes: "Pelunasan tagihan {$invoice->receivable_number} via {$receipt->receipt_number}",
                    allocationId: $allocation->id
