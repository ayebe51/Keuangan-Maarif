<?php

namespace App\Domain\Reconciliation\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\MatchLevel;
use App\Domain\Reconciliation\Enums\ReconciliationEventType;
use App\Domain\Reconciliation\Enums\ReconciliationItemType;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Exceptions\AlreadyReconciledTransactionException;
use App\Domain\Reconciliation\Exceptions\ImmutableReconciliationException;
use App\Domain\Reconciliation\Exceptions\InvalidReconciliationWorkflowException;
use App\Domain\Reconciliation\Exceptions\ReconciliationSelfApprovalException;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationEvent;
use App\Domain\Reconciliation\Models\ReconciliationItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Reconciling Items, Exception Governance & GL Adjustment Engine (Subphase P10.5).
 *
 * Enforces:
 * - Strict Maker-Checker DEC-002 without SuperAdmin bypass on approvals & rejections
 * - Two-way adjusted proof signed adjustment rules (bank/book sides, pure BCMath)
 * - Single Accounting Core GL adjustment posting exclusively via JournalPostingService
 * - Prohibition on mutating control accounts 1210, 21xx, and 2200 (RSK-R11)
 * - Pessimistic FOR UPDATE locking against double adjustment posting
 */
class ReconciliationExceptionService
{
    public function __construct(
        protected ReconciliationLedgerResolver $ledgerResolver,
        protected ReconciliationSessionService $sessionService,
        protected ReconciliationItemService $itemService,
        protected JournalPostingService $journalPostingService,
        protected FiscalPeriodService $fiscalPeriodService
    ) {}

    /**
     * Proposes a reconciling item / exception on an active mutable reconciliation session.
     * Enters PENDING_APPROVAL until approved by a distinct Checker (BD-R02 & DEC-002).
     *
     * @param  array<string, mixed>  $data
     */
    public function addException(int $reconciliationId, array $data, User $actor): ReconciliationItem
    {
        $rawType = (string) ($data['item_type'] ?? '');
        $itemType = ReconciliationItemType::tryFrom($rawType);
        if (! $itemType || ! $itemType->isReconcilingException()) {
            throw new InvalidReconciliationWorkflowException(
                "Jenis reconciling item '{$rawType}' tidak valid untuk exception rekonsiliasi."
            );
        }

        $evidence = trim((string) ($data['evidence'] ?? $data['reason'] ?? ''));
        if (mb_strlen($evidence) < 10) {
            throw new InvalidReconciliationWorkflowException(
                'Exception / reconciling item wajib menyertakan alasan & bukti dokumenter (evidence) minimal 10 karakter.'
            );
        }

        $bankTransactionId = isset($data['bank_transaction_id']) ? (int) $data['bank_transaction_id'] : null;
        $journalLineId = isset($data['journal_line_id']) ? (int) $data['journal_line_id'] : null;

        $itemId = DB::transaction(function () use ($reconciliationId, $itemType, $evidence, $bankTransactionId, $journalLineId, $data, $actor): int {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            // Canonical Lock Order: 1. fiscal_periods -> 2. bank_accounts -> 3. reconciliations
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            $bankAccount = BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan tidak dapat menambah exception."
                );
            }

            $coaAccount = $this->ledgerResolver->resolveBankAndCoaAccount((int) $bankAccount->id, $orgId)['coa_account'];

            $bankTx = null;
            if ($bankTransactionId !== null) {
                $bankTx = BankTransaction::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('id', $bankTransactionId)
                    ->lockForUpdate()
                    ->first();

                if (! $bankTx || (int) $bankTx->bank_account_id !== (int) $bankAccount->id) {
                    throw new InvalidReconciliationWorkflowException(
                        "BankTransaction #{$bankTransactionId} tidak ditemukan pada rekening bank sesi rekonsiliasi."
                    );
                }

                $this->assertSourceNotClaimed($orgId, $bankTx->id, null);
            }

            $journalLine = null;
            if ($journalLineId !== null) {
                $journalLine = DB::table('journal_lines')
                    ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                    ->where('journal_lines.id', $journalLineId)
                    ->where('journal_entries.organization_id', $orgId)
                    ->select(
                        'journal_lines.*',
                        'journal_entries.status as entry_status',
                        'journal_entries.entry_number'
                    )
                    ->lockForUpdate()
                    ->first();

                if (! $journalLine) {
                    throw new CrossTenantViolationException("JournalLine #{$journalLineId} tidak ditemukan pada organisasi #{$orgId}.");
                }

                if ((int) $journalLine->account_id !== (int) $coaAccount->id) {
                    throw new InvalidReconciliationWorkflowException(
                        "Baris jurnal #{$journalLine->id} tidak menggunakan akun COA bank terkait (#{$coaAccount->id})."
                    );
                }

                if ($journalLine->bank_account_id !== null && (int) $journalLine->bank_account_id !== (int) $bankAccount->id) {
                    throw new InvalidReconciliationWorkflowException(
                        "Baris jurnal #{$journalLine->id} terikat pada rekening bank lain (#{$journalLine->bank_account_id})."
                    );
                }

                if (! in_array((string) $journalLine->entry_status, [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED], true)) {
                    throw new InvalidReconciliationWorkflowException(
                        "Hanya jurnal berstatus POSTED/REVERSED yang boleh dijadikan reconciling item (diterima: {$journalLine->entry_status})."
                    );
                }

                $this->assertSourceNotClaimed($orgId, null, (int) $journalLine->id);
            }

            // Enforce source requirements per PostgreSQL chk_ri_source_present & accounting semantics
            $this->validateExceptionSourceRequirements($itemType, $bankTx, $journalLine);

            // Resolve positive monetary amount & canonical side/signed adjustment
            [$amount, $side, $signedAmount] = $this->resolveAmountSideAndSignedAdjustment(
                itemType: $itemType,
                data: $data,
                bankTx: $bankTx,
                journalLine: $journalLine
            );

            $metadata = [
                'exception_type' => $itemType->value,
                'reconciliation_side' => $side,
                'signed_adjustment_amount' => $signedAmount,
                'requires_adjustment_journal' => $itemType->requiresAdjustmentJournal(),
            ];
            if (! empty($data['document_reference'])) {
                $metadata['document_reference'] = trim((string) $data['document_reference']);
            }
            if (! empty($data['notes'])) {
                $metadata['notes'] = trim((string) $data['notes']);
            }

            $item = ReconciliationItem::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'bank_transaction_id' => $bankTx?->id,
                'journal_entry_id' => $journalLine ? (int) $journalLine->journal_entry_id : null,
                'journal_line_id' => $journalLine ? (int) $journalLine->id : null,
                'item_type' => $itemType->value,
                'reconciliation_side' => $side,
                'match_level' => MatchLevel::L4->value,
                'match_status' => ReconciliationMatchStatus::PENDING_APPROVAL->value,
                'amount' => $amount,
                'signed_adjustment_amount' => $signedAmount,
                'confidence_score' => null,
                'evidence' => $evidence,
                'match_metadata' => $metadata,
                'created_by' => $actor->id,
            ]);

            if ($recon->status === Reconciliation::STATUS_DRAFT) {
                $recon->status = Reconciliation::STATUS_IN_PROGRESS;
                $recon->save();
            }

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::EXCEPTION_CREATED,
                'actor_id' => $actor->id,
                'payload' => [
                    'item_id' => $item->id,
                    'item_type' => $itemType->value,
                    'reconciliation_side' => $side,
                    'amount' => $amount,
                    'signed_adjustment_amount' => $signedAmount,
                    'bank_transaction_id' => $bankTx?->id,
                    'journal_line_id' => $journalLine ? (int) $journalLine->id : null,
                ],
                'reason' => $evidence,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_EXCEPTION_CREATED',
                modelType: ReconciliationItem::class,
                modelId: $item->id,
                newValues: $item->toArray(),
                notes: "Exception {$itemType->value} #{$item->id} diajukan pada {$recon->reconciliation_number}.",
                userId: $actor->id,
                organizationId: $orgId
            );

            return (int) $item->id;
        });

        $this->sessionService->refreshBalances($reconciliationId, $actor);

        return ReconciliationItem::withoutGlobalScopes()->findOrFail($itemId);
    }

    /**
     * Approves a pending reconciling item after strict DEC-002 Maker != Checker verification.
     */
    public function approveException(int $reconciliationId, int $itemId, User $checker): ReconciliationItem
    {
        DB::transaction(function () use ($reconciliationId, $itemId, $checker): void {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            // Canonical Lock Order
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan exception tidak dapat disetujui."
                );
            }

            $item = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();

            $itemType = ReconciliationItemType::tryFrom((string) $item->item_type);
            if (! $itemType || ! $itemType->isReconcilingException()) {
                throw new InvalidReconciliationWorkflowException(
                    "Item #{$item->id} bukan merupakan reconciling exception."
                );
            }

            if ($item->match_status !== ReconciliationMatchStatus::PENDING_APPROVAL->value) {
                throw new InvalidReconciliationWorkflowException(
                    "Exception #{$item->id} berstatus '{$item->match_status}' (bukan 'pending_approval')."
                );
            }

            // Strict Maker-Checker DEC-002 without SuperAdmin bypass
            if ($item->created_by !== null && (int) $item->created_by === (int) $checker->id) {
                throw new ReconciliationSelfApprovalException($checker->id, $recon->reconciliation_number);
            }

            $bankTx = null;
            if ($item->bank_transaction_id !== null) {
                $bankTx = BankTransaction::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('id', $item->bank_transaction_id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            if ($item->journal_line_id !== null) {
                DB::table('journal_lines')
                    ->where('organization_id', $orgId)
                    ->where('id', $item->journal_line_id)
                    ->lockForUpdate()
                    ->first();
            }

            $this->assertSourceNotClaimed($orgId, $item->bank_transaction_id ? (int) $item->bank_transaction_id : null, $item->journal_line_id ? (int) $item->journal_line_id : null, $item->id);

            $before = $item->toArray();

            $item->match_status = ReconciliationMatchStatus::APPROVED_EXCEPTION->value;
            $item->approved_by = $checker->id;
            $item->approved_at = now();
            $item->save();

            if ($bankTx) {
                $bankTx->reconciliation_status = $itemType === ReconciliationItemType::EXCLUDED
                    ? BankReconciliationStatus::EXCLUDED
                    : BankReconciliationStatus::MATCHED;
                $bankTx->reconciliation_id = $recon->id;
                $bankTx->save();
            }

            // Clean up competing SUGGESTED pairs & L3 groups referencing the claimed source row
            $this->itemService->cleanupCompetingSuggestions(
                orgId: $orgId,
                reconId: $recon->id,
                claimedBankIds: $item->bank_transaction_id ? [(int) $item->bank_transaction_id] : [],
                claimedLineIds: $item->journal_line_id ? [(int) $item->journal_line_id] : [],
                excludeItemId: $item->id
            );

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::EXCEPTION_APPROVED,
                'actor_id' => $checker->id,
                'payload' => [
                    'item_id' => $item->id,
                    'item_type' => $item->item_type,
                    'reconciliation_side' => $item->reconciliation_side,
                    'signed_adjustment_amount' => (string) $item->signed_adjustment_amount,
                    'bank_transaction_id' => $item->bank_transaction_id,
                    'journal_line_id' => $item->journal_line_id,
                ],
                'reason' => $item->evidence,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_EXCEPTION_APPROVED',
                modelType: ReconciliationItem::class,
                modelId: $item->id,
                oldValues: $before,
                newValues: $item->fresh()->toArray(),
                notes: "Exception {$item->item_type} #{$item->id} disetujui pada {$recon->reconciliation_number}.",
                userId: $checker->id,
                organizationId: $orgId
            );
        });

        $this->sessionService->refreshBalances(
            $reconciliationId,
            $checker,
            recomputeStatementFromRows: false
        );

        return ReconciliationItem::withoutGlobalScopes()->findOrFail($itemId);
    }

    /**
     * Rejects a pending reconciling item with mandatory reason & strict Maker != Checker.
     */
    public function rejectException(int $reconciliationId, int $itemId, User $checker, string $reason): ReconciliationItem
    {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidReconciliationWorkflowException('Alasan penolakan exception wajib diisi.');
        }

        DB::transaction(function () use ($reconciliationId, $itemId, $checker, $trimmedReason): void {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            // Canonical Lock Order
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->first();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}'."
                );
            }

            $item = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();

            $itemType = ReconciliationItemType::tryFrom((string) $item->item_type);
            if (! $itemType || ! $itemType->isReconcilingException()) {
                throw new InvalidReconciliationWorkflowException("Item #{$item->id} bukan merupakan reconciling exception.");
            }

            if ($item->match_status !== ReconciliationMatchStatus::PENDING_APPROVAL->value) {
                throw new InvalidReconciliationWorkflowException(
                    "Exception #{$item->id} berstatus '{$item->match_status}' (bukan 'pending_approval')."
                );
            }

            if ($item->created_by !== null && (int) $item->created_by === (int) $checker->id) {
                throw new ReconciliationSelfApprovalException($checker->id, $recon->reconciliation_number);
            }

            $before = $item->toArray();

            $item->match_status = ReconciliationMatchStatus::REJECTED->value;
            $item->rejection_reason = $trimmedReason;
            $item->save();

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::EXCEPTION_REJECTED,
                'actor_id' => $checker->id,
                'payload' => [
                    'item_id' => $item->id,
                    'item_type' => $item->item_type,
                ],
                'reason' => $trimmedReason,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_EXCEPTION_REJECTED',
                modelType: ReconciliationItem::class,
                modelId: $item->id,
                oldValues: $before,
                newValues: $item->fresh()->toArray(),
                notes: "Exception #{$item->id} ditolak oleh Checker: {$trimmedReason}",
                userId: $checker->id,
                organizationId: $orgId
            );
        });

        $this->sessionService->refreshBalances($reconciliationId, $checker);

        return ReconciliationItem::withoutGlobalScopes()->findOrFail($itemId);
    }

    /**
     * Posts an official GL adjustment journal exclusively via JournalPostingService (Single Accounting Core)
     * for unrecorded bank fees/interest or book errors, links JournalEntrySource(reconciliation_adjustment),
     * blocks control accounts 1210/21xx/2200, and atomically converts the exception into a MATCHED_PAIR.
     *
     * @param  array<string, mixed>  $data
     */
    public function postAdjustmentJournal(int $reconciliationId, int $itemId, User $checker, array $data = []): ReconciliationItem
    {
        DB::transaction(function () use ($reconciliationId, $itemId, $checker, $data): void {
            $probe = Reconciliation::withoutGlobalScopes()->findOrFail($reconciliationId);
            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($checker, $orgId);

            // Canonical Lock Order 1, 2, 3: fiscal_periods -> bank_accounts -> reconciliations
            $reconDate = isset($data['entry_date']) ? (string) $data['entry_date'] : null;
            FiscalPeriod::withoutGlobalScopes()->where('id', $probe->fiscal_period_id)->lockForUpdate()->first();
            $bankAccount = BankAccount::withoutGlobalScopes()->where('id', $probe->bank_account_id)->lockForUpdate()->firstOrFail();
            $recon = Reconciliation::withoutGlobalScopes()->where('id', $reconciliationId)->lockForUpdate()->firstOrFail();

            if ($recon->isCompleted()) {
                throw new ImmutableReconciliationException($recon->reconciliation_number);
            }

            if (! $recon->isMutable()) {
                throw new InvalidReconciliationWorkflowException(
                    "Sesi rekonsiliasi {$recon->reconciliation_number} berstatus '{$recon->status}' dan tidak dapat memposting jurnal penyesuaian."
                );
            }

            // Lock ReconciliationItem row against duplicate adjustment posting race (RSK-R11)
            $item = ReconciliationItem::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('reconciliation_id', $recon->id)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($item->adjustment_journal_entry_id !== null) {
                throw new InvalidReconciliationWorkflowException(
                    "Exception #{$item->id} sudah memiliki jurnal penyesuaian GL (#{$item->adjustment_journal_entry_id}) dan tidak boleh diposting ulang."
                );
            }

            $itemType = ReconciliationItemType::tryFrom((string) $item->item_type);
            if (! $itemType || ! $itemType->requiresAdjustmentJournal()) {
                throw new InvalidReconciliationWorkflowException(
                    "Item bertipe '{$item->item_type}' tidak memerlukan/mendukung posting jurnal penyesuaian GL."
                );
            }

            if (! in_array($item->match_status, [
                ReconciliationMatchStatus::PENDING_APPROVAL->value,
                ReconciliationMatchStatus::APPROVED_EXCEPTION->value,
            ], true)) {
                throw new InvalidReconciliationWorkflowException(
                    "Exception #{$item->id} berstatus '{$item->match_status}' dan tidak dapat diposting jurnal penyesuaiannya."
                );
            }

            // Strict DEC-002 Maker != Checker (Maker created item; Checker posts)
            if ($item->created_by === null) {
                throw new InvalidReconciliationWorkflowException("Exception #{$item->id} tidak memiliki pencatat (created_by) untuk verifikasi Maker-Checker.");
            }
            if ((int) $item->created_by === (int) $checker->id) {
                throw new ReconciliationSelfApprovalException($checker->id, $recon->reconciliation_number);
            }
            $maker = User::withoutGlobalScopes()->findOrFail($item->created_by);
            if (! $maker->is_active) {
                throw new CrossTenantViolationException("Maker #{$maker->id} tidak aktif.");
            }

            $bankTx = null;
            if ($item->bank_transaction_id !== null) {
                $bankTx = BankTransaction::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('id', $item->bank_transaction_id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            // Determine entry date (must be inside OPEN period and reconciliation window)
            $entryDate = $reconDate
                ?: ($bankTx ? $bankTx->transaction_date->format('Y-m-d') : $recon->reconciliation_date->format('Y-m-d'));

            $this->fiscalPeriodService->ensureDateInOpenPeriod($entryDate, $orgId, lockForUpdate: true);

            $bankCoaAccount = $this->ledgerResolver->resolveBankAndCoaAccount((int) $bankAccount->id, $orgId)['coa_account'];
            $counterAccount = $this->resolveAndValidateCounterAccount($orgId, $itemType, $bankCoaAccount, $data);

            $amount = Money::of($item->amount)->getAmount();
            $signedAmt = Money::of($item->signed_adjustment_amount)->getAmount();

            // Negative book adjustment (bank fee or downward book error) -> Cr Bank COA / Dr Expense|Counter
            // Positive book adjustment (bank interest or upward book error) -> Dr Bank COA / Cr Revenue|Counter
            $isBankDebit = bccomp($signedAmt, '0.00', 2) > 0;
            if ($itemType === ReconciliationItemType::BANK_INTEREST_UNRECORDED) {
                $isBankDebit = true;
            } elseif ($itemType === ReconciliationItemType::BANK_FEE_UNRECORDED) {
                $isBankDebit = false;
            }

            $description = trim((string) ($data['description'] ?? "Penyesuaian rekonsiliasi {$recon->reconciliation_number}: {$item->evidence}"));
            $reference = trim((string) ($data['reference'] ?? $recon->reconciliation_number.'-ADJ-'.$item->id));

            $lines = $isBankDebit
                ? [
                    [
                        'account_id' => $bankCoaAccount->id,
                        'debit' => $amount,
                        'credit' => '0.00',
                        'bank_account_id' => $bankAccount->id,
                        'counterparty_id' => $bankTx?->counterparty_id,
                        'description' => $description,
                    ],
                    [
                        'account_id' => $counterAccount->id,
                        'debit' => '0.00',
                        'credit' => $amount,
                        'counterparty_id' => $bankTx?->counterparty_id,
                        'description' => $description,
                    ],
                ]
                : [
                    [
                        'account_id' => $counterAccount->id,
                        'debit' => $amount,
                        'credit' => '0.00',
                        'counterparty_id' => $bankTx?->counterparty_id,
                        'description' => $description,
                    ],
                    [
                        'account_id' => $bankCoaAccount->id,
                        'debit' => '0.00',
                        'credit' => $amount,
                        'bank_account_id' => $bankAccount->id,
                        'counterparty_id' => $bankTx?->counterparty_id,
                        'description' => $description,
                    ],
                ];

            // Single Accounting Core: Draft created as Maker, Posted by Checker (strict SoD)
            $draft = $this->journalPostingService->createDraft([
                'organization_id' => $orgId,
                'entry_date' => $entryDate,
                'entry_type' => $isBankDebit ? JournalEntry::TYPE_RECEIPT : JournalEntry::TYPE_PAYMENT,
                'reference' => $reference,
                'description' => $description,
                'lines' => $lines,
            ], $maker);

            $postedEntry = $this->journalPostingService->post($draft, $checker);

            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $postedEntry->id,
                'source_type' => JournalEntrySource::TYPE_RECONCILIATION_ADJUSTMENT,
                'source_id' => $item->id,
                'leg_role' => JournalEntrySource::ROLE_PRIMARY,
            ]);

            $bankLine = $postedEntry->lines->firstWhere('account_id', $bankCoaAccount->id);
            if (! $bankLine) {
                throw new InvalidReconciliationWorkflowException(
                    "Baris jurnal bank COA {$bankCoaAccount->code} tidak ditemukan pada jurnal penyesuaian {$postedEntry->entry_number}."
                );
            }

            $before = $item->toArray();

            // Atomically convert unrecorded exception into matched_pair pointing to new GL journal line
            $meta = is_array($item->match_metadata) ? $item->match_metadata : [];
            $meta['adjusted_from_type'] = $item->item_type;
            $meta['adjustment_entry_number'] = $postedEntry->entry_number;
            $meta['counter_account_code'] = $counterAccount->code;

            $item->item_type = ReconciliationItemType::MATCHED_PAIR->value;
            $item->reconciliation_side = 'both';
            $item->signed_adjustment_amount = '0.00';
            $item->match_status = ReconciliationMatchStatus::MATCHED->value;
            $item->journal_entry_id = $postedEntry->id;
            $item->journal_line_id = $bankLine->id;
            $item->adjustment_journal_entry_id = $postedEntry->id;
            $item->approved_by = $item->approved_by ?? $checker->id;
            $item->approved_at = $item->approved_at ?? now();
            $item->matched_by = $checker->id;
            $item->matched_at = now();
            $item->match_metadata = $meta;
            $item->save();

            if ($bankTx) {
                $bankTx->reconciliation_status = BankReconciliationStatus::MATCHED;
                $bankTx->reconciliation_id = $recon->id;
                $bankTx->save();

                $this->itemService->cleanupCompetingSuggestions(
                    orgId: $orgId,
                    reconId: $recon->id,
                    claimedBankIds: [$bankTx->id],
                    claimedLineIds: [$bankLine->id],
                    excludeItemId: $item->id
                );
            }

            ReconciliationEvent::create([
                'organization_id' => $orgId,
                'reconciliation_id' => $recon->id,
                'event_type' => ReconciliationEventType::ADJUSTMENT_POSTED,
                'actor_id' => $checker->id,
                'payload' => [
                    'item_id' => $item->id,
                    'previous_item_type' => $before['item_type'],
                    'journal_entry_id' => $postedEntry->id,
                    'entry_number' => $postedEntry->entry_number,
                    'journal_line_id' => $bankLine->id,
                    'bank_transaction_id' => $bankTx?->id,
                    'counter_account_code' => $counterAccount->code,
                    'amount' => $amount,
                ],
                'reason' => $description,
            ]);

            AuditService::log(
                action: 'RECONCILIATION_ADJUSTMENT_POSTED',
                modelType: ReconciliationItem::class,
                modelId: $item->id,
                oldValues: $before,
                newValues: $item->fresh()->toArray(),
                notes: "Jurnal penyesuaian {$postedEntry->entry_number} diposting untuk item #{$item->id} ({$recon->reconciliation_number}).",
                userId: $checker->id,
                organizationId: $orgId
            );
        });

        $this->sessionService->refreshBalances($reconciliationId, $checker);

        return ReconciliationItem::withoutGlobalScopes()
            ->with(['adjustmentJournalEntry', 'journalLine', 'bankTransaction'])
            ->findOrFail($itemId);
    }

    /**
     * Enforces source requirements matching PostgreSQL chk_ri_source_present & R01/R02 direction rules.
     */
    protected function validateExceptionSourceRequirements(
        ReconciliationItemType $itemType,
        ?BankTransaction $bankTx,
        ?object $journalLine
    ): void {
        if (in_array($itemType, [
            ReconciliationItemType::BANK_FEE_UNRECORDED,
            ReconciliationItemType::BANK_INTEREST_UNRECORDED,
            ReconciliationItemType::EXCLUDED,
        ], true)) {
            if (! $bankTx) {
                throw new InvalidReconciliationWorkflowException(
                    "Tipe {$itemType->value} wajib menautkan bank_transaction_id."
                );
            }

            if ($itemType === ReconciliationItemType::BANK_FEE_UNRECORDED && $bankTx->isCashIn()) {
                throw new InvalidReconciliationWorkflowException(
                    'Pelanggaran Rule R02: bank_fee_unrecorded wajib bertipe mutasi OUT (Debet Bank).'
                );
            }

            if ($itemType === ReconciliationItemType::BANK_INTEREST_UNRECORDED && ! $bankTx->isCashIn()) {
                throw new InvalidReconciliationWorkflowException(
                    'Pelanggaran Rule R01: bank_interest_unrecorded wajib bertipe mutasi IN (Kredit Bank).'
                );
            }
        }

        if (in_array($itemType, [
            ReconciliationItemType::DEPOSIT_IN_TRANSIT,
            ReconciliationItemType::OUTSTANDING_CHECK,
        ], true)) {
            if (! $journalLine && ! $bankTx) {
                throw new InvalidReconciliationWorkflowException(
                    "Tipe {$itemType->value} wajib menautkan journal_line_id (atau sumber mutasi)."
                );
            }

            if ($journalLine) {
                $debit = Money::of($journalLine->debit)->getAmount();
                $credit = Money::of($journalLine->credit)->getAmount();
                if ($itemType === ReconciliationItemType::DEPOSIT_IN_TRANSIT && bccomp($debit, '0.00', 2) <= 0) {
                    throw new InvalidReconciliationWorkflowException(
                        'deposit_in_transit wajib menautkan baris jurnal kas/bank bersaldo DEBIT (> 0.00).'
                    );
                }
                if ($itemType === ReconciliationItemType::OUTSTANDING_CHECK && bccomp($credit, '0.00', 2) <= 0) {
                    throw new InvalidReconciliationWorkflowException(
                        'outstanding_check wajib menautkan baris jurnal kas/bank bersaldo CREDIT (> 0.00).'
                    );
                }
            }
        }
    }

    /**
     * Resolves positive amount, reconciliation_side ('bank'|'book'), and signed_adjustment_amount
     * aligned with ReconciliationLedgerResolver two-way proof.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string, 2: string}
     */
    protected function resolveAmountSideAndSignedAdjustment(
        ReconciliationItemType $itemType,
        array $data,
        ?BankTransaction $bankTx,
        ?object $journalLine
    ): array {
        $amount = null;
        if (isset($data['amount']) && trim((string) $data['amount']) !== '') {
            $amount = Money::of($data['amount'])->getAmount();
        } elseif ($bankTx !== null) {
            $amount = Money::of($bankTx->amount)->getAmount();
        } elseif ($journalLine !== null) {
            $debit = Money::of($journalLine->debit)->getAmount();
            $credit = Money::of($journalLine->credit)->getAmount();
            $amount = bccomp($debit, '0.00', 2) > 0 ? $debit : $credit;
        }

        if ($amount === null || bccomp($amount, '0.00', 2) <= 0) {
            throw new InvalidReconciliationWorkflowException('Nominal reconciling item wajib bernilai positif (> 0.00).');
        }

        return match ($itemType) {
            ReconciliationItemType::DEPOSIT_IN_TRANSIT => [$amount, 'bank', $amount],
            ReconciliationItemType::OUTSTANDING_CHECK => [$amount, 'bank', '-'.$amount],
            ReconciliationItemType::BANK_FEE_UNRECORDED => [$amount, 'book', '-'.$amount],
            ReconciliationItemType::BANK_INTEREST_UNRECORDED => [$amount, 'book', $amount],
            ReconciliationItemType::EXCLUDED => [$amount, 'bank', '0.00'],
            ReconciliationItemType::TIMING_DIFFERENCE,
            ReconciliationItemType::BANK_ERROR,
            ReconciliationItemType::BOOK_ERROR => $this->resolveFlexibleSideAndSigned(
                itemType: $itemType,
                amount: $amount,
                data: $data,
                bankTx: $bankTx,
                journalLine: $journalLine
            ),
            default => throw new InvalidReconciliationWorkflowException("Tipe {$itemType->value} tidak didukung."),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string, 2: string}
     */
    protected function resolveFlexibleSideAndSigned(
        ReconciliationItemType $itemType,
        string $amount,
        array $data,
        ?BankTransaction $bankTx,
        ?object $journalLine
    ): array {
        $defaultSide = $itemType === ReconciliationItemType::BOOK_ERROR ? 'book' : 'bank';
        $side = strtolower(trim((string) ($data['reconciliation_side'] ?? $defaultSide)));
        if (! in_array($side, ['bank', 'book'], true)) {
            throw new InvalidReconciliationWorkflowException(
                "reconciliation_side wajib 'bank' atau 'book' untuk tipe {$itemType->value}."
            );
        }

        $rawDir = strtolower(trim((string) ($data['adjustment_direction'] ?? '')));
        $isIncrease = match ($rawDir) {
            'increase', 'add', 'plus', '+' => true,
            'decrease', 'subtract', 'minus', '-' => false,
            default => $this->inferAdjustmentDirectionFromSource($side, $bankTx, $journalLine),
        };

        if ($isIncrease === null) {
            throw new InvalidReconciliationWorkflowException(
                "adjustment_direction ('increase' atau 'decrease') wajib diisi untuk tipe {$itemType->value}."
            );
        }

        return [$amount, $side, $isIncrease ? $amount : '-'.$amount];
    }

    private function inferAdjustmentDirectionFromSource(string $side, ?BankTransaction $bankTx, ?object $journalLine): ?bool
    {
        if ($bankTx !== null) {
            // Unrecorded bank IN in book -> increase book; wrong bank IN error -> decrease bank
            return $side === 'book' ? $bankTx->isCashIn() : ! $bankTx->isCashIn();
        }

        if ($journalLine !== null) {
            $isDebit = bccomp(Money::of($journalLine->debit)->getAmount(), '0.00', 2) > 0;

            return $side === 'bank' ? $isDebit : ! $isDebit;
        }

        return null;
    }

    /**
     * Resolves and guards counter COA account, rejecting restricted control accounts (1210, 21xx, 2200).
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveAndValidateCounterAccount(
        int $orgId,
        ReconciliationItemType $itemType,
        Account $bankCoaAccount,
        array $data
    ): Account {
        $account = null;

        if (! empty($data['counter_account_id'])) {
            $account = Account::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->findOrFail((int) $data['counter_account_id']);
        } elseif (! empty($data['counter_account_code'])) {
            $account = Account::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('code', trim((string) $data['counter_account_code']))
                ->first();
        } else {
            $defaultCode = match ($itemType) {
                ReconciliationItemType::BANK_FEE_UNRECORDED => '5200',
                ReconciliationItemType::BANK_INTEREST_UNRECORDED => '4200',
                default => null,
            };

            if ($defaultCode === null) {
                throw new InvalidReconciliationWorkflowException(
                    "counter_account_id atau counter_account_code wajib ditentukan untuk adjustment tipe {$itemType->value}."
                );
            }

            $account = Account::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('code', $defaultCode)
                ->first();
        }

        if (! $account) {
            throw new InvalidReconciliationWorkflowException(
                'Akun COA lawan untuk jurnal penyesuaian tidak ditemukan pada organisasi aktif.'
            );
        }

        if (! $account->is_postable || ! $account->is_active) {
            throw new InvalidReconciliationWorkflowException(
                "Akun COA {$account->code} ({$account->name}) tidak aktif atau bukan akun postable."
            );
        }

        if ((int) $account->id === (int) $bankCoaAccount->id) {
            throw new InvalidReconciliationWorkflowException(
                "Akun COA lawan ({$account->code}) tidak boleh sama dengan akun COA bank terkait."
            );
        }

        // Strict Control Account Isolation (1210 AR, 21xx Fund Control, 2200 Unapplied Cash, 2300 Payroll Payable) — RSK-R11 / OD-P18-04
        $code = (string) $account->code;
        if ($code === '1210' || str_starts_with($code, '21') || $code === '2200' || $code === '2300') {
            throw new InvalidReconciliationWorkflowException(
                "Akun COA pengendali {$code} ({$account->name}) dilarang digunakan langsung pada jurnal penyesuaian rekonsiliasi bank (RSK-R11)."
            );
        }

        return $account;
    }

    protected function assertSourceNotClaimed(
        int $orgId,
        ?int $bankTransactionId,
        ?int $journalLineId,
        ?int $excludeItemId = null
    ): void {
        if ($bankTransactionId !== null) {
            $btxClaimed = DB::table('reconciliation_items')
                ->where('organization_id', $orgId)
                ->where('bank_transaction_id', $bankTransactionId)
                ->whereIn('match_status', [ReconciliationMatchStatus::MATCHED->value, ReconciliationMatchStatus::APPROVED_EXCEPTION->value])
                ->when($excludeItemId !== null, fn ($q) => $q->where('id', '!=', $excludeItemId))
                ->exists();

            if ($btxClaimed) {
                throw new AlreadyReconciledTransactionException('bank_transaction', $bankTransactionId);
            }
        }

        if ($journalLineId !== null) {
            $jlClaimed = DB::table('reconciliation_items')
                ->where('organization_id', $orgId)
                ->where('journal_line_id', $journalLineId)
                ->whereIn('match_status', [ReconciliationMatchStatus::MATCHED->value, ReconciliationMatchStatus::APPROVED_EXCEPTION->value])
                ->when($excludeItemId !== null, fn ($q) => $q->where('id', '!=', $excludeItemId))
                ->exists();

            if ($jlClaimed) {
                throw new AlreadyReconciledTransactionException('journal_line', $journalLineId);
            }
        }
    }

    protected function assertTenantAndActiveActor(User $actor, int $organizationId): void
    {
        if (! $actor->is_active) {
            throw new CrossTenantViolationException("User #{$actor->id} tidak aktif.");
        }

        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Akses lintas tenant ditolak untuk organisasi #{$organizationId}.");
        }

        if (! $actor->isSuperAdmin() && $actor->organization_id !== null && (int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("User #{$actor->id} tidak terikat pada organisasi #{$organizationId}.");
        }
    }
}
