<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\DTOs\ResolveUnappliedPaymentDTO;
use App\Domain\Receivable\Exceptions\CreditBalanceNotFoundException;
use App\Domain\Receivable\Exceptions\CreditBalanceSelfApplicationException;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\InsufficientCreditBalanceException;
use App\Domain\Receivable\Exceptions\InsufficientOutstandingAmountException;
use App\Domain\Receivable\Exceptions\InsufficientReceiptBalanceException;
use App\Domain\Receivable\Exceptions\InvalidCreditBalanceUsageException;
use App\Domain\Receivable\Exceptions\InvalidReceivableSubjectException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\PaymentAmountMismatchException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Exceptions\PaymentReceiptSelfApprovalException;
use App\Domain\Receivable\Services\CreditBalanceService;
use App\Domain\Receivable\Services\UnappliedPaymentResolutionService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CreditBalanceController extends Controller
{
    public function __construct(
        protected CreditBalanceService $creditBalanceService,
        protected UnappliedPaymentResolutionService $unappliedResolutionService
    ) {}

    /**
     * Lists counterparty credit balances for the active tenant.
     */
    public function index(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat saldo kredit.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        $credits = $this->creditBalanceService->list([
            'organization_id' => $tenantId,
            'counterparty_id' => $request->query('counterparty_id'),
            'status' => $request->query('status'),
            'credit_type' => $request->query('credit_type'),
            'source_payment_receipt_id' => $request->query('source_payment_receipt_id'),
            'only_available' => $request->boolean('only_available'),
            'per_page' => $request->query('per_page', 25),
        ]);

        return response()->json($credits);
    }

    /**
     * Shows a single credit balance with append-only ledger entries and source provenance.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat detail saldo kredit.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        try {
            $credit = $this->creditBalanceService->getCreditBalance($id, $tenantId);
            $reconstructed = $this->creditBalanceService->reconstructAvailableBalance($credit);

            return response()->json([
                'data' => $credit,
                'reconstructed_available_balance' => $reconstructed,
            ]);
        } catch (CreditBalanceNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Returns explicit credit summary for a counterparty separating unapplied cash vs overpayment credit vs available/refundable.
     */
    public function counterpartySummary(Request $request, int $counterpartyId): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat ringkasan saldo kredit lembaga.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        try {
            $summary = $this->creditBalanceService->getCounterpartyCreditSummary($tenantId, $counterpartyId);

            return response()->json(['data' => $summary]);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Explicitly approves a CounterpartyCreditBalance enforcing Maker-Checker (DEC-002).
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $this->canApplyCredit($user)) {
            return response()->json(['message' => 'Akses ditolak: Persetujuan saldo kredit memerlukan otorisasi resmi (journal.approve / approver).'], 403);
        }

        try {
            $credit = $this->creditBalanceService->approve($id, $user);

            return response()->json([
                'message' => 'Saldo kredit berhasil disetujui oleh Checker.',
                'data' => $credit,
            ], 200);
        } catch (CreditBalanceNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (CreditBalanceSelfApplicationException|CrossTenantViolationException|InactiveActorException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidCreditBalanceUsageException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Reverses an unused UNAPPLIED_CREDIT balance, restoring its source PaymentReceipt
     * and reversing the Condition A GL journal if applicable.
     */
    public function reverse(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $this->canReverseCredit($user)) {
            return response()->json(['message' => 'Akses ditolak: Pembalikan saldo kredit memerlukan otorisasi resmi (journal.reverse / journal.approve).'], 403);
        }

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
            'reversal_date' => 'nullable|date',
        ]);

        try {
            $reversed = $this->creditBalanceService->reverseUnappliedCredit(
                creditBalanceId: $id,
                reason: $validated['reason'],
                actor: $user,
                reversalDate: $validated['reversal_date'] ?? null
            );

            return response()->json([
                'message' => 'Saldo kredit titipan berhasil dibalikkan dan bukti penerimaan telah dipulihkan.',
                'data' => $reversed,
            ], 200);
        } catch (CreditBalanceNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (CreditBalanceSelfApplicationException|CrossTenantViolationException|InactiveActorException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ClosedFiscalPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (InvalidCreditBalanceUsageException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Applies an authorized credit balance to an eligible invoice (Dr 2200 / Cr 1210, ZERO Bank debit).
     */
    public function apply(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->canApplyCredit($user)) {
            return response()->json(['message' => 'Akses ditolak: Penggunaan saldo kredit memerlukan otorisasi resmi (journal.approve / approver).'], 403);
        }

        $validated = $request->validate([
            'credit_balance_id' => 'required|integer',
            'invoice_id' => 'required|integer',
            'amount' => 'required|numeric|min:0.01',
            'application_date' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ]);

        $validated['idempotency_key'] = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        try {
            $dto = ApplyCreditBalanceDTO::fromArray($validated);
            $allocation = $this->creditBalanceService->applyToInvoice($dto, $user);

            return response()->json([
                'message' => 'Saldo kredit berhasil diaplikasikan ke tagihan dan jurnal reklasifikasi (Dr 2200 / Cr 1210) telah diposting.',
                'data' => $allocation,
            ], 201);
        } catch (CreditBalanceNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (CreditBalanceSelfApplicationException|CrossTenantPaymentAllocationException|CrossTenantViolationException|InactiveActorException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ClosedFiscalPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (
            InsufficientCreditBalanceException|
            InsufficientOutstandingAmountException|
            InvalidCreditBalanceUsageException|
            InvoiceNotEligibleForPaymentException|
            InvalidArgumentException $e
        ) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Canonical PHASE_8_API_DESIGN endpoint: POST /api/v1/unapplied-cash/allocate-to-receivable
     * Supports allocating either an existing CounterpartyCreditBalance or an unapplied PaymentReceipt to an invoice.
     */
    public function allocateUnappliedToReceivable(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->canApplyCredit($user)) {
            return response()->json(['message' => 'Akses ditolak: Alokasi titipan kas ke piutang memerlukan otorisasi resmi.'], 403);
        }

        // Branch 1: Credit Balance application
        if ($request->filled('credit_balance_id')) {
            $validated = $request->validate([
                'credit_balance_id' => 'required|integer',
                'receivable_id' => 'required|integer',
                'allocation_amount' => 'required|numeric|min:0.01',
                'allocation_date' => 'nullable|date',
                'notes' => 'nullable|string|max:500',
            ]);

            $dto = ApplyCreditBalanceDTO::fromArray([
                'credit_balance_id' => $validated['credit_balance_id'],
                'invoice_id' => $validated['receivable_id'],
                'amount' => $validated['allocation_amount'],
                'application_date' => $validated['allocation_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'idempotency_key' => $request->header('Idempotency-Key') ?? $request->input('idempotency_key'),
            ]);

            try {
                $allocation = $this->creditBalanceService->applyToInvoice($dto, $user);

                return response()->json([
                    'message' => 'Titipan kas / saldo kredit berhasil dialokasikan ke tagihan.',
                    'data' => $allocation,
                ], 200);
            } catch (CreditBalanceNotFoundException $e) {
                return response()->json(['message' => $e->getMessage()], 404);
            } catch (CreditBalanceSelfApplicationException|CrossTenantPaymentAllocationException|CrossTenantViolationException|InactiveActorException $e) {
                return response()->json(['message' => $e->getMessage()], 403);
            } catch (ClosedFiscalPeriodException $e) {
                return response()->json(['message' => $e->getMessage()], 409);
            } catch (
                InsufficientCreditBalanceException|
                InsufficientOutstandingAmountException|
                InvalidCreditBalanceUsageException|
                InvoiceNotEligibleForPaymentException|
                InvalidArgumentException $e
            ) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        // Branch 2: Unapplied PaymentReceipt resolution to invoice
        $validated = $request->validate([
            'payment_receipt_id' => 'required|integer',
            'counterparty_id' => 'required|integer',
            'receivable_id' => 'required|integer',
            'allocation_amount' => 'nullable|numeric|min:0.01',
            'allocation_date' => 'nullable|date',
            'allow_partial' => 'nullable|boolean',
            'allow_overpayment' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
        ]);

        return $this->executeUnappliedResolution([
            'payment_receipt_id' => $validated['payment_receipt_id'],
            'counterparty_id' => $validated['counterparty_id'],
            'invoice_id' => $validated['receivable_id'],
            'allocation_amount' => $validated['allocation_amount'] ?? null,
            'resolution_date' => $validated['allocation_date'] ?? null,
            'allow_partial' => $validated['allow_partial'] ?? true,
            'allow_overpayment' => $validated['allow_overpayment'] ?? false,
            'notes' => $validated['notes'] ?? null,
            'idempotency_key' => $request->header('Idempotency-Key') ?? $request->input('idempotency_key'),
        ], $user);
    }

    /**
     * Resolves an unapplied / review-queued payment receipt explicitly after human review.
     */
    public function resolveUnappliedReceipt(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $this->canApplyCredit($user)) {
            return response()->json(['message' => 'Akses ditolak: Resolusi pembayaran belum teralokasi memerlukan otorisasi resmi.'], 403);
        }

        $validated = $request->validate([
            'counterparty_id' => 'required|integer',
            'invoice_id' => 'nullable|integer',
            'allocation_amount' => 'nullable|numeric|min:0.01',
            'resolution_date' => 'nullable|date',
            'allow_partial' => 'nullable|boolean',
            'allow_overpayment' => 'nullable|boolean',
            'park_as_credit' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
        ]);

        $validated['payment_receipt_id'] = $id;
        $validated['idempotency_key'] = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        return $this->executeUnappliedResolution($validated, $user);
    }

    /**
     * Lists unapplied payment receipts with GL 2200 provenance breakdown.
     */
    public function unappliedSummary(Request $request): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar pembayaran belum teralokasi.'], 403);
        }

        $tenantId = TenantContext::getTenantId();
        $summary = $this->unappliedResolutionService->getUnappliedSummary($tenantId);

        return response()->json(['data' => $summary]);
    }

    private function executeUnappliedResolution(array $data, User $user): JsonResponse
    {
        try {
            $dto = ResolveUnappliedPaymentDTO::fromArray($data);
            $result = $this->unappliedResolutionService->resolve($dto, $user);

            return response()->json([
                'message' => 'Pembayaran belum teralokasi berhasil diselesaikan.',
                'data' => $result,
            ], 200);
        } catch (PaymentReceiptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (PaymentReceiptSelfApprovalException|CrossTenantPaymentAllocationException|CrossTenantViolationException|InactiveActorException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ClosedFiscalPeriodException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (
            InsufficientReceiptBalanceException|
            InsufficientOutstandingAmountException|
            InvoiceNotEligibleForPaymentException|
            InvalidReceivableSubjectException|
            InvalidCreditBalanceUsageException|
            PaymentAmountMismatchException|
            InvalidArgumentException $e
        ) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function canView(User $user): bool
    {
        return $this->hasAnyPermission($user, ['receivable.view', 'report.view', 'audit.view', 'journal.view']);
    }

    private function canApplyCredit(User $user): bool
    {
        return $this->hasAnyPermission($user, ['journal.approve', 'journal.post']);
    }

    private function canReverseCredit(User $user): bool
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
                // Continue
            }
        }

        return false;
    }
}
