<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Exceptions\DuplicatePaymentSourceException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PaymentReceiptController extends Controller
{
    public function __construct(
        protected PaymentReceiptService $receiptService,
        protected PaymentAllocationEngine $allocationEngine
    ) {}

    /**
     * Lists payment receipts for the active tenant.
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();

        $filters = [
            'organization_id' => $tenantId,
            'status' => $request->query('status'),
            'counterparty_id' => $request->query('counterparty_id'),
            'bank_account_id' => $request->query('bank_account_id'),
            'start_date' => $request->query('start_date'),
            'end_date' => $request->query('end_date'),
            'per_page' => $request->query('per_page', 25),
        ];

        $receipts = $this->receiptService->list($filters);

        return response()->json($receipts);
    }

    /**
     * Registers a new payment receipt (from bank transaction or manual).
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = TenantContext::getTenantId();

        try {
            if ($request->has('bank_transaction_id') && ! empty($request->input('bank_transaction_id'))) {
                $validated = $request->validate([
                    'bank_transaction_id' => 'required|integer',
                    'counterparty_id' => 'nullable|integer',
                    'payer_name' => 'nullable|string|max:150',
                    'description' => 'nullable|string',
                ]);

                $receipt = $this->receiptService->registerFromBankTransaction(
                    (int) $validated['bank_transaction_id'],
                    $user,
                    $validated
                );
            } else {
                $validated = $request->validate([
                    'bank_account_id' => 'required|integer',
                    'receipt_date' => 'required|date',
                    'amount' => 'required|numeric|min:0.01',
                    'counterparty_id' => 'nullable|integer',
                    'payment_method' => 'nullable|string|in:bank_transfer,cash,other',
                    'reference_number' => 'nullable|string|max:100',
                    'payer_name' => 'nullable|string|max:150',
                    'payer_account' => 'nullable|string|max:50',
                    'description' => 'nullable|string',
                ]);

                $validated['organization_id'] = $tenantId;
                $dto = RegisterPaymentReceiptDTO::fromArray($validated);
                $receipt = $this->receiptService->registerManual($dto, $user);
            }

            return response()->json([
                'message' => 'Bukti penerimaan pembayaran berhasil dicatat.',
                'data' => $receipt,
            ], 201);
        } catch (DuplicatePaymentSourceException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Displays a single payment receipt.
     */
    public function show(int $id): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();

        try {
            $receipt = $this->receiptService->getReceipt($id, $tenantId);

            return response()->json(['data' => $receipt]);
        } catch (PaymentReceiptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Marks a payment receipt as requiring review.
     */
    public function markReview(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'reason' => 'required|string|max:100',
        ]);

        try {
            $receipt = $this->receiptService->getReceipt($id, $tenantId);
            $updated = $this->receiptService->markRequiresReview($receipt, $validated['reason'], $user);

            return response()->json([
                'message' => 'Status bukti pembayaran berhasil diubah ke REQUIRES_REVIEW.',
                'data' => $updated,
            ]);
        } catch (PaymentReceiptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Retrieves the Payment Receipt Review Queue.
     */
    public function reviewQueue(): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();
        $queue = $this->receiptService->getReviewQueue($tenantId);

        return response()->json(['data' => $queue]);
    }

    /**
     * Resolves candidate invoices for a payment receipt.
     */
    public function resolveCandidates(int $id): JsonResponse
    {
        $tenantId = TenantContext::getTenantId();

        try {
            $receipt = $this->receiptService->getReceipt($id, $tenantId);
            $result = $this->allocationEngine->resolveCandidates($receipt);

            return response()->json($result);
        } catch (PaymentReceiptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }
}
