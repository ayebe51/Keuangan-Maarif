<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\Exceptions\ClosedPeriodPaymentAllocationException;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\PaymentAlreadyAllocatedException;
use App\Domain\Receivable\Exceptions\PaymentAmountMismatchException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Exceptions\PaymentReceiptSelfApprovalException;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PaymentAllocationController extends Controller
{
    public function __construct(
        protected PaymentAllocationEngine $allocationEngine
    ) {}

    /**
     * Lists payment allocations for the active tenant.
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();

        $filters = [
            'organization_id' => $tenantId,
            'receivable_id' => $request->query('receivable_id'),
            'payment_receipt_id' => $request->query('payment_receipt_id'),
            'status' => $request->query('status'),
            'per_page' => $request->query('per_page', 25),
        ];

        $allocations = $this->allocationEngine->listAllocations($filters);

        return response()->json($allocations);
    }

    /**
     * Allocates a payment receipt to an issued invoice.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'payment_receipt_id' => 'required|integer',
            'invoice_id' => 'required|integer',
            'allocation_date' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        try {
            $dto = AllocatePaymentDTO::fromArray($validated);
            $allocation = $this->allocationEngine->allocate($dto, $user);

            return response()->json([
                'message' => 'Alokasi pembayaran berhasil dieksekusi dan jurnal pelunasan telah diposting.',
                'data' => $allocation,
            ], 201);
        } catch (PaymentReceiptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (PaymentReceiptSelfApprovalException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (CrossTenantPaymentAllocationException|CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvoiceNotEligibleForPaymentException|PaymentAlreadyAllocatedException|PaymentAmountMismatchException|ClosedPeriodPaymentAllocationException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Displays a single payment allocation.
     */
    public function show(int $id): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();

        try {
            $allocation = $this->allocationEngine->getAllocation($id, $tenantId);

            return response()->json(['data' => $allocation]);
        } catch (\Exception $e) {
            return response()->json(['message' => "Alokasi pembayaran #{$id} tidak ditemukan."], 404);
        }
    }

    /**
     * Reverses an existing payment allocation.
     */
    public function reverse(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        try {
            $reversed = $this->allocationEngine->reverse($id, $validated['reason'], $user);

            return response()->json([
                'message' => 'Alokasi pembayaran berhasil dibalikkan dan jurnal pembalik telah diposting.',
                'data' => $reversed,
            ]);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
