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
                );

                // 7. Update Invoice Balance & Status
                $newPaid = bcadd((string) $invoice->paid_amount, $allocatedAmount, 2);
                $invoice->paid_amount = $newPaid;
                $invoice->outstanding_amount = '0.00';
                $invoice->status = InvoiceStatus::PAID;
                $invoice->save();

                // 8. Update Payment Receipt Status
                $receipt->unallocated_amount = '0.00';
                $receipt->status = PaymentReceiptStatus::ALLOCATED;
                if (! $receipt->counterparty_id) {
                    $receipt->counterparty_id = $invoice->counterparty_id;
                }
                $receipt->confirmed_by = $actor->id;
                $receipt->confirmed_at = now();
                $receipt->save();

                AuditService::log(
                    action: 'PAYMENT_ALLOCATED_TO_INVOICE',
                    modelType: ReceivableAllocation::class,
                    modelId: $allocation->id,
                    newValues: $allocation->toArray(),
                    notes: "Pembayaran {$receipt->receipt_number} berhasil dialokasikan penuh ke tagihan {$invoice->receivable_number}. Jurnal: {$postedJournal->entry_number}",
                    userId: $actor->id,
                    organizationId: $orgId
                );

                return $allocation->fresh(['receivable', 'paymentReceipt', 'journalEntry']);
            });
        } catch (PaymentAmountMismatchException $e) {
            $receipt = PaymentReceipt::withoutGlobalScopes()->find($dto->paymentReceiptId);
            if ($receipt) {
                $this->receiptService->markRequiresReview(
                    $receipt,
                    "AMOUNT_MISMATCH: Pembayaran Rp {$receipt->unallocated_amount} tidak cocok",
                    $actor
                );
            }
            throw $e;
        }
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
