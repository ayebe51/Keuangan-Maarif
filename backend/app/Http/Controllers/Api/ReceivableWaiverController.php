<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\InsufficientOutstandingAmountException;
use App\Domain\Receivable\Exceptions\InvalidWaiverStateException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\WaiverNotFoundException;
use App\Domain\Receivable\Exceptions\WaiverSelfApprovalException;
use App\Domain\Receivable\Services\ReceivableWaiverService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ReceivableWaiverController extends Controller
{
    public function __construct(
        protected ReceivableWaiverService $waiverService
    ) {}

    /**
     * GET /api/v1/receivables/{id}/waivers
     */
    public function index(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin melihat daftar pembebasan piutang.'], 403);
        }

        $tenantId = TenantContext::getTenantId();

        try {
            $waivers = $this->waiverService->listForReceivable($tenantId, $id);

            return response()->json(['data' => $waivers]);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * POST /api/v1/receivables/{id}/waivers
     * Maker proposes an authorized debt waiver (status = pending).
     */
    public function store(Request $request, int $id): JsonResponse
    {
        if (! $this->canPropose($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin mengajukan pembebasan piutang.'], 403);
        }

        $validated = $request->validate([
            'waiver_amount' => ['required', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'waiver_reason' => ['required', 'string', 'min:5', 'max:2000'],
            'legal_basis_document' => ['required', 'string', 'min:3', 'max:150'],
            'waiver_date' => ['nullable', 'date_format:Y-m-d'],
            'expense_account_id' => ['nullable', 'integer'],
        ]);

        try {
            $waiver = $this->waiverService->propose(
                receivableId: $id,
                waiverAmount: $validated['waiver_amount'],
                waiverReason: $validated['waiver_reason'],
                legalBasisDocument: $validated['legal_basis_document'],
                proposer: $request->user(),
                waiverDate: $validated['waiver_date'] ?? null,
                expenseAccountId: isset($validated['expense_account_id']) ? (int) $validated['expense_account_id'] : null
            );

            return response()->json([
                'message' => 'Usulan pembebasan piutang berhasil diajukan dan menunggu persetujuan.',
                'data' => $waiver,
            ], 201);
        } catch (CrossTenantViolationException|InactiveActorException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InsufficientOutstandingAmountException|InvoiceNotEligibleForPaymentException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * POST /api/v1/receivable-waivers/{id}/approve
     * Checker approves waiver (DEC-002 enforced), posts GL journal Dr 5100 / Cr 1210, updates subledger.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menyetujui pembebasan piutang.'], 403);
        }

        $validated = $request->validate([
            'posting_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        try {
            $waiver = $this->waiverService->approve(
                waiverId: $id,
                approver: $request->user(),
                postingDate: $validated['posting_date'] ?? null
            );

            return response()->json([
                'message' => 'Pembebasan piutang berhasil disetujui dan diposting ke General Ledger.',
                'data' => $waiver,
            ]);
        } catch (WaiverNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (CrossTenantViolationException|InactiveActorException|WaiverSelfApprovalException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ClosedFiscalPeriodException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => 'CLOSED_FISCAL_PERIOD'], 409);
        } catch (InvalidWaiverStateException|InsufficientOutstandingAmountException|InvoiceNotEligibleForPaymentException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * POST /api/v1/receivable-waivers/{id}/reject
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        if (! $this->canApprove($request->user())) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki izin menolak pembebasan piutang.'], 403);
        }

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        try {
            $waiver = $this->waiverService->reject(
                waiverId: $id,
                reason: $validated['rejection_reason'],
                rejector: $request->user()
            );

            return response()->json([
                'message' => 'Usulan pembebasan piutang berhasil ditolak.',
                'data' => $waiver,
            ]);
        } catch (WaiverNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (CrossTenantViolationException|InactiveActorException|WaiverSelfApprovalException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidWaiverStateException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function canView(User $user): bool
    {
        return $this->hasAnyPermission($user, ['receivable.view', 'report.view', 'audit.view']);
    }

    private function canPropose(User $user): bool
    {
        return $this->hasAnyPermission($user, ['receivable.adjust', 'receivable.create', 'journal.create']);
    }

    private function canApprove(User $user): bool
    {
        return $this->hasAnyPermission($user, ['receivable.approve_waiver', 'journal.approve', 'reconciliation.approve_exception']);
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
