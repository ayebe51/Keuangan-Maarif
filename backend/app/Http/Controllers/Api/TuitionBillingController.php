<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Models\TuitionBillingBatch;
use App\Domain\Receivable\Services\BrivaExportService;
use App\Domain\Receivable\Services\TuitionBillingBatchService;
use App\Http\Controllers\Api\Concerns\HandlesTuitionExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

class TuitionBillingController extends Controller
{
    use HandlesTuitionExceptions;

    public function __construct(
        protected TuitionBillingBatchService $batchService,
        protected BrivaExportService $brivaExportService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.view', 'tuition.generate_batch', 'tuition.approve'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.view diperlukan untuk melihat daftar batch tagihan.');
        }

        try {
            $query = $this->batchService->list((int) TenantContext::getTenantId(), [
                'academic_year_id' => $request->query('academic_year_id'),
                'billing_period' => $request->query('billing_period'),
                'school_level' => $request->query('school_level'),
                'status' => $request->query('status'),
            ]);

            $perPage = (int) $request->query('per_page', 25);
            if ($perPage > 0 && $request->has('page')) {
                return response()->json($query->paginate(min($perPage, 100)));
            }

            return response()->json(['data' => $query->get()]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.view', 'tuition.generate_batch', 'tuition.approve'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.view diperlukan untuk melihat detail batch tagihan.');
        }

        try {
            $batch = TuitionBillingBatch::withoutGlobalScopes()
                ->where('organization_id', (int) TenantContext::getTenantId())
                ->with([
                    'academicYear',
                    'fiscalPeriod',
                    'creator:id,name,email',
                    'approver:id,name,email',
                    'items.counterparty.schoolProfile',
                    'items.receivable',
                ])
                ->findOrFail($id);

            return response()->json(['data' => $batch]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function preview(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.generate_batch'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.generate_batch diperlukan untuk pratinjau batch tagihan.');
        }

        $validated = $request->validate([
            'academic_year_id' => ['required', 'integer'],
            'semester' => ['required', 'integer', 'in:1,2'],
            'billing_period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'school_level' => ['nullable', 'string', 'max:20'],
            'issue_date' => ['nullable', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'counterparty_ids' => ['nullable', 'array'],
            'counterparty_ids.*' => ['integer'],
        ]);

        try {
            $preview = $this->batchService->preview((int) TenantContext::getTenantId(), $validated);

            return response()->json(['data' => $preview]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.generate_batch'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.generate_batch diperlukan untuk membuat draf batch tagihan.');
        }

        $validated = $request->validate([
            'academic_year_id' => ['required', 'integer'],
            'semester' => ['required', 'integer', 'in:1,2'],
            'billing_period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'school_level' => ['nullable', 'string', 'max:20'],
            'issue_date' => ['nullable', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'bank_account_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
            'counterparty_ids' => ['nullable', 'array'],
            'counterparty_ids.*' => ['integer'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        if ($request->header('Idempotency-Key') && empty($validated['idempotency_key'])) {
            $validated['idempotency_key'] = $request->header('Idempotency-Key');
        }

        try {
            $batch = $this->batchService->createDraft(
                (int) TenantContext::getTenantId(),
                $validated,
                $request->user()
            );

            return response()->json([
                'message' => "Draf batch tagihan {$batch->batch_number} berhasil dibuat.",
                'data' => $batch,
            ], 201);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.generate_batch'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.generate_batch diperlukan untuk mengajukan batch tagihan.');
        }

        try {
            $batch = TuitionBillingBatch::withoutGlobalScopes()
                ->where('organization_id', (int) TenantContext::getTenantId())
                ->findOrFail($id);

            $updated = $this->batchService->submitForApproval($batch, $request->user());

            return response()->json([
                'message' => "Batch tagihan {$updated->batch_number} diajukan untuk persetujuan Checker.",
                'data' => $updated,
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function approveAndIssue(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.approve'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.approve diperlukan untuk menyetujui dan menerbitkan batch tagihan.');
        }

        try {
            $batch = TuitionBillingBatch::withoutGlobalScopes()
                ->where('organization_id', (int) TenantContext::getTenantId())
                ->findOrFail($id);

            $issued = $this->batchService->approveAndIssue($batch, $request->user());

            return response()->json([
                'message' => "Batch tagihan {$issued->batch_number} disetujui & diterbitkan ke Piutang Madrasah (GL 1210 / 4100).",
                'data' => $issued,
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.generate_batch', 'tuition.approve'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.generate_batch atau tuition.approve diperlukan untuk membatalkan batch tagihan.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $batch = TuitionBillingBatch::withoutGlobalScopes()
                ->where('organization_id', (int) TenantContext::getTenantId())
                ->findOrFail($id);

            $cancelled = $this->batchService->cancel($batch, $request->user(), $validated['reason']);

            return response()->json([
                'message' => "Batch tagihan {$cancelled->batch_number} dibatalkan.",
                'data' => $cancelled,
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function exportBriva(Request $request, int $id): Response|JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.generate_batch', 'report.export'])) {
            return $this->denyPermission('Akses ditolak: izin tuition.generate_batch atau report.export diperlukan untuk mengunduh template BRIVA.');
        }

        $validated = $request->validate([
            'type' => ['nullable', 'string', 'in:invoice,customer'],
            'format' => ['nullable', 'string', 'in:xls,xlsx'],
            'billtype_id' => ['nullable', 'string', 'max:30'],
            'billtype_label' => ['nullable', 'string', 'max:60'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $batch = TuitionBillingBatch::withoutGlobalScopes()
                ->where('organization_id', $tenantId)
                ->findOrFail($id);

            $type = strtolower((string) ($validated['type'] ?? 'invoice'));
            $format = strtolower((string) ($validated['format'] ?? ($type === 'customer' ? 'xlsx' : 'xls')));

            $exported = $type === 'customer'
                ? $this->brivaExportService->exportCustomerUpload($tenantId, $request->user(), ['format' => $format])
                : $this->brivaExportService->exportInvoiceUpload($batch, $request->user(), array_filter([
                    'format' => $format,
                    'billtype_id' => $validated['billtype_id'] ?? null,
                    'billtype_label' => $validated['billtype_label'] ?? null,
                ], fn ($v) => $v !== null && $v !== ''));

            return response($exported['content'], 200, [
                'Content-Type' => $exported['mime'],
                'Content-Disposition' => 'attachment; filename="'.$exported['filename'].'"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }

    public function exportBrivaCustomers(Request $request): Response|JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['tuition.generate_batch', 'tuition.manage_master', 'report.export'])) {
            return $this->denyPermission('Akses ditolak: izin ekspor pelanggan BRIVA tidak mencukupi.');
        }

        $validated = $request->validate([
            'format' => ['nullable', 'string', 'in:xls,xlsx'],
        ]);

        try {
            $exported = $this->brivaExportService->exportCustomerUpload(
                (int) TenantContext::getTenantId(),
                $request->user(),
                ['format' => strtolower((string) ($validated['format'] ?? 'xlsx'))]
            );

            return response($exported['content'], 200, [
                'Content-Type' => $exported['mime'],
                'Content-Disposition' => 'attachment; filename="'.$exported['filename'].'"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        } catch (Throwable $e) {
            return $this->renderTuitionException($e);
        }
    }
}
