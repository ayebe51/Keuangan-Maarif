<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Exceptions\OpeningBalanceConfigurationException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountMapping;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableType;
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
            $affiliationStatus = $this->resolveAffiliationStatus($school);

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
                        $dto->issueDate,
                        $affiliationStatus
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
                $invoice->discount_amount = Money::of($data['discount_amount'])->getAmount();
            }

            // Replace items if passed
            if (isset($data['items']) && is_array($data['items'])) {
                $invoice->items()->delete();
                $subtotal = '0.00';
                $schoolLevel = $this->resolveSchoolLevel($invoice->counterparty);
                $affiliationStatus = $this->resolveAffiliationStatus($invoice->counterparty);

                foreach ($data['items'] as $itemData) {
                    $itemDto = $itemData instanceof InvoiceItemDTO ? $itemData : InvoiceItemDTO::fromArray($itemData);

                    $tariffVersionId = $itemDto->tariffVersionId;
                    $unitPrice = $itemDto->unitPrice;

                    if ($tariffVersionId === null) {
                        $applicableTariff = $this->tariffService->resolveApplicableTariff(
                            $invoice->organization_id,
                            $itemDto->billingTypeId,
                            $schoolLevel,
                            $invoice->issue_date->format('Y-m-d'),
                            $affiliationStatus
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

            if ($invoice->items()->count() === 0) {
                throw new EmptyInvoiceItemsException(
                    "Invoice {$invoice->receivable_number} tidak memiliki item tagihan."
                );
            }

            $oldValues = $invoice->toArray();
            $invoice->status = InvoiceStatus::APPROVED;
            $invoice->approved_by = $checker->id;
            $invoice->approved_at = now();
            $invoice->save();

            AuditService::log(
                action: 'INVOICE_APPROVED',
                modelType: Receivable::class,
                modelId: $invoice->id,
                oldValues: $oldValues,
                newValues: $invoice->fresh()->toArray(),
                notes: "Invoice {$invoice->receivable_number} disetujui oleh Checker User #{$checker->id}",
                userId: $checker->id,
                organizationId: $invoice->organization_id
            );

            return $invoice->fresh(['items', 'counterparty', 'creator', 'approver']);
        });
    }

    /**
     * Issues an approved invoice officially (APPROVED -> ISSUED).
     * Enforces:
     * 1. Status must be APPROVED.
     * 2. Fiscal period must be OPEN (locked against TOCTOU).
     * 3. Maker-Checker: Creator cannot issue their own invoice.
     * 4. Double-entry GL journal posted via Single Accounting Core (JournalPostingService).
     * 5. Canonical linkage in journal_entry_sources.
     * 6. Append-only subledger entry in receivable_ledger_entries.
     */
    public function issue(Receivable $invoice, User $issuer): Receivable
    {
        return DB::transaction(function () use ($invoice, $issuer) {
            $orgId = $invoice->organization_id;
            $this->ensureTenantAccess($orgId);

            // Lock receivable row to prevent concurrent issuance
            $lockedInvoice = Receivable::withoutGlobalScopes()
                ->where('id', $invoice->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedInvoice->status === InvoiceStatus::ISSUED) {
                throw new InvoiceAlreadyIssuedException("Invoice {$lockedInvoice->receivable_number} sudah diterbitkan sebelumnya.");
            }

            if ($lockedInvoice->status !== InvoiceStatus::APPROVED) {
                throw new InvoiceNotApprovedException(
                    "Invoice {$lockedInvoice->receivable_number} tidak dapat diterbitkan karena belum berstatus APPROVED (Status: {$lockedInvoice->status->value})."
                );
            }

            // Maker-Checker invariant
            if ($lockedInvoice->created_by !== null && (int) $lockedInvoice->created_by === (int) $issuer->id) {
                throw new InvoiceSelfApprovalException(
                    'Prinsip Maker-Checker: Pembuat invoice tidak boleh menerbitkan invoice miliknya sendiri.'
                );
            }

            if (bccomp((string) $lockedInvoice->original_amount, '0.00', 2) <= 0) {
                throw new InvalidTariffAmountException(
                    "Invoice {$lockedInvoice->receivable_number} tidak dapat diterbitkan dengan nominal total Rp 0.00."
                );
            }

            // Ensure fiscal period is OPEN with row-level lock against TOCTOU
            $this->fiscalPeriodService->ensureDateInOpenPeriod(
                $lockedInvoice->issue_date->format('Y-m-d'),
                $orgId,
                lockForUpdate: true
            );

            // 1. Build Journal Lines (Double-Entry: Dr Receivable, Cr Revenue/Target Accounts)
            $items = $lockedInvoice->items()->with('billingType')->get();
            if ($items->isEmpty()) {
                throw new EmptyInvoiceItemsException("Invoice {$lockedInvoice->receivable_number} tidak memiliki item.");
            }

            $primaryBillingType = $items->first()->billingType;
            $receivableAccountId = $primaryBillingType->receivable_account_id;
            $isOpeningBalance = $lockedInvoice->receivable_type === ReceivableType::OPENING_BALANCE->value;

            $lines = [];
            $lines[] = [
                'account_id' => $receivableAccountId,
                'debit' => (string) $lockedInvoice->original_amount,
                'credit' => '0.00',
                'description' => "Piutang {$lockedInvoice->receivable_number} — {$lockedInvoice->counterparty->name}",
                'receivable_id' => $lockedInvoice->id,
            ];

            if ($isOpeningBalance) {
                $equityCounterpart = $this->resolveOpeningBalanceEquityAccount($orgId);
                $lines[] = [
                    'account_id' => $equityCounterpart->id,
                    'debit' => '0.00',
                    'credit' => (string) $lockedInvoice->original_amount,
                    'description' => "Saldo Awal Piutang {$lockedInvoice->receivable_number} (Ekuitas Awal 3100)",
                ];
            } else {
                // Group credit lines by target_account_id
                $creditGroups = [];
                foreach ($items as $item) {
                    $targetAccId = $item->billingType->target_account_id;
                    if (! isset($creditGroups[$targetAccId])) {
                        $creditGroups[$targetAccId] = [
                            'account_id' => $targetAccId,
                            'amount' => '0.00',
                            'name' => $item->billingType->name,
                        ];
                    }
                    $creditGroups[$targetAccId]['amount'] = bcadd($creditGroups[$targetAccId]['amount'], (string) $item->amount, 2);
                }

                // Adjust discount proportionally or apply to primary credit group
                $totalCredit = '0.00';
                foreach ($creditGroups as $group) {
                    $totalCredit = bcadd($totalCredit, $group['amount'], 2);
                }

                $discount = (string) $lockedInvoice->discount_amount;
                foreach ($creditGroups as $group) {
                    $creditAmount = $group['amount'];
                    if (bccomp($discount, '0.00', 2) > 0 && bccomp($totalCredit, '0.00', 2) > 0) {
                        // deduct discount
                        $creditAmount = bcsub($creditAmount, $discount, 2);
                        $discount = '0.00'; // applied
                    }

                    $lines[] = [
                        'account_id' => $group['account_id'],
                        'debit' => '0.00',
                        'credit' => $creditAmount,
                        'description' => "Pendapatan/Tagihan {$lockedInvoice->receivable_number} — {$group['name']}",
                    ];
                }
            }

            // 2. Create Draft Journal Entry using invoice creator as maker
            $journalMaker = $lockedInvoice->creator ?? User::find($lockedInvoice->created_by);
            if (! $journalMaker) {
                $journalMaker = $issuer; // Fallback if creator was deleted
            }

            $journalDraft = $this->journalPostingService->createDraft([
                'organization_id' => $orgId,
                'entry_date' => $lockedInvoice->issue_date->format('Y-m-d'),
                'entry_type' => $isOpeningBalance ? JournalEntry::TYPE_OPENING_BALANCE : 'receivable',
                'reference' => $lockedInvoice->receivable_number,
                'description' => $isOpeningBalance
                    ? "Saldo Awal Piutang {$lockedInvoice->receivable_number} — {$lockedInvoice->counterparty->name}"
                    : "Penerbitan Tagihan {$lockedInvoice->receivable_number} — {$lockedInvoice->counterparty->name}",
                'lines' => $lines,
            ], $journalMaker);

            // 3. Post Journal via Single Accounting Core
            $postedJournal = $this->journalPostingService->post($journalDraft, $issuer);

            // 4. Update Invoice state
            $oldValues = $lockedInvoice->toArray();
            $lockedInvoice->status = InvoiceStatus::ISSUED;
            $lockedInvoice->posted_journal_entry_id = $postedJournal->id;
            $lockedInvoice->save();

            // 5. Canonical linkage in journal_entry_sources
            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $postedJournal->id,
                'source_type' => 'receivable',
                'source_id' => $lockedInvoice->id,
                'leg_role' => 'primary',
            ]);

            // 6. Append-only subledger recording
            $this->subledgerService->recordInvoiceIssuance($lockedInvoice, $postedJournal->id, $issuer);

            AuditService::log(
                action: 'INVOICE_ISSUED',
                modelType: Receivable::class,
                modelId: $lockedInvoice->id,
                oldValues: $oldValues,
                newValues: $lockedInvoice->fresh()->toArray(),
                notes: "Invoice {$lockedInvoice->receivable_number} resmi diterbitkan oleh User #{$issuer->id}. Jurnal GL: #{$postedJournal->entry_number}",
                userId: $issuer->id,
                organizationId: $orgId
            );

            return $lockedInvoice->fresh(['items', 'counterparty', 'creator', 'approver', 'postedJournalEntry', 'ledgerEntries']);
        });
    }

    /**
     * Cancels an invoice.
     * If the invoice was already ISSUED, reverses the GL journal and appends a cancellation subledger entry.
     */
    public function cancel(Receivable $invoice, string $reason, User $actor, ?string $cancellationDate = null): Receivable
    {
        return DB::transaction(function () use ($invoice, $reason, $actor, $cancellationDate) {
            $orgId = $invoice->organization_id;
            $this->ensureTenantAccess($orgId);

            $lockedInvoice = Receivable::withoutGlobalScopes()
                ->where('id', $invoice->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedInvoice->status, [InvoiceStatus::CANCELLED, InvoiceStatus::REVERSED], true)) {
                throw new InvalidInvoiceStatusTransitionException(
                    "Invoice {$lockedInvoice->receivable_number} sudah dibatalkan sebelumnya."
                );
            }

            if (in_array($lockedInvoice->status, [InvoiceStatus::PAID, InvoiceStatus::PARTIALLY_PAID], true)) {
                throw new InvalidInvoiceStatusTransitionException(
                    "Invoice {$lockedInvoice->receivable_number} memiliki catatan pembayaran dan tidak dapat dibatalkan langsung."
                );
            }

            $oldValues = $lockedInvoice->toArray();
            $reversalJournalId = null;
            $effectiveCancelDate = $cancellationDate ?? $lockedInvoice->issue_date->format('Y-m-d');

            // If issued and has posted GL journal, reverse the journal via JournalPostingService
            if ($lockedInvoice->status === InvoiceStatus::ISSUED && $lockedInvoice->posted_journal_entry_id !== null) {
                $postedJournal = JournalEntry::withoutGlobalScopes()->find($lockedInvoice->posted_journal_entry_id);
                if ($postedJournal && $postedJournal->isPosted()) {
                    $reversalJournal = $this->journalPostingService->reverse(
                        $postedJournal,
                        $actor,
                        reversalDate: $effectiveCancelDate,
                        reason: "Pembatalan invoice {$lockedInvoice->receivable_number}: {$reason}"
                    );
                    $reversalJournalId = $reversalJournal->id;
                }

                // Append cancellation entry in subledger
                $this->subledgerService->recordCancellation($lockedInvoice, $reason, $reversalJournalId, $actor, $effectiveCancelDate);
            }

            $lockedInvoice->status = InvoiceStatus::CANCELLED;
            $cancelNote = "[DIBATALKAN oleh User #{$actor->id}]: ".trim($reason);
            $lockedInvoice->description = $lockedInvoice->description ? $lockedInvoice->description."\n".$cancelNote : $cancelNote;
            $lockedInvoice->save();

            AuditService::log(
                action: 'INVOICE_CANCELLED',
                modelType: Receivable::class,
                modelId: $lockedInvoice->id,
                oldValues: $oldValues,
                newValues: $lockedInvoice->fresh()->toArray(),
                notes: "Invoice {$lockedInvoice->receivable_number} dibatalkan oleh User #{$actor->id}. Alasan: {$reason}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $lockedInvoice->fresh(['items', 'counterparty', 'creator', 'approver', 'postedJournalEntry']);
        });
    }

    /**
     * Lists invoices with filtering.
     */
    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = Receivable::withoutGlobalScopes()
            ->with(['items.billingType', 'counterparty', 'creator', 'approver', 'postedJournalEntry'])
            ->where('organization_id', $organizationId);

        if (! empty($filters['counterparty_id'])) {
            $query->where('counterparty_id', (int) $filters['counterparty_id']);
        }

        if (! empty($filters['open_only'])) {
            $query->whereIn('status', [
                InvoiceStatus::ISSUED->value,
                InvoiceStatus::PARTIALLY_PAID->value,
                InvoiceStatus::OVERDUE->value,
                InvoiceStatus::OUTSTANDING->value,
            ])->where('outstanding_amount', '>', '0.00');
        } elseif (! empty($filters['statuses'])) {
            $statuses = is_array($filters['statuses'])
                ? $filters['statuses']
                : array_values(array_filter(array_map('trim', explode(',', (string) $filters['statuses']))));
            if (! empty($statuses)) {
                $query->whereIn('status', $statuses);
            }
        } elseif (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['billing_period'])) {
            $query->where('billing_period', $filters['billing_period']);
        }

        if (! empty($filters['receivable_type'])) {
            $query->where('receivable_type', $filters['receivable_type']);
        }

        if (! empty($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(function (Builder $q) use ($search) {
                $q->where('receivable_number', 'LIKE', $search)
                    ->orWhere('description', 'LIKE', $search);
            });
        }

        return $query->orderByDesc('id');
    }

    private function resolveSchoolLevel(Counterparty $school): SchoolLevel
    {
        $profile = $school->schoolProfile;
        if ($profile && $profile->school_level instanceof SchoolLevel) {
            return $profile->school_level;
        }

        return SchoolLevel::inferFromName($school->name.' '.$school->code);
    }

    private function resolveAffiliationStatus(Counterparty $school): AffiliationStatus
    {
        $profile = $school->schoolProfile;
        if ($profile && $profile->affiliation_status instanceof AffiliationStatus) {
            return $profile->affiliation_status;
        }

        return AffiliationStatus::ALL;
    }

    private function resolveOpeningBalanceEquityAccount(int $organizationId): Account
    {
        $mappedId = AccountMapping::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('mapping_type', 'opening_balance')
            ->where('mapping_key', 'equity_counterpart')
            ->where('is_active', true)
            ->value('account_id');

        $account = $mappedId
            ? Account::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $mappedId)
                ->where('is_postable', true)
                ->where('is_active', true)
                ->first()
            : null;

        if (! $account) {
            $account = Account::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', '3100')
                ->where('is_postable', true)
                ->where('is_active', true)
                ->first();
        }

        if (! $account) {
            throw new OpeningBalanceConfigurationException(
                'Akun Ekuitas Saldo Awal (3100) belum dikonfigurasi untuk penerbitan saldo awal piutang.'
            );
        }

        return $account;
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak. Operasi untuk organisasi #{$organizationId}, tenant aktif: #".TenantContext::getTenantId()
            );
        }
    }
}
