<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocateMultiPaymentDTO;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\Exceptions\BatchIdempotencyConflictException;
use App\Domain\Receivable\Exceptions\ClosedPeriodPaymentAllocationException;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\InsufficientOutstandingAmountException;
use App\Domain\Receivable\Exceptions\InsufficientReceiptBalanceException;
use App\Domain\Receivable\Exceptions\InvalidCreditBalanceUsageException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\PaymentAlreadyAllocatedException;
use App\Domain\Receivable\Exceptions\PaymentAmountMismatchException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Exceptions\PaymentReceiptSelfApprovalException;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\ReceivableBankMatchingService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PaymentAllocationController extends Controller
{
    public function __construct(
        protected PaymentAllocationEngine $allocationEngine,
        protected ReceivableBankMatchingService $bankMatchingService
    ) {}

    /**
     * Lists payment allocations for the active tenant.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->canViewReceivables($user)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat alokasi pembayaran.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        $filters = [
            'organization_id' => $tenantId,
            'receivable_id' => $request->query('receivable_id'),
            'payment_receipt_id' => $request->query('payment_receipt_id'),
            'credit_balance_id' => $request->query('credit_balance_id'),
            'status' => $request->query('status'),
            'per_page' => $request->query('per_page', 25),
        ];

        $allocations = $this->allocationEngine->listAllocations($filters);

        return response()->json($allocations);
    }

    /**
     * Allocates a payment receipt to an eligible invoice.
     * Preserves P8.4 exact settlement by default; supports P8.5 partial & overpayment flags and Idempotency-Key.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->canAllocate($user)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melakukan alokasi pembayaran.'], 403);
        }

        $validated = $request->validate([
            'payment_receipt_id' => 'required|integer',
            'invoice_id' => 'required|integer',
            'amount' => 'nullable|numeric|min:0.01',
            'allocation_amount' => 'nullable|numeric|min:0.01',
            'allow_partial' => 'nullable|boolean',
            'allow_overpayment' => 'nullable|boolean',
            'allocation_date' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ]);

        $validated['idempotency_key'] = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        return $this->executeAllocation($validated, $user, false, false);
    }

    /**
     * Dedicated P8.5 endpoint for partial payment allocation.
     */
    public function storePartial(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->canAllocate($user)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melakukan alokasi pembayaran sebagian.'], 403);
        }

        $validated = $request->validate([
            'payment_receipt_id' => 'required|integer',
            'invoice_id' => 'required|integer',
            'amount' => 'nullable|numeric|min:0.01',
            'allocation_amount' => 'nullable|numeric|min:0.01',
            'allocation_date' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ]);

        $validated['idempotency_key'] = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        return $this->executeAllocation($validated, $user, true, false);
    }

    /**
     * Dedicated P8.5 endpoint for overpayment-enabled settlement (caps AR at outstanding, creates credit balance).
     */
    public function storeOverpayment(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->canAllocate($user)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melakukan alokasi pembayaran dengan overpayment.'], 403);
        }

        $validated = $request->validate([
            'payment_receipt_id' => 'required|integer',
            'invoice_id' => 'required|integer',
            'amount' => 'nullable|numeric|min:0.01',
            'allocation_amount' => 'nullable|numeric|min:0.01',
            'allow_partial' => 'nullable|boolean',
            'allocation_date' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ]);

        $validated['idempotency_key'] = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        return $this->executeAllocation($validated, $user, (bool) ($validated['allow_partial'] ?? false), true);
    }

    /**
     * Atomic all-or-nothing multi-invoice allocation across any BillingType (DEC-P214-03).
     * POST /api/v1/receivable-allocations/multi
     */
    public function storeMulti(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->canAllocate($user)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melakukan alokasi pembayaran multi-tagihan.'], 403);
        }

        $validated = $request->validate([
            'payment_receipt_id' => 'required|integer',
            'counterparty_id' => 'nullable|integer',
            'allocation_date' => 'nullable|date',
            'remaining_action' => 'nullable|string|in:keep_unallocated,park_as_credit',
            'notes' => 'nullable|string|max:500',
            'idempotency_key' => 'nullable|string|max:120',
            'allocations' => 'required|array|min:1',
            'allocations.*.receivable_id' => 'required|integer',
            'allocations.*.amount' => 'required|numeric|min:0.01',
        ]);

        $validated['idempotency_key'] = $request->header('Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);

        try {
            $dto = AllocateMultiPaymentDTO::fromArray($validated);
            $result = $this->allocationEngine->allocateMulti($dto, $user);

            return response()->json([
                'message' => ($result['replayed'] ?? false)
                    ? 'Permintaan alokasi multi-tagihan telah diproses sebelumnya (idempotent replay).'
                    : 'Alokasi multi-tagihan berhasil diposting secara atomik.',
                'data' => $result,
            ], ($result['replayed'] ?? false) ? 200 : 201);
        } catch (PaymentReceiptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (BatchIdempotencyConflictException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'IDEMPOTENCY_CONFLICT',
                'idempotency_key' => $e->idempotencyKey,
            ], 409);
        } catch (PaymentReceiptSelfApprovalException|CrossTenantPaymentAllocationException|CrossTenantViolationException|InactiveActorException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ClosedFiscalPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (
            InvoiceNotEligibleForPaymentException|
            PaymentAlreadyAllocatedException|
            PaymentAmountMismatchException|
            InsufficientReceiptBalanceException|
            InsufficientOutstandingAmountException|
            InvalidCreditBalanceUsageException|
            ClosedPeriodPaymentAllocationException|
            InvalidArgumentException $e
        ) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Displays a single payment allocation.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $this->canViewReceivables($user)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat detail alokasi.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        try {
            $allocation = $this->allocationEngine->getAllocation($id, $tenantId);

            return response()->json(['data' => $allocation]);
        } catch (\Exception $e) {
            return response()->json(['message' => "Alokasi pembayaran #{$id} tidak ditemukan."], 404);
        }
    }

    /**
     * Lists full payment allocation history for a specific invoice (tenant-scoped).
     */
    public function invoiceHistory(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $this->canViewReceivables($user)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat riwayat alokasi tagihan.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        $invoice = Receivable::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->find($id);

        if (! $invoice) {
            return response()->json(['message' => "Tagihan #{$id} tidak ditemukan pada organisasi aktif."], 404);
        }

        $history = $this->allocationEngine->getInvoiceAllocationHistory($id, $tenantId);

        return response()->json([
            'data' => [
                'receivable_id' => $invoice->id,
                'receivable_number' => $invoice->receivable_number,
                'original_amount' => (string) $invoice->original_amount,
                'paid_amount' => (string) $invoice->paid_amount,
                'outstanding_amount' => (string) $invoice->outstanding_amount,
                'status' => $invoice->status->value,
                'allocations' => $history,
            ],
        ]);
    }

    /**
     * Lists full payment allocation history for a specific payment receipt (tenant-scoped).
     */
    public function receiptHistory(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $this->canViewReceivables($user)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat riwayat alokasi bukti pembayaran.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        $receipt = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->find($id);

        if (! $receipt) {
            return response()->json(['message' => "Bukti penerimaan #{$id} tidak ditemukan pada organisasi aktif."], 404);
        }

        $history = $this->allocationEngine->getReceiptAllocationHistory($id, $tenantId);

        return response()->json([
            'data' => [
                'payment_receipt_id' => $receipt->id,
                'receipt_number' => $receipt->receipt_number,
                'amount' => (string) $receipt->amount,
                'allocated_amount' => (string) $receipt->allocated_amount,
                'overpayment_amount' => (string) $receipt->overpayment_amount,
                'unallocated_amount' => (string) $receipt->unallocated_amount,
                'status' => $receipt->status->value,
                'allocations' => $history,
            ],
        ]);
    }

    /**
     * Deterministically matches incoming bank/business transactions against eligible open invoices
     * and optionally executes Phase 7 Auto-Post + Subledger Settlement for exact matches (P8.6).
     */
    public function autoMatch(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->canAllocate($user)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menjalankan pencocokan otomatis piutang.'], 403);
        }

        $validated = $request->validate([
            'business_transaction_id' => 'nullable|integer',
            'bank_transaction_id' => 'nullable|integer',
            'business_transaction_ids' => 'nullable|array',
            'business_transaction_ids.*' => 'integer',
            'execute_auto_post' => 'nullable|boolean',
            'limit' => 'nullable|integer|min:1|max:200',
        ]);

        $tenantId = (int) TenantContext::getTenantId();
        $executeAutoPost = (bool) ($validated['execute_auto_post'] ?? true);

        try {
            if (! empty($validated['bank_transaction_id'])) {
                $match = $this->bankMatchingService->matchBankTransaction((int) $validated['bank_transaction_id'], $user);
                $result = $executeAutoPost && $match->isExactMatch()
                    ? $this->bankMatchingService->matchAndAutoPost($match->businessTransactionId, true, $user)
                    : [
                        'business_transaction_id' => $match->businessTransactionId,
                        'match_status' => $match->status->value,
                        'match_reason_code' => $match->reasonCode,
                        'match_message' => $match->message,
                        'matched_receivable_id' => $match->matchedReceivableId,
                        'candidate_receivable_ids' => $match->candidateReceivableIds,
                        'counterparty_id' => $match->counterpartyId,
                        'auto_post_attempted' => false,
                        'auto_posted' => false,
                        'auto_post_outcome' => null,
                        'auto_post_reason_code' => null,
                        'journal_entry_id' => null,
                        'allocation_id' => null,
                    ];

                return response()->json([
                    'message' => 'Evaluasi pencocokan transaksi bank ke piutang selesai.',
                    'data' => $result,
                ], 200);
            }

            if (! empty($validated['business_transaction_id'])) {
                $result = $this->bankMatchingService->matchAndAutoPost(
                    (int) $validated['business_transaction_id'],
                    $executeAutoPost,
                    $user
                );

                return response()->json([
                    'message' => 'Evaluasi pencocokan transaksi ke piutang selesai.',
                    'data' => $result,
                ], 200);
            }

            $ids = array_map('intval', $validated['business_transaction_ids'] ?? []);
            $limit = (int) ($validated['limit'] ?? 50);

            $summary = $this->bankMatchingService->matchBatch(
                organizationId: $tenantId,
                businessTransactionIds: $ids,
                executeAutoPost: $executeAutoPost,
                limit: $limit,
                actor: $user
            );

            return response()->json([
                'message' => 'Evaluasi batch pencocokan transaksi bank ke piutang selesai.',
                'data' => $summary,
            ], 200);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Reverses an existing payment allocation.
     */
    public function reverse(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $this->canReverse($user)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin membalik alokasi pembayaran.'], 403);
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:255',
            'reversal_date' => 'nullable|date',
        ]);

        try {
            $reversed = $this->allocationEngine->reverse(
                $id,
                $validated['reason'],
                $user,
                $validated['reversal_date'] ?? null
            );

            return response()->json([
                'message' => 'Alokasi pembayaran berhasil dibalikkan dan jurnal pembalik telah diposting.',
                'data' => $reversed,
            ]);
        } catch (CrossTenantViolationException|InactiveActorException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ClosedFiscalPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (InvalidCreditBalanceUsageException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function executeAllocation(array $validated, User $user, bool $forcePartial, bool $forceOverpayment): JsonResponse
    {
        try {
            if ($forcePartial) {
                $validated['allow_partial'] = true;
            }
            if ($forceOverpayment) {
                $validated['allow_overpayment'] = true;
            }

            $dto = AllocatePaymentDTO::fromArray($validated);
            $allocation = $this->allocationEngine->allocate($dto, $user);

            return response()->json([
                'message' => 'Alokasi pembayaran berhasil dieksekusi dan jurnal pelunasan telah diposting.',
                'data' => $allocation,
            ], 201);
        } catch (PaymentReceiptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (PaymentReceiptSelfApprovalException|CrossTenantPaymentAllocationException|CrossTenantViolationException|InactiveActorException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ClosedFiscalPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (
            InvoiceNotEligibleForPaymentException|
            PaymentAlreadyAllocatedException|
            PaymentAmountMismatchException|
            InsufficientReceiptBalanceException|
            InsufficientOutstandingAmountException|
            InvalidCreditBalanceUsageException|
            ClosedPeriodPaymentAllocationException|
            InvalidArgumentException $e
        ) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function canViewReceivables(User $user): bool
    {
        return $this->hasAnyPermission($user, ['receivable.view', 'report.view', 'audit.view', 'journal.view']);
    }

    private function canAllocate(User $user): bool
    {
        return $this->hasAnyPermission($user, ['receivable.allocate', 'journal.approve', 'journal.post']);
    }

    private function canReverse(User $user): bool
    {
        return $this->hasAnyPermission($user, ['journal.reverse', 'journal.approve']);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function hasAnyPermission(User $user, array $permissions): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach ($permissions as $permission) {
            try {
                if ($user->hasPermissionTo($permission) || $user->can($permission)) {
                    return true;
                }
            } catch (\Throwable) {
                // Continue checking remaining permissions
            }
        }

        return false;
    }
}
