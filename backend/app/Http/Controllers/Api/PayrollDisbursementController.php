<?php

namespace App\Http\Controllers\Api;

use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Models\PayrollDisbursement;
use App\Domain\Payroll\Services\PayrollDisbursementService;
use App\Domain\Payroll\Services\PayrollGlReconciliationService;
use App\Http\Controllers\Api\Concerns\HandlesPayrollExceptions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PayrollDisbursementController extends Controller
{
    use HandlesPayrollExceptions;

    public function __construct(
        protected PayrollDisbursementService $disbursementService,
        protected PayrollGlReconciliationService $reconciliationService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'payroll.generate_run', 'payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $rows = $this->disbursementService->list($tenantId, [
                'payroll_run_id' => $request->query('payroll_run_id'),
                'status' => $request->query('status'),
            ])->get();

            return response()->json(['data' => $rows]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.generate_run'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.generate_run diperlukan untuk mengajukan pencairan.');
        }

        $validated = $request->validate([
            'payroll_run_id' => ['required', 'integer'],
            'bank_account_id' => ['required', 'integer'],
            'disbursement_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'string', 'in:bank_transfer,cash'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'submit' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'items' => ['nullable', 'array'],
            'items.*.payroll_run_item_id' => ['required_with:items', 'integer'],
            'items.*.amount' => ['required_with:items', 'numeric', 'gt:0'],
        ]);

        try {
            $idemKey = $request->header('Idempotency-Key') ?: ($validated['idempotency_key'] ?? null);
            $disb = $this->disbursementService->createDraft(
                (int) TenantContext::getTenantId(),
                $validated,
                $request->user(),
                $idemKey ? (string) $idemKey : null
            );

            return response()->json(['message' => 'Pengajuan pencairan honor berhasil disimpan.', 'data' => $disb], 201);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function approveAndPost(Request $request, int $disbursementId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.approve'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.approve diperlukan untuk menyetujui pencairan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $disb = PayrollDisbursement::where('organization_id', $tenantId)->findOrFail($disbursementId);
            $posted = $this->disbursementService->approveAndPost($disb, $request->user());

            return response()->json(['message' => 'Pencairan honor disahkan dan diposting ke Buku Besar.', 'data' => $posted]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function linkBankTransaction(Request $request, int $disbursementId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.generate_run', 'reconciliation.execute'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.generate_run atau reconciliation.execute diperlukan.');
        }

        $validated = $request->validate([
            'business_transaction_id' => ['required', 'integer'],
        ]);

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $disb = PayrollDisbursement::where('organization_id', $tenantId)->findOrFail($disbursementId);
            $bt = BusinessTransaction::where('organization_id', $tenantId)->findOrFail((int) $validated['business_transaction_id']);
            $linked = $this->disbursementService->linkBankTransaction($disb, $bt, $request->user());

            return response()->json(['message' => 'Mutasi rekening koran berhasil ditautkan ke pencairan honor.', 'data' => $linked]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function reconciliation(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.view', 'reconciliation.view', 'report.view'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.view diperlukan.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $asOfDate = (string) ($request->query('as_of_date') ?: now()->format('Y-m-d'));
            $report = $this->reconciliationService->reconcile($tenantId, $asOfDate, $request->user());

            return response()->json(['data' => $report]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    public function exportDisbursementXlsx(Request $request, int $disbursementId): StreamedResponse|JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['payroll.export'])) {
            return $this->denyPermission('Akses ditolak: izin payroll.export diperlukan untuk mengekspor daftar transfer honor.');
        }

        try {
            $tenantId = (int) TenantContext::getTenantId();
            $disb = PayrollDisbursement::where('organization_id', $tenantId)
                ->with(['payrollRun', 'bankAccount', 'items.runItem.staffProfile'])
                ->findOrFail($disbursementId);

            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Instruksi Transfer Honor');

            $headers = ['No Slip', 'Kode Staff', 'Nama Staff', 'Bank Tujuan', 'No Rekening', 'Atas Nama', 'Nominal (Rp)'];
            foreach ($headers as $colIdx => $label) {
                $sheet->setCellValueExplicit([$colIdx + 1, 1], $label, DataType::TYPE_STRING);
            }

            $rowNum = 2;
            foreach ($disb->items as $dItem) {
                $staff = $dItem->runItem?->staffProfile;
                $slipNo = $this->sanitizeExcelText((string) ($dItem->runItem?->slip_number ?? ''));
                $empCode = $this->sanitizeExcelText((string) ($staff?->employee_code ?? ''));
                $fullName = $this->sanitizeExcelText((string) ($staff?->full_name ?? ''));
                $bankName = $this->sanitizeExcelText((string) ($staff?->bank_name ?? ''));
                $accNo = $this->sanitizeExcelText((string) ($staff?->bank_account_number ?? ''));
                $accHolder = $this->sanitizeExcelText((string) ($staff?->bank_account_holder ?? ''));

                $sheet->setCellValueExplicit([1, $rowNum], $slipNo, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([2, $rowNum], $empCode, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([3, $rowNum], $fullName, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([4, $rowNum], $bankName, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([5, $rowNum], $accNo, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([6, $rowNum], $accHolder, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([7, $rowNum], (string) $dItem->amount, DataType::TYPE_STRING);
                $rowNum++;
            }

            $filename = "transfer-honor-{$disb->disbursement_number}.xlsx";

            return response()->streamDownload(function () use ($spreadsheet) {
                $writer = new Xlsx($spreadsheet);
                $writer->save('php://output');
                $spreadsheet->disconnectWorksheets();
            }, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
        } catch (Throwable $e) {
            return $this->renderPayrollException($e);
        }
    }

    private function sanitizeExcelText(string $val): string
    {
        if ($val !== '' && preg_match('/^[=+\-@\t\r]/', $val) === 1) {
            return "'".$val;
        }

        return $val;
    }
}
