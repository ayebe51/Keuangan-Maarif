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
}
