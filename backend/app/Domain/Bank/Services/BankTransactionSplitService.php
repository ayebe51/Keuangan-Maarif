<?php

namespace App\Domain\Bank\Services;

use App\Domain\Accounting\Exceptions\InvalidWorkflowStateException;
use App\Domain\Accounting\Exceptions\SegregationOfDutiesException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\Services\AccountService;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Bank\Models\BankTransactionSplit;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * 1-to-N Bank Transaction Split Service (Phase 20.7).
 *
 * Memecah 1 mutasi bank menjadi N alokasi/pos klasifikasi atomik yang menghasilkan
 * satu JournalEntry komposit seimbang dan tetap mempertahankan keutuhan nominal
 * mutasi bank asli (BankRawSource & BankTransaction->amount tidak pernah dimutasi)
 * agar kompatibel dengan L3_AGGREGATE (ONE_BANK_TO_MANY_LEDGER) Bank Reconciliation.
 */
class BankTransactionSplitService
{
    public function __construct(
        protected AccountService $accountService,
        protected AccountMappingResolver $accountMappingResolver,
        protected FiscalPeriodService $fiscalPeriodService,
        protected JournalPostingService $journalPostingService
    ) {}

    /**
     * Draft or replace draft splits for a BankTransaction with strict BCMath sum == parent amount.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return Collection<int, BankTransactionSplit>
     */
    public function split(int $bankTransactionId, array $lines, User $maker, ?string $notes = null): Collection
    {
        return DB::transaction(function () use ($bankTransactionId, $lines, $maker, $notes): Collection {
            $bankTx = BankTransaction::withoutGlobalScopes()
                ->where('id', $bankTransactionId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $bankTx->organization_id;
            $this->assertTenantAndActiveActor($maker, $orgId);

            if (count($lines) < 2) {
                throw new InvalidArgumentException(
                    'Pemecahan mutasi bank 1-to-N (split) wajib terdiri dari minimal 2 baris tujuan.'
                );
            }

            $alreadyPostedSplits = BankTransactionSplit::withoutGlobalScopes()
                ->where('bank_transaction_id', $bankTx->id)
                ->where('status', BankTransactionSplit::STATUS_POSTED)
                ->exists();

            if ($alreadyPostedSplits) {
                throw new InvalidWorkflowStateException(
                    "Mutasi bank #{$bankTx->id} sudah memiliki rincian split yang diposting ke buku besar."
                );
            }

            if ($bankTx->business_transaction_id !== null) {
                $existingBt = BusinessTransaction::withoutGlobalScopes()->find($bankTx->business_transaction_id);
                if ($existingBt && $existingBt->status === 'posted') {
                    throw new InvalidWorkflowStateException(
                        "Mutasi bank #{$bankTx->id} sudah diposting sebagai BusinessTransaction {$existingBt->transaction_number}."
                    );
                }
            }

            $reconStatus = strtolower((string) ($bankTx->reconciliation_status?->value ?? $bankTx->reconciliation_status ?? ''));
            if (in_array($reconStatus, ['reconciled', 'matched'], true)) {
                throw new InvalidWorkflowStateException(
                    "Mutasi bank #{$bankTx->id} sudah berstatus '{$reconStatus}' pada rekonsiliasi bank dan tidak dapat dipecah."
                );
            }

            $hasReceipt = PaymentReceipt::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('bank_transaction_id', $bankTx->id)
                ->exists();

            if ($hasReceipt) {
                throw new InvalidWorkflowStateException(
                    "Mutasi bank #{$bankTx->id} sudah tercatat sebagai PaymentReceipt Piutang Madrasah dan tidak dapat dipecah melalui Split 1-to-N."
                );
            }

            // Replace any uncommitted draft splits cleanly
            BankTransactionSplit::withoutGlobalScopes()
                ->where('bank_transaction_id', $bankTx->id)
                ->where('status', BankTransactionSplit::STATUS_DRAFT)
                ->delete();

            $parentAmount = Money::of($bankTx->amount)->getAmount();
            $sum = '0.00';
            $createdSplits = collect();

            foreach ($lines as $index => $line) {
                $seq = $index + 1;
                $lineAmount = Money::of($line['amount'] ?? '0.00');
                if (! $lineAmount->isPositive()) {
                    throw new InvalidArgumentException("Nominal baris split ke-{$seq} wajib lebih besar dari nol.");
                }

                $sum = bcadd($sum, $lineAmount->getAmount(), 2);

                $account = $this->validateTargetAccount((int) ($line['target_account_id'] ?? 0), $orgId, $line['fund_id'] ?? null);
                $counterpartyId = $this->validateOptionalCounterparty($line['counterparty_id'] ?? null, $orgId);
                $fundId = $this->validateOptionalFund($line['fund_id'] ?? null, $orgId);
                $receivableId = $this->validateOptionalReceivable($line['receivable_id'] ?? null, $orgId);

                $description = trim((string) ($line['description'] ?? ''));
                if ($description === '') {
                    $description = trim((string) ($bankTx->description ?? "Split #{$seq} mutasi #{$bankTx->id}"));
                }
                $description = mb_substr($description, 0, 255);

                $classificationType = strtoupper(trim((string) ($line['classification_type'] ?? 'SPLIT_ITEM')));
                if ($classificationType === '') {
                    $classificationType = 'SPLIT_ITEM';
                }

                $split = BankTransactionSplit::create([
                    'organization_id' => $orgId,
                    'bank_transaction_id' => $bankTx->id,
                    'split_sequence' => $seq,
                    'amount' => $lineAmount->getAmount(),
                    'counterparty_id' => $counterpartyId,
                    'target_account_id' => $account->id,
                    'fund_id' => $fundId,
                    'receivable_id' => $receivableId,
                    'classification_type' => mb_substr($classificationType, 0, 40),
                    'description' => $description,
                    'status' => BankTransactionSplit::STATUS_DRAFT,
                    'created_by' => $maker->id,
                    'metadata' => [
                        'notes' => $notes,
                        'target_account_code' => $account->code,
                    ],
                ]);

                $createdSplits->push($split);
            }

            if (bccomp($sum, $parentAmount, 2) !== 0) {
                throw new InvalidArgumentException(
                    "Total nominal split (Rp {$sum}) tidak sama dengan nominal mutasi bank induk (Rp {$parentAmount})."
                );
            }

            AuditService::log(
                action: 'BANK_TRANSACTION_SPLIT_DRAFTED',
                modelType: BankTransaction::class,
                modelId: $bankTx->id,
                newValues: [
                    'bank_transaction_id' => $bankTx->id,
                    'parent_amount' => $parentAmount,
                    'split_count' => $createdSplits->count(),
                    'split_total' => $sum,
                ],
                notes: "Draft split 1-to-N ({$createdSplits->count()} baris) dibuat untuk BankTransaction #{$bankTx->id}.",
                userId: $maker->id,
                organizationId: $orgId
            );

            return $createdSplits;
        });
    }

    /**
     * Cancel and delete uncommitted draft splits for a BankTransaction.
     */
    public function cancelDraftSplits(int $bankTransactionId, User $actor): int
    {
        return DB::transaction(function () use ($bankTransactionId, $actor): int {
            $bankTx = BankTransaction::withoutGlobalScopes()
                ->where('id', $bankTransactionId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $bankTx->organization_id;
            $this->assertTenantAndActiveActor($actor, $orgId);

            $hasPosted = BankTransactionSplit::withoutGlobalScopes()
                ->where('bank_transaction_id', $bankTx->id)
                ->where('status', BankTransactionSplit::STATUS_POSTED)
                ->exists();

            if ($hasPosted) {
                throw new InvalidWorkflowStateException(
                    "Mutasi bank #{$bankTx->id} memiliki split yang sudah diposting dan tidak dapat dibatalkan."
                );
            }

            $deleted = BankTransactionSplit::withoutGlobalScopes()
                ->where('bank_transaction_id', $bankTx->id)
                ->where('status', BankTransactionSplit::STATUS_DRAFT)
                ->delete();

            if ($deleted > 0) {
                AuditService::log(
                    action: 'BANK_TRANSACTION_SPLIT_CANCELLED',
                    modelType: BankTransaction::class,
                    modelId: $bankTx->id,
                    newValues: ['bank_transaction_id' => $bankTx->id, 'deleted_drafts' => $deleted],
                    notes: "Draft split 1-to-N ({$deleted} baris) dibatalkan pada BankTransaction #{$bankTx->id}.",
                    userId: $actor->id,
                    organizationId: $orgId
                );
            }

            return $deleted;
        });
    }

    /**
     * Approve and post draft splits as one balanced composite JournalEntry.
     * Enforces DEC-002 Maker != Checker and Canonical Lock Order (FiscalPeriod -> BankTransaction -> Splits).
     *
     * @return array{
     *     bank_transaction: BankTransaction,
     *     splits: Collection<int, BankTransactionSplit>,
     *     journal_entry: JournalEntry,
     *     bank_journal_line_ids: array<int, int>
     * }
     */
    public function approveAndPostComposite(int $bankTransactionId, User $approver): array
    {
        return DB::transaction(function () use ($bankTransactionId, $approver): array {
            $probe = BankTransaction::withoutGlobalScopes()->findOrFail($bankTransactionId);
            $orgId = (int) $probe->organization_id;

            $this->assertTenantAndActiveActor($approver, $orgId);

            if (! $this->hasPermissions($approver, ['journal.approve', 'journal.post'])) {
                throw new AuthorizationException(
                    "User #{$approver->id} tidak memiliki izin (journal.approve dan journal.post) untuk memposting split mutasi bank."
                );
            }

            // Canonical Lock Order 1: Open Fiscal Period lockForUpdate
            $entryDate = $probe->transaction_date->format('Y-m-d');
            $this->fiscalPeriodService->ensureDateInOpenPeriod($entryDate, $orgId, lockForUpdate: true);

            // Canonical Lock Order 2: BankTransaction lockForUpdate
            $bankTx = BankTransaction::withoutGlobalScopes()
                ->where('id', $bankTransactionId)
                ->lockForUpdate()
                ->firstOrFail();

            $draftSplits = BankTransactionSplit::withoutGlobalScopes()
                ->where('bank_transaction_id', $bankTx->id)
                ->where('status', BankTransactionSplit::STATUS_DRAFT)
                ->orderBy('split_sequence')
                ->lockForUpdate()
                ->get();

            if ($draftSplits->count() < 2) {
                throw new InvalidWorkflowStateException(
                    "Mutasi bank #{$bankTx->id} belum memiliki minimal 2 baris split berstatus draft untuk diposting."
                );
            }

            $parentAmount = Money::of($bankTx->amount)->getAmount();
            $sum = '0.00';

            foreach ($draftSplits as $split) {
                if ((int) $split->created_by === (int) $approver->id) {
                    throw new SegregationOfDutiesException($approver->id, "SPLIT-BT-{$bankTx->id}");
                }

                $sum = bcadd($sum, Money::of($split->amount)->getAmount(), 2);
            }

            if (bccomp($sum, $parentAmount, 2) !== 0) {
                throw new InvalidWorkflowStateException(
                    "Akumulasi draft split (Rp {$sum}) tidak sama dengan nominal mutasi induk (Rp {$parentAmount})."
                );
            }

            $bankAccount = BankAccount::withoutGlobalScopes()->where('id', $bankTx->bank_account_id)->lockForUpdate()->firstOrFail();
            $bankCoa = $this->accountMappingResolver->resolveBankAccount($bankAccount, $orgId);

            // Use the first split creator as the JournalEntry draft maker (preserving DEC-002 across JournalPostingService)
            $maker = User::findOrFail((int) $draftSplits->first()->created_by);
            if ((int) $maker->id === (int) $approver->id) {
                throw new SegregationOfDutiesException($approver->id, "SPLIT-BT-{$bankTx->id}");
            }

            $lines = [];
            foreach ($draftSplits as $split) {
                $amt = Money::of($split->amount)->getAmount();

                if ($bankTx->isCashIn()) {
                    $lines[] = [
                        'account_id' => $bankCoa->id,
                        'debit' => $amt,
                        'credit' => '0.00',
                        'bank_account_id' => $bankAccount->id,
                        'counterparty_id' => $split->counterparty_id,
                        'fund_id' => $split->fund_id,
                        'receivable_id' => $split->receivable_id,
                        'description' => "Split #{$split->split_sequence} (Bank Masuk): {$split->description}",
                    ];
                    $lines[] = [
                        'account_id' => $split->target_account_id,
                        'debit' => '0.00',
                        'credit' => $amt,
                        'counterparty_id' => $split->counterparty_id,
                        'fund_id' => $split->fund_id,
                        'receivable_id' => $split->receivable_id,
                        'description' => "Split #{$split->split_sequence}: {$split->description}",
                    ];
                } else {
                    $lines[] = [
                        'account_id' => $split->target_account_id,
                        'debit' => $amt,
                        'credit' => '0.00',
                        'counterparty_id' => $split->counterparty_id,
                        'fund_id' => $split->fund_id,
                        'receivable_id' => $split->receivable_id,
                        'description' => "Split #{$split->split_sequence}: {$split->description}",
                    ];
                    $lines[] = [
                        'account_id' => $bankCoa->id,
                        'debit' => '0.00',
                        'credit' => $amt,
                        'bank_account_id' => $bankAccount->id,
                        'counterparty_id' => $split->counterparty_id,
                        'fund_id' => $split->fund_id,
                        'receivable_id' => $split->receivable_id,
                        'description' => "Split #{$split->split_sequence} (Bank Keluar): {$split->description}",
                    ];
                }
            }

            $journalDraft = $this->journalPostingService->createDraft([
                'organization_id' => $orgId,
                'entry_date' => $entryDate,
                'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
                'reference' => "SPLIT-BT-{$bankTx->id}",
                'description' => "Jurnal Komposit 1-to-N Split Bank #{$bankTx->id} ({$draftSplits->count()} pos)",
                'lines' => $lines,
            ], $maker);

            $postedEntry = $this->journalPostingService->post($journalDraft, $approver);

            foreach ($draftSplits as $idx => $split) {
                JournalEntrySource::create([
                    'organization_id' => $orgId,
                    'journal_entry_id' => $postedEntry->id,
                    'source_type' => JournalEntrySource::TYPE_BANK_TRANSACTION_SPLIT,
                    'source_id' => $split->id,
                    'business_transaction_id' => null,
                    'leg_role' => $idx === 0 ? JournalEntrySource::ROLE_PRIMARY : JournalEntrySource::ROLE_SECONDARY,
                ]);

                $split->status = BankTransactionSplit::STATUS_POSTED;
                $split->approved_by = $approver->id;
                $split->posted_journal_entry_id = $postedEntry->id;
                $split->save();
            }

            // Update parent classification status WITHOUT mutating parent amount or raw_source
            $bankTx->classification_status = ClassificationStatus::CLASSIFIED;
            $bankTx->save();

            $bankLineIds = $postedEntry->lines
                ->where('account_id', $bankCoa->id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            AuditService::log(
                action: 'BANK_TRANSACTION_SPLIT_POSTED',
                modelType: BankTransaction::class,
                modelId: $bankTx->id,
                newValues: [
                    'bank_transaction_id' => $bankTx->id,
                    'journal_entry_id' => $postedEntry->id,
                    'entry_number' => $postedEntry->entry_number,
                    'split_count' => $draftSplits->count(),
                    'total_amount' => $parentAmount,
                ],
                notes: "Split 1-to-N BankTransaction #{$bankTx->id} diposting ke {$postedEntry->entry_number}.",
                userId: $approver->id,
                organizationId: $orgId
            );

            return [
                'bank_transaction' => $bankTx->fresh(['splits']),
                'splits' => $draftSplits->map->fresh(),
                'journal_entry' => $postedEntry,
                'bank_journal_line_ids' => $bankLineIds,
            ];
        });
    }

    private function validateTargetAccount(int $accountId, int $orgId, mixed $fundId): Account
    {
        if ($accountId <= 0) {
            throw new InvalidArgumentException('Target COA account wajib diisi untuk setiap baris split.');
        }

        $account = $this->accountService->ensurePostable($accountId, $orgId);

        if ($account->code === '1210') {
            throw new InvalidArgumentException(
                'Akun kontrol Piutang Madrasah (1210) hanya boleh dimutasi melalui modul Piutang (PaymentReceipt & PaymentAllocationEngine).'
            );
        }

        if (str_starts_with((string) $account->code, '21')) {
            throw new InvalidArgumentException(
                "Akun kontrol Dana Terikat ({$account->code}) eksklusif untuk Fund Subledger (Phase 9) dan tidak dapat dijurnal langsung melalui split."
            );
        }

        if ($account->code === '2200' && $fundId !== null) {
            throw new InvalidArgumentException(
                'Akun Titipan / Unapplied Cash (2200) tidak diperbolehkan terikat dengan Fund.'
            );
        }

        return $account;
    }

    private function validateOptionalCounterparty(mixed $counterpartyId, int $orgId): ?int
    {
        if ($counterpartyId === null || $counterpartyId === '') {
            return null;
        }

        $cp = Counterparty::withoutGlobalScopes()->find((int) $counterpartyId);
        if (! $cp || (int) $cp->organization_id !== $orgId) {
            throw new CrossTenantViolationException("Counterparty #{$counterpartyId} tidak valid untuk organisasi #{$orgId}.");
        }

        return (int) $cp->id;
    }

    private function validateOptionalFund(mixed $fundId, int $orgId): ?int
    {
        if ($fundId === null || $fundId === '') {
            return null;
        }

        $fund = Fund::withoutGlobalScopes()->find((int) $fundId);
        if (! $fund || (int) $fund->organization_id !== $orgId) {
            throw new CrossTenantViolationException("Fund #{$fundId} tidak valid untuk organisasi #{$orgId}.");
        }

        return (int) $fund->id;
    }

    private function validateOptionalReceivable(mixed $receivableId, int $orgId): ?int
    {
        if ($receivableId === null || $receivableId === '') {
            return null;
        }

        $rec = Receivable::withoutGlobalScopes()->find((int) $receivableId);
        if (! $rec || (int) $rec->organization_id !== $orgId) {
            throw new CrossTenantViolationException("Receivable #{$receivableId} tidak valid untuk organisasi #{$orgId}.");
        }

        return (int) $rec->id;
    }

    private function assertTenantAndActiveActor(User $actor, int $orgId): void
    {
        if (! $actor->is_active) {
            throw new AuthorizationException("User #{$actor->id} tidak aktif.");
        }

        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
            throw new CrossTenantViolationException(
                "Akses ditolak: organisasi target #{$orgId} berbeda dengan tenant aktif #".TenantContext::getTenantId().'.'
            );
        }

        if (! $actor->isSuperAdmin() && (int) $actor->organization_id !== $orgId) {
            throw new CrossTenantViolationException(
                "User #{$actor->id} tidak memiliki akses ke organisasi #{$orgId}."
            );
        }
    }

    /**
     * @param  list<string>  $permissions
     */
    private function hasPermissions(User $user, array $permissions): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach ($permissions as $permission) {
            try {
                if (! $user->hasPermissionTo($permission, 'sanctum') && ! $user->hasPermissionTo($permission)) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }
}
