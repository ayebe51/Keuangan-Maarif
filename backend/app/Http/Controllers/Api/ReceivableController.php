<?php

namespace App\Http\Controllers\Api;

use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Exceptions\ClosedPeriodInvoiceException;
use App\Domain\Receivable\Exceptions\EmptyInvoiceItemsException;
use App\Domain\Receivable\Exceptions\ImmutableInvoiceException;
use App\Domain\Receivable\Exceptions\InactiveReceivableSubjectException;
use App\Domain\Receivable\Exceptions\InvalidInvoiceItemQuantityException;
use App\Domain\Receivable\Exceptions\InvalidInvoiceStatusTransitionException;
use App\Domain\Receivable\Exceptions\InvalidReceivableSubjectException;
use App\Domain\Receivable\Exceptions\InvalidTariffAmountException;
use App\Domain\Receivable\Exceptions\InvoiceAlreadyIssuedException;
use App\Domain\Receivable\Exceptions\InvoiceNotApprovedException;
use App\Domain\Receivable\Exceptions\InvoiceSelfApprovalException;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\ReceivableSubledgerService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ReceivableController extends Controller
{
    public function __construct(
        protected InvoiceService $invoiceService,
        protected ReceivableSubledgerService $subledgerService
    ) {}

    /**
     * Lists invoices for tenant with filtering.
     */
    public function index(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.create', 'receivable.allocate', 'report.view', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat daftar tagihan.');
        }

        $tenantId = TenantContext::getTenantId();

        $query = $this->invoiceService->list($tenantId, [
            'counterparty_id' => $request->query('counterparty_id'),
            'status' => $request->query('status'),
            'statuses' => $request->query('statuses'),
            'open_only' => $request->boolean('open_only'),
            'billing_period' => $request->query('billing_period'),
            'receivable_type' => $request->query('receivable_type'),
            'search' => $request->query('search'),
        ]);

        $perPage = (int) $request->query('per_page', 25);
        if ($perPage > 0 && $request->has('page')) {
            $invoices = $query->paginate($perPage);
        } else {
            $invoices = $query->get();
        }

        return response()->json(['data' => $invoices]);
    }

    /**
     * Shows a specific invoice with items and relations.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.create', 'receivable.allocate', 'report.view', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat detail tagihan.');
        }

        $tenantId = TenantContext::getTenantId();

        $invoice = Receivable::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->with(['items.billingType', 'items.tariffVersion', 'items.catalogProduct', 'items.program', 'program', 'counterparty', 'creator', 'approver', 'postedJournalEntry', 'ledgerEntries'])
            ->findOrFail($id);

        return response()->json(['data' => $invoice]);
    }

    /**
     * Creates a new draft invoice.
     */
    public function store(Request $request): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.create'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.create diperlukan untuk membuat draf tagihan.');
        }

        $tenantId = TenantContext::getTenantId();

        $validated = $request->validate([
            'counterparty_id' => ['required', 'integer', 'exists:counterparties,id'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'program_id' => ['nullable', 'integer'],
            'receivable_type' => ['nullable', 'string', 'in:'.implode(',', ReceivableType::values())],
            'billing_period' => ['nullable', 'string', 'max:20'],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'description' => ['nullable', 'string'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.billing_type_id' => ['required', 'integer', 'exists:billing_types,id'],
            'items.*.tariff_version_id' => ['nullable', 'integer', 'exists:tariff_versions,id'],
            'items.*.catalog_product_id' => ['nullable', 'integer'],
            'items.*.program_id' => ['nullable', 'integer'],
            'items.*.item_name' => ['required', 'string', 'max:150'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        try {
            $dto = CreateInvoiceDTO::fromArray($validated, $tenantId);
            $invoice = $this->invoiceService->createDraft($dto, $request->user());

            return response()->json([
                'message' => 'Draf invoice berhasil dibuat.',
                'data' => $invoice,
            ], 201);
        } catch (InvalidReceivableSubjectException|InactiveReceivableSubjectException|InvalidInvoiceItemQuantityException|InvalidTariffAmountException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Updates an existing draft invoice.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.create'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.create diperlukan untuk mengubah draf tagihan.');
        }

        $tenantId = TenantContext::getTenantId();

        $invoice = Receivable::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        $validated = $request->validate([
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string'],
            'billing_period' => ['nullable', 'string', 'max:20'],
            'program_id' => ['nullable', 'integer'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.billing_type_id' => ['required', 'integer', 'exists:billing_types,id'],
            'items.*.tariff_version_id' => ['nullable', 'integer', 'exists:tariff_versions,id'],
            'items.*.catalog_product_id' => ['nullable', 'integer'],
            'items.*.program_id' => ['nullable', 'integer'],
            'items.*.item_name' => ['required', 'string', 'max:150'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        try {
            $updated = $this->invoiceService->updateDraft($invoice, $validated, $request->user());

            return response()->json([
                'message' => 'Draf invoice berhasil diperbarui.',
                'data' => $updated,
            ]);
        } catch (ImmutableInvoiceException|InvalidInvoiceStatusTransitionException|InvalidInvoiceItemQuantityException|InvalidTariffAmountException|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Submits a draft invoice for approval.
     */
    public function submit(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.create'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.create diperlukan untuk mengajukan tagihan.');
        }

        $tenantId = TenantContext::getTenantId();

        $invoice = Receivable::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        try {
            $submitted = $this->invoiceService->submitForApproval($invoice, $request->user());

            return response()->json([
                'message' => 'Invoice berhasil diajukan untuk persetujuan.',
                'data' => $submitted,
            ]);
        } catch (EmptyInvoiceItemsException|InvalidInvoiceStatusTransitionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Approves an invoice (Maker-Checker enforced).
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.approve', 'journal.post', 'receivable.approve'])) {
            return $this->denyPermission('Akses ditolak: izin persetujuan diperlukan untuk menyetujui tagihan.');
        }

        $tenantId = TenantContext::getTenantId();

        $invoice = Receivable::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        try {
            $approved = $this->invoiceService->approve($invoice, $request->user());

            return response()->json([
                'message' => 'Invoice berhasil disetujui.',
                'data' => $approved,
            ]);
        } catch (InvoiceSelfApprovalException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (EmptyInvoiceItemsException|InvalidInvoiceStatusTransitionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Issues an approved invoice officially, posting GL journal and recording subledger entry.
     */
    public function issue(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['journal.approve', 'journal.post', 'receivable.approve', 'receivable.create'])) {
            return $this->denyPermission('Akses ditolak: izin penerbitan diperlukan untuk menerbitkan tagihan.');
        }

        $tenantId = TenantContext::getTenantId();

        $invoice = Receivable::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        try {
            $issued = $this->invoiceService->issue($invoice, $request->user());

            return response()->json([
                'message' => 'Invoice berhasil diterbitkan resmi dan jurnal GL telah dicatat.',
                'data' => $issued,
            ]);
        } catch (InvoiceSelfApprovalException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvoiceNotApprovedException|InvoiceAlreadyIssuedException|EmptyInvoiceItemsException|InvalidTariffAmountException|ClosedPeriodInvoiceException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Cancels an invoice.
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.create', 'journal.approve'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.create diperlukan untuk membatalkan tagihan.');
        }

        $tenantId = TenantContext::getTenantId();

        $invoice = Receivable::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        try {
            $cancelled = $this->invoiceService->cancel($invoice, $validated['reason'], $request->user());

            return response()->json([
                'message' => 'Invoice berhasil dibatalkan.',
                'data' => $cancelled,
            ]);
        } catch (InvalidInvoiceStatusTransitionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CrossTenantViolationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Prevents physical hard delete of receivables.
     */
    public function destroy(int $id): JsonResponse
    {
        return response()->json([
            'message' => 'Penghapusan fisik (hard delete) tagihan dilarang untuk menjaga integritas jejak audit keuangan. Gunakan pembatalan (POST /receivables/{id}/cancel).',
        ], 405);
    }

    /**
     * Retrieves subledger ledger entries for an invoice.
     */
    public function ledger(Request $request, int $id): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.create', 'receivable.allocate', 'report.view', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat buku besar piutang.');
        }

        $tenantId = TenantContext::getTenantId();

        $invoice = Receivable::withoutGlobalScopes()
            ->where('organization_id', $tenantId)
            ->findOrFail($id);

        $entries = $invoice->ledgerEntries()->with(['journalEntry', 'creator'])->orderBy('id')->get();
        $outstanding = $this->subledgerService->reconstructOutstandingBalance($invoice);

        return response()->json([
            'data' => [
                'receivable_number' => $invoice->receivable_number,
                'original_amount' => $invoice->original_amount,
                'outstanding_amount' => $invoice->outstanding_amount,
                'reconstructed_outstanding' => $outstanding,
                'entries' => $entries,
            ],
        ]);
    }

    /**
     * Retrieves subledger history and running balance for a counterparty (school).
     */
    public function counterpartyLedger(Request $request, int $counterpartyId): JsonResponse
    {
        if (! $this->userHasAnyPermission($request->user(), ['receivable.view', 'receivable.create', 'receivable.allocate', 'report.view', 'audit.view'])) {
            return $this->denyPermission('Akses ditolak: izin receivable.view diperlukan untuk melihat saldo piutang lembaga.');
        }

        $tenantId = TenantContext::getTenantId();

        $history = $this->subledgerService->getHistory(
            $tenantId,
            $counterpartyId,
            $request->query('start_date'),
            $request->query('end_date')
        );

        $runningBalance = $this->subledgerService->getRunningBalance(
            $tenantId,
            $counterpartyId,
            $request->query('as_of_date')
        );

        return response()->json([
            'data' => [
                'counterparty_id' => $counterpartyId,
                'current_running_balance' => $runningBalance,
                'entries' => $history,
            ],
        ]);
    }
}
