<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Models\OpeningBalanceSource;
use App\Domain\Accounting\Services\OpeningBalanceService;
use App\Domain\Organization\Services\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OpeningBalanceController extends Controller
{
    public function __construct(
        protected OpeningBalanceService $obService
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['coa.view', 'period.view', 'journal.view'])) {
            return $this->denyPermission('Akses ditolak: Anda tidak memiliki izin melihat daftar saldo awal.');
        }

        $tenantId = TenantContext::getTenantId();
        $sources = OpeningBalanceSource::where('organization_id', $tenantId)
            ->with(['fiscalPeriod', 'journalEntry', 'createdBy'])
            ->orderByDesc('effective_date')
            ->get();

        return response()->json(['data' => $sources]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['coa.manage', 'period.manage', 'journal.create'])) {
            return $this->denyPermission('Akses ditolak: Anda tidak memiliki izin mencatat sumber saldo awal.');
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'effective_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'direction' => ['required', 'string', 'in:debit,credit'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_fixture' => ['nullable', 'boolean'],
            'fixture_note' => ['nullable', 'string', 'max:200'],
        ]);

        $validated['organization_id'] = $tenantId;

        $source = $this->obService->recordSource($validated, $request->user());

        return response()->json([
            'message' => 'Sumber saldo awal neraca berhasil dicatat.',
            'data' => $source,
        ], 201);
    }

    public function process(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.post'])) {
            return $this->denyPermission('Akses ditolak: Anda memerlukan izin journal.post untuk memposting saldo awal ke buku besar.');
        }

        $tenantId = TenantContext::getTenantId();
        $source = OpeningBalanceSource::where('organization_id', $tenantId)->findOrFail($id);

        $validated = $request->validate([
            'account_id' => ['nullable', 'integer', 'exists:accounts,id'],
        ]);

        $checker = $request->user();
        $maker = $source->createdBy;

        if (! $maker) {
            return response()->json([
                'message' => 'Sumber saldo awal tidak memiliki identitas Maker (created_by) yang valid.',
            ], 422);
        }

        if ((int) $maker->id === (int) $checker->id) {
            return response()->json([
                'error' => 'MAKER_CHECKER_VIOLATION',
                'message' => 'Pelanggaran Maker-Checker (DEC-002): Pembuat sumber saldo awal tidak boleh memposting saldo awal yang sama.',
            ], 403);
        }

        $postedJournal = $this->obService->processToJournal(
            source: $source,
            maker: $maker,
            checker: $checker,
            explicitAccountId: $validated['account_id'] ?? null
        );

        return response()->json([
            'message' => 'Saldo awal berhasil diposting ke jurnal dan buku besar.',
            'data' => [
                'source' => $source->fresh(),
                'journal' => $postedJournal,
            ],
        ]);
    }
}
