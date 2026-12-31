<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Exceptions\EmptyInvoiceItemsException;
use App\Domain\Receivable\Exceptions\ImmutableInvoiceException;
use App\Domain\Receivable\Exceptions\InvalidInvoiceStatusTransitionException;
use App\Domain\Receivable\Exceptions\InvalidTariffAmountException;
use App\Domain\Receivable\Exceptions\InvoiceAlreadyIssuedException;
use App\Domain\Receivable\Exceptions\InvoiceNotApprovedException;
use App\Domain\Receivable\Exceptions\InvoiceSelfApprovalException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\InvoiceItem;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\TariffVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class InvoiceService
{
    public function __construct(
        protected ReceivableSubjectValidator $subjectValidator,
        protected TariffService $tariffService,
        protected InvoiceNumberGenerator $numberGenerator,
        protected FiscalPeriodService $fiscalPeriodService,
        protected JournalPostingService $journalPostingService,
        protected ReceivableSubledgerService $subledgerService
    ) {}

    /**
     * Creates a new draft invoice with item snapshots and deterministic calculations.
     */
    public function createDraft(CreateInvoiceDTO $dto, User $maker): Receivable
    {
        return DB::transaction(function () use ($dto, $maker) {
            $orgId = $dto->organizationId;
            $this->ensureTenantAccess($orgId);

            // 1. Validate Subject (Counterparty::ROLE_SCHOOL)
            $school = $this->subjectValidator->validate($dto->counterpartyId, $orgId);

            // 2. Ensure Fiscal Period is OPEN
            $fiscalPeriod = $this->fiscalPeriodService->ensureDateInOpenPeriod($dto->issueDate, $orgId);

            // 3. Generate safe unique invoice number
            $invoiceNumber = $this->numberGenerator->generate($orgId, $dto->issueDate);

            // 4. Create base Receivable draft
            $receivable = Receivable::create([
                'organization_id' => $orgId,
                'fiscal_period_id' => $fiscalPeriod->id,
                'counterparty_id' => $school->id,
                'bank_account_id' => $dto->bankAccountId,
                'receivable_number' => $invoiceNumber,
                'receivable_type' => $dto->receivableType,
                'billing_period' => $dto->billingPeriod,
                'issue_date' => $dto->issueDate,
                'due_date' => $dto->dueDate,
                'subtotal_amount' => '0.00',
                'discount_amount' => $dto->discountAmount,
                'original_amount' => '0.00',
                'paid_amount' => '0.00',
                'outstanding_amount' => '0.00',
                'status' => InvoiceStatus::DRAFT->value,
                'description' => $dto->description,
                'created_by' => $maker->id,
            ]);

            // 5. Process items and tariff snapshots
            $subtotal = '0.00';
            $schoolLevel = $this->resolveSchoolLevel($school);

            foreach ($dto->items as $itemDto) {
                $billingType = BillingType::withoutGlobalScopes()
                    ->where('id', $itemDto->billingTypeId)
                    ->where('organization_id', $orgId)
                    ->firstOrFail();

                $tariffVersionId = $itemDto->tariffVersionId;
                $unitPrice = $itemDto->unitPrice;

                // Resolve tariff if not explicitly provided
                if ($tariffVersionId === null) {
                    $applicableTariff = $this->tariffService->resolveApplicableTariff(
                        $orgId,
                        $billingType->id,
                        $schoolLevel,
                        $dto->issueDate
                    );

                    if ($applicableTariff) {
                        $tariffVersionId = $applicableTariff->id;
                        if (bccomp($unitPrice, '0.00', 2) === 0) {
                            $unitPrice = (string) $applicableTariff->amount;
                        }
                    }
                } else {
                    // Verify supplied tariff version
                    $suppliedTariff = TariffVersion::withoutGlobalScopes()
                        ->where('id', $tariffVersionId)
                        ->where('organization_id', $orgId)
                        ->firstOrFail();

                    if (! $suppliedTariff->isActive()) {
                        throw new InvalidArgumentException("Tarif versi #{$tariffVersionId} tidak berstatus ACTIVE.");
                    }
                }

                $itemAmount = bcmul((string) $itemDto->quantity, $unitPrice, 2);
                $subtotal = bcadd($subtotal, $itemAmount, 2);

                InvoiceItem::create([
                    'organization_id' => $orgId,
                    'receivable_id' => $receivable->id,
                    'billing_type_id' => $billingType->id,
                    'tariff_version_id' => $tariffVersionId,
                    'item_name' => $itemDto->itemName,
                    'quantity' => $itemDto->quantity,
                    'unit_price' => $unitPrice,
                    'amount' => $itemAmount,
                    'notes' => $itemDto->notes,
                ]);
            }

            // 6. Recalculate totals
            $discount = $dto->discountAmount;
            $original = bcsub($subtotal, $discount, 2);
            if (bccomp($original, '0.00', 2) < 0) {
                $original = '0.00';
            }

            $receivable->subtotal_amount = $subtotal;
            $receivable->discount_amount = $discount;
            $receivable->original_amount = $original;
            $receivable->outstanding_amount = $original;
            $receivable->save();

            AuditService::log(
                action: 'INVOICE_DRAFT_CREATED',
                modelType: Receivable::class,
                modelId: $receivable->id,
                newValues: $receivable->toArray(),
                notes: "Draf invoice {$invoiceNumber} berhasil dibuat untuk {$school->name} senilai Rp {$original}",
                userId: $maker->id,
                organizationId: $orgId
            );

            return $receivable->fresh(['items.billingType', 'items.tariffVersion', 'counterparty', 'creator', 'fiscalPeriod']);
        });
    }

    /**
     * Updates an existing draft invoice.
     */
    public function updateDraft(Receivable $invoice, array $data, User $maker): Receivable
    {
        return DB::transaction(function () use ($invoice, $data, $maker) {
            $this->ensureTenantAccess($invoice->organization_id);

            if ($invoice->status !== InvoiceStatus::DRAFT) {
                throw new ImmutableInvoiceException(
                    "Hanya invoice berstatus DRAFT yang dapat diperbarui. Status saat ini: {$invoice->status->value}"
                );
            }

            $oldValues = $invoice->toArray();

            if (isset($data['due_date'])) {
                $invoice->due_date = $data['due_date'];
            }

            if (isset($data['description'])) {
                $invoice->description = $data['description'];
            }

            if (isset($data['billing_period'])) {
                $invoice->billing_period = $data['billing_period'];
            }

            if (isset($data['discount_amount'])) {
                $invoice->discount_amount = number_format((float) $data['discount_amount'], 2, '.', '');
            }

            // Replace items if passed
            if (isset($data['items']) && is_array($data['items'])) {
                $invoice->items()->delete();
                $subtotal = '0.00';
                $schoolLevel = $this->resolveSchoolLevel($invoice->counterparty);

                foreach ($data['items'] as $itemData) {
                    $itemDto = $itemData instanceof InvoiceItemDTO ? $itemData : InvoiceItemDTO::fromArray($itemData);

                    $tariffVersionId = $itemDto->tariffVersionId;
                    $unitPrice = $itemDto->unitPrice;

                    if ($tariffVersionId === null) {
                        $applicableTariff = $this->tariffService->resolveApplicableTariff(
                            $invoice->organization_id,
                            $itemDto->billingTypeId,
                            $schoolLevel,
                            $invoice->issue_date->format('Y-m-d')
                        );

                        if ($applicableTariff) {
                            $tariffVersionId = $applicableTariff->id;
                            if (bccomp($unitPrice, '0.00', 2) === 0) {
                                $unitPrice = (string) $applicableTariff->amount;
                            }
                        }
                    }

                    $itemAmount = bcmul((string) $itemDto->quantity, $unitPrice, 2);
                    $subtotal = bcadd($subtotal, $itemAmount, 2);

                    InvoiceItem::create([
                        'organization_id' => $invoice->organization_id,
                        'receivable_id' => $invoice->id,
                        'billing_type_id' => $itemDto->billingTypeId,
                        'tariff_version_id' => $tariffVersionId,
                        'item_name' => $itemDto->itemName,
                        'quantity' => $itemDto->quantity,
                        'unit_price' => $unitPrice,
                        'amount' => $itemAmount,
                        'notes' => $itemDto->notes,
                    ]);
                }

                $invoice->subtotal_amount = $subtotal;
            }

            $discount = (string) $invoice->discount_amount;
            $original = bcsub((string) $invoice->subtotal_amount, $discount, 2);
            if (bccomp($original, '0.00', 2) < 0) {
                $original = '0.00';
            }

            $invoice->original_amount = $original;
            $invoice->outstanding_amount = $original;
            $invoice->save();

            AuditService::log(
                action: 'INVOICE_DRAFT_UPDATED',
                modelType: Receivable::class,
                modelId: $invoice->id,
                oldValues: $oldValues,
                newValues: $invoice->fresh()->toArray(),
                notes: "Draf invoice {$invoice->receivable_number} diperbarui oleh User #{$maker->id}",
                userId: $maker->id,
                organizationId: $invoice->organization_id
            );

            return $invoice->fresh(['items.billingType', 'items.tariffVersion', 'counterparty', 'creator', 'fiscalPeriod']);
        });
    }

    /**
     * Submits a draft invoice for approval (DRAFT -> PENDING_APPROVAL).
     */
    public function submitForApproval(Receivable $invoice, User $maker): Receivable
    {
        return DB::transaction(function () use ($invoice, $maker) {
            $this->ensureTenantAccess($invoice->organization_id);

            if ($invoice->status !== InvoiceStatus::DRAFT) {
                throw new InvalidInvoiceStatusTransitionException(
                    "Hanya invoice berstatus DRAFT yang dapat diajukan untuk persetujuan. Status saat ini: {$invoice->status->value}"
                );
            }

            if ($invoice->items()->count() === 0) {
                throw new EmptyInvoiceItemsException(
                    "Invoice {$invoice->receivable_number} wajib memiliki minimal 1 baris item sebelum diajukan."
                );
            }

            $oldValues = $invoice->toArray();
            $invoice->status = InvoiceStatus::PENDING_APPROVAL;
            $invoice->save();

            AuditService::log(
                action: 'INVOICE_SUBMITTED_FOR_APPROVAL',
                modelType: Receivable::class,
                modelId: $invoice->id,
                oldValues: $oldValues,
                newValues: $invoice->fresh()->toArray(),
                notes: "Invoice {$invoice->receivable_number} diajukan untuk persetujuan oleh User #{$maker->id}",
                userId: $maker->id,
                organizationId: $invoice->organization_id
            );

            return $invoice->fresh(['items', 'counterparty', 'creator']);
        });
    }

    /**
     * Approves an invoice (PENDING_APPROVAL / DRAFT -> APPROVED).
     * Enforces Maker-Checker: $invoice->created_by !== $checker->id.
     */
    public function approve(Receivable $invoice, User $checker): Receivable
    {
        return DB::transaction(function () use ($invoice, $checker) {
            $this->ensureTenantAccess($invoice->organization_id);

            if (! in_array($invoice->status, [InvoiceStatus::DRAFT, InvoiceStatus::PENDING_APPROVAL], true)) {
                throw new InvalidInvoiceStatusTransitionException(
                    "Invoice {$invoice->receivable_number} tidak dapat disetujui karena statusnya {$invoice->status->value}."
                );
            }

            // Maker-Checker invariant (BD-01)
            if ($invoice->created_by !== null && (int) $invoice->created_by === (int) $checker->id) {
                throw new InvoiceSelfApprovalException(
                    "Prinsip Maker-Checker: Pembuat invoice (User #{$invoice->created_by}) tidak boleh menyetujui invoice miliknya sendiri."
                );
            }

