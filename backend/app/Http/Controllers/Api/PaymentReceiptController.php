<?php

namespace App\Http\Controllers\Api;

use App\Domain\Bank\Exceptions\BankTransactionNotFoundException;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Exceptions\DuplicatePaymentSourceException;
use App\Domain\Receivable\Exceptions\InvalidBankTransactionLinkException;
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
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.allocate', 'receivable.create', 'report.view', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat daftar penerimaan pembayaran.');
        }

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
        if (! $this->userHasAnyPermission($request->user(), ['receivable.allocate', 'receivable.create', 'journal.approve'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.allocate atau receivable.create diperlukan untuk mencatat penerimaan pembayaran.');
        }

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
    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.allocate', 'receivable.create', 'report.view', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat detail penerimaan pembayaran.');
        }

        $tenantId = TenantContext::getTenantId();

        try {
            $receipt = $this->receiptService->getReceipt($id, $tenantId);

            return response()->json(['data' => $receipt]);
        } catch (PaymentReceiptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Links an unverified transfer-claim PaymentReceipt to a confirmed Cash-In BankTransaction (DEC-P214-02).
     */
    public function linkBankTransaction(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.allocate', 'receivable.create', 'journal.approve'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.allocate atau receivable.create diperlukan untuk menghubungkan mutasi bank.');
        }

        $validated = $request->validate([
            'bank_transaction_id' => 'required|integer',
        ]);

        try {
            $linked = $this->receiptService->linkBankTransaction(
                receiptId: $id,
                bankTransactionId: (int) $validated['bank_transaction_id'],
                actor: $request->user()
            );

            return response()->json([
                'message' => 'Mutasi bank terverifikasi berhasil dihubungkan ke bukti penerimaan pembayaran.',
                'data' => $linked,
            ], 200);
        } catch (BankTransactionNotFoundException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'BANK_TRANSACTION_NOT_FOUND',
            ], 404);
        } catch (PaymentReceiptNotFoundException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'PAYMENT_RECEIPT_NOT_FOUND',
            ], 404);
        } catch (DuplicatePaymentSourceException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'DUPLICATE_PAYMENT_SOURCE',
            ], 409);
        } catch (CrossTenantViolationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'CROSS_TENANT_VIOLATION',
            ], 403);
        } catch (InvalidBankTransactionLinkException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->errorCode,
            ], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'INVALID_BANK_TRANSACTION_LINK',
            ], 422);
        }
    }

    /**
     * Marks a payment receipt as requiring review.
     */
    public function markReview(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.allocate', 'receivable.create', 'journal.review', 'journal.approve'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.allocate diperlukan untuk menandai review penerimaan.');
        }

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
    public function reviewQueue(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.allocate', 'receivable.create', 'report.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat antrean review penerimaan.');
        }

        $tenantId = TenantContext::getTenantId();
        $queue = $this->receiptService->getReviewQueue($tenantId);

        return response()->json(['data' => $queue]);
    }

    /**
     * Resolves candidate invoices for a payment receipt.
     */
    public function resolveCandidates(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.allocate', 'receivable.create'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk mencari kandidat tagihan.');
        }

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
