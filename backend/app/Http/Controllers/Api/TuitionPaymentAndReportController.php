<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Services\TuitionPaymentService;
use App\Domain\Report\Services\TuitionMatrixReportService;
use App\Http\Controllers\Api\Concerns\HandlesTuitionExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

class TuitionPaymentAndReportController extends Controller
{
    use HandlesTuitionExceptions;

    public function __construct(
        protected TuitionPaymentService $paymentService,
        protected TuitionMatrixReportService $matrixReportService
    ) {}

    public function previewAllocation(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.allocate', 'tuition.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.allocate atau tuition.view diperlukan untuk pratinjau alokasi multi-bulan.');
        }

        $validated = $request->validate([
            'payment_receipt_id' => ['required', 'integer'],
            'counterparty_id' => ['nullable', 'integer'],
            'invoice_ids' => ['nullable', 'array'],
            'invoice_ids.*' => ['integer'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'allow_partial' => ['nullable', 'boolean'],
            'allow_overpayment' => ['nullable', 'boolean'],
        ]);

        try {
            $preview = $this->paymentService->previewAllocation(
                (int) TenantContext::getTenantId(),
                (int) $validated['payment_receipt_id'],
                $validated
            );

            return response()->json(['data' => $preview]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function allocateMulti(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.allocate'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.allocate diperlukan untuk mengalokasikan pembayaran multi-bulan.');
        }

        $validated = $request->validate([
            'payment_receipt_id' => ['required', 'integer'],
            'counterparty_id' => ['nullable', 'integer'],
            'invoice_ids' => ['nullable', 'array'],
            'invoice_ids.*' => ['integer'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'allocation_date' => ['nullable', 'date_format:Y-m-d'],
            'allow_partial' => ['nullable', 'boolean'],
            'allow_overpayment' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        if ($request->header('Idempotency-Key') && empty($validated['idempotency_key'])) {
            $validated['idempotency_key'] = $request->header('Idempotency-Key');
        }

        try {
            $result = $this->paymentService->allocateMulti(
                (int) TenantContext::getTenantId(),
                (int) $validated['payment_receipt_id'],
                $validated,
                $request->user()
            );

            return response()->json([
                'message' => 'Pembayaran multi-bulan Iuran Siswa berhasil dialokasikan.',
                'data' => $result,
            ], ($result['replayed'] ?? false) ? 200 : 201);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function matrix(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.view', 'report.view'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.view atau report.view diperlukan untuk melihat matriks Iuran Siswa.');
        }

        $validated = $this->validateMatrixFilters($request);

        try {
            $data = $this->matrixReportService->generate(
                (int) TenantContext::getTenantId(),
                $validated,
                $request->user()
            );

            return response()->json(['data' => $data]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function exportMatrix(Request $request): Response|JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['report.export'])) {
            return $this->denyPermission('Akses ditolak: izin report.export diperlukan untuk mengekspor laporan matriks Iuran Siswa.');
        }

        $validated = $this->validateMatrixFilters($request);
        $format = (string) ($request->query('format', 'xlsx'));

        try {
            $exported = $this->matrixReportService->export(
                (int) TenantContext::getTenantId(),
                $validated,
                $format,
                $request->user()
            );

            return response($exported['content'], 200, [
                'Content-Type' => $exported['mime_type'],
                'Content-Disposition' => 'attachment; filename="'.$exported['filename'].'"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validateMatrixFilters(Request $request): array
    {
        return $request->validate([
            'academic_year_id' => ['nullable', 'integer'],
            'semester' => ['nullable', 'string', 'in:1,2,all'],
            'school_level' => ['nullable', 'string', 'max:20'],
            'affiliation_status' => ['nullable', 'string', 'max:20'],
            'district_name' => ['nullable', 'string', 'max:120'],
            'counterparty_id' => ['nullable', 'integer'],
            'as_of_date' => ['nullable', 'date_format:Y-m-d'],
            'group_by' => ['nullable', 'string', 'in:district,level,none'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
    }
}
