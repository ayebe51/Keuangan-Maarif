<?php

namespace App\Domain\Fund\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Fund\Enums\FundLedgerEventType;
use App\Domain\Fund\Exceptions\NegativeFundBalanceException;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundCommitment;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Models\FundReturn;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Append-only immutable Fund Subledger writer and point-in-time balance reconstructor.
 * All monetary arithmetic uses pure BCMath / Money value objects with ZERO floating-point casts.
 */
class FundSubledgerService
{
    /**
     * Acquires a row-level lock on the latest subledger entry for a Fund within a tenant.
     */
    public function lockLatestEntry(int $organizationId, int $fundId): ?FundLedgerEntry
    {
        return FundLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('fund_id', $fundId)
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Generic append-only writer enforcing running balance invariants and GL linkage.
     *
     * @param array{
     *     organization_id: int,
     *     fund_id: int,
     *     fund_code?: string,
     *     fund_allocation_id: int,
     *     entry_date: string,
     *     event_type: FundLedgerEventType,
     *     source_type: string,
     *     source_id: int,
     *     journal_entry_id?: int|null,
     *     bank_account_id?: int|null,
     *     counterparty_id?: int|null,
     *     credit_amount?: string,
     *     debit_amount?: string,
     *     commitment_delta?: string,
     *     description: string,
     *     created_by?: int|null
     * } $payload
     */
    public function append(array $payload): FundLedgerEntry
    {
        return DB::transaction(function () use ($payload) {
            $orgId = (int) $payload['organization_id'];
            $fundId = (int) $payload['fund_id'];
            $eventType = $payload['event_type'];

            if (! $eventType instanceof FundLedgerEventType) {
                throw new InvalidArgumentException('event_type must be a valid FundLedgerEventType enum instance.');
            }

            $journalEntryId = $payload['journal_entry_id'] ?? null;
            if ($eventType->requiresJournalEntry() && $journalEntryId === null) {
                throw new InvalidArgumentException(
                    "Event subledger '{$eventType->value}' wajib memiliki journal_entry_id yang sah."
                );
            }

            $credit = Money::of($payload['credit_amount'] ?? '0.00')->getAmount();
            $debit = Money::of($payload['debit_amount'] ?? '0.00')->getAmount();
            $commitmentDelta = $this->normalizeSignedDecimal($payload['commitment_delta'] ?? '0.00');

            if (bccomp($credit, '0.00', 2) < 0 || bccomp($debit, '0.00', 2) < 0) {
                throw new InvalidArgumentException('Nilai credit_amount dan debit_amount tidak boleh negatif.');
            }

            if (bccomp($credit, '0.00', 2) > 0 && bccomp($debit, '0.00', 2) > 0) {
                throw new InvalidArgumentException('Satu baris fund_ledger_entries tidak boleh memiliki credit dan debit sekaligus.');
            }

            if (bccomp($credit, '0.00', 2) === 0 && bccomp($debit, '0.00', 2) === 0 && bccomp($commitmentDelta, '0.00', 2) === 0) {
                throw new InvalidArgumentException('Mutasi subledger tidak boleh kosong seluruhnya.');
            }

            $lastEntry = $this->lockLatestEntry($orgId, $fundId);

            $prevGl = $lastEntry ? (string) $lastEntry->running_gl_balance : '0.00';
            $prevAvail = $lastEntry ? (string) $lastEntry->running_available_balance : '0.00';

            $netGlDelta = bcsub($credit, $debit, 2);
            $newGl = bcadd($prevGl, $netGlDelta, 2);
            $newAvail = bcsub(bcadd($prevAvail, $netGlDelta, 2), $commitmentDelta, 2);

            if (bccomp($newGl, '0.00', 2) < 0 || bccomp($newAvail, '0.00', 2) < 0) {
                $fundCode = $payload['fund_code']
                    ?? (string) (Fund::withoutGlobalScopes()->where('id', $fundId)->value('code') ?? "FUND-{$fundId}");

                throw new NegativeFundBalanceException(
                    fundCode: $fundCode,
                    attemptedAmount: bccomp($debit, '0.00', 2) > 0 ? $debit : $commitmentDelta,
                    availableAmount: $prevAvail,
                    message: "Mutasi subledger '{$eventType->value}' menyebabkan saldo dana negatif (GL: {$newGl}, Available: {$newAvail})."
                );
            }

            $entry = FundLedgerEntry::create([
                'organization_id' => $orgId,
                'fund_id' => $fundId,
                'fund_allocation_id' => (int) $payload['fund_allocation_id'],
                'entry_date' => $payload['entry_date'],
                'event_type' => $eventType,
                'source_type' => $payload['source_type'],
                'source_id' => (int) $payload['source_id'],
                'journal_entry_id' => $journalEntryId,
                'bank_account_id' => $payload['bank_account_id'] ?? null,
                'counterparty_id' => $payload['counterparty_id'] ?? null,
                'credit_amount' => $credit,
                'debit_amount' => $debit,
                'commitment_delta' => $commitmentDelta,
                'running_gl_balance' => $newGl,
                'running_available_balance' => $newAvail,
                'description' => mb_substr(trim((string) $payload['description']), 0, 300),
                'created_by' => $payload['created_by'] ?? null,
                'created_at' => now(),
            ]);

            AuditService::log(
                action: 'FUND_SUBLEDGER_ENTRY_RECORDED',
                modelType: FundLedgerEntry::class,
                modelId: $entry->id,
                newValues: $entry->toArray(),
                notes: "Fund subledger {$eventType->value} (Cr: {$credit}, Dr: {$debit}, CmtDelta: {$commitmentDelta}) -> GL: {$newGl}, Avail: {$newAvail}",
                userId: $payload['created_by'] ?? null,
                organizationId: $orgId
            );

            return $entry;
        });
    }

    public function recordAllocationPosted(
        FundAllocation $allocation,
        int $journalEntryId,
        ?User $actor = null
    ): FundLedgerEntry {
        $entryDate = $allocation->allocation_date
            ? $allocation->allocation_date->format('Y-m-d')
            : now()->format('Y-m-d');

        return $this->append([
            'organization_id' => (int) $allocation->organization_id,
            'fund_id' => (int) $allocation->fund_id,
            'fund_allocation_id' => (int) $allocation->id,
            'entry_date' => $entryDate,
            'event_type' => FundLedgerEventType::ALLOCATION_POSTED,
            'source_type' => 'fund_allocation',
            'source_id' => (int) $allocation->id,
            'journal_entry_id' => $journalEntryId,
            'bank_account_id' => $allocation->bank_account_id,
            'credit_amount' => Money::of($allocation->allocated_amount)->getAmount(),
            'debit_amount' => '0.00',
            'commitment_delta' => '0.00',
            'description' => $allocation->description
                ?: "Alokasi dana {$allocation->allocation_number} ({$allocation->source_type})",
            'created_by' => $actor?->id,
        ]);
    }

    public function recordAllocationReversed(
        FundAllocation $allocation,
        int $reversalJournalEntryId,
        string $reversalDate,
        string $reason,
        User $actor
    ): FundLedgerEntry {
        return $this->append([
            'organization_id' => (int) $allocation->organization_id,
            'fund_id' => (int) $allocation->fund_id,
            'fund_allocation_id' => (int) $allocation->id,
            'entry_date' => $reversalDate,
            'event_type' => FundLedgerEventType::ALLOCATION_REVERSED,
            'source_type' => 'fund_allocation',
            'source_id' => (int) $allocation->id,
            'journal_entry_id' => $reversalJournalEntryId,
            'bank_account_id' => $allocation->bank_account_id,
            'credit_amount' => '0.00',
            'debit_amount' => Money::of($allocation->allocated_amount)->getAmount(),
            'commitment_delta' => '0.00',
            'description' => "Reversal alokasi {$allocation->allocation_number}: {$reason}",
            'created_by' => $actor->id,
        ]);
    }

    public function recordCommitmentActivated(FundCommitment $commitment, User $actor): FundLedgerEntry
    {
        $entryDate = $commitment->commitment_date
            ? $commitment->commitment_date->format('Y-m-d')
            : now()->format('Y-m-d');

        return $this->append([
            'organization_id' => (int) $commitment->organization_id,
            'fund_id' => (int) $commitment->fund_id,
            'fund_allocation_id' => (int) $commitment->fund_allocation_id,
            'entry_date' => $entryDate,
            'event_type' => FundLedgerEventType::COMMITMENT_ACTIVATED,
            'source_type' => 'fund_commitment',
            'source_id' => (int) $commitment->id,
            'journal_entry_id' => null,
            'counterparty_id' => $commitment->counterparty_id,
            'credit_amount' => '0.00',
            'debit_amount' => '0.00',
            'commitment_delta' => Money::of($commitment->committed_amount)->getAmount(),
            'description' => "Penguncian komitmen {$commitment->commitment_number}: {$commitment->description}",
            'created_by' => $actor->id,
        ]);
    }

    public function recordCommitmentReleased(
        FundCommitment $commitment,
        string $releasedAmount,
        string $reason,
        User $actor,
        ?string $releaseDate = null
    ): FundLedgerEntry {
        $amt = Money::of($releasedAmount)->getAmount();

        return $this->append([
            'organization_id' => (int) $commitment->organization_id,
            'fund_id' => (int) $commitment->fund_id,
            'fund_allocation_id' => (int) $commitment->fund_allocation_id,
            'entry_date' => $releaseDate ?? now()->format('Y-m-d'),
            'event_type' => FundLedgerEventType::COMMITMENT_RELEASED,
            'source_type' => 'fund_commitment',
            'source_id' => (int) $commitment->id,
            'journal_entry_id' => null,
            'counterparty_id' => $commitment->counterparty_id,
            'credit_amount' => '0.00',
            'debit_amount' => '0.00',
            'commitment_delta' => '-'.$amt,
            'description' => "Pelepasan komitmen {$commitment->commitment_number}: {$reason}",
            'created_by' => $actor->id,
        ]);
    }

    public function recordRealizationPosted(
        FundRealization $realization,
        int $journalEntryId,
        ?User $actor = null
    ): FundLedgerEntry {
        $amt = Money::of($realization->amount)->getAmount();
        $entryDate = $realization->realization_date
            ? $realization->realization_date->format('Y-m-d')
            : now()->format('Y-m-d');

        return $this->append([
            'organization_id' => (int) $realization->organization_id,
            'fund_id' => (int) $realization->fund_id,
            'fund_allocation_id' => (int) $realization->fund_allocation_id,
            'entry_date' => $entryDate,
            'event_type' => FundLedgerEventType::REALIZATION_POSTED,
            'source_type' => 'fund_realization',
            'source_id' => (int) $realization->id,
            'journal_entry_id' => $journalEntryId,
            'bank_account_id' => $realization->bank_account_id,
            'counterparty_id' => $realization->counterparty_id,
            'credit_amount' => '0.00',
            'debit_amount' => $amt,
            'commitment_delta' => $realization->from_committed ? '-'.$amt : '0.00',
            'description' => $realization->description
                ?: "Realisasi pencairan {$realization->realization_number}",
            'created_by' => $actor?->id,
        ]);
    }

    public function recordRealizationReversed(
        FundRealization $realization,
        int $reversalJournalEntryId,
        string $reversalDate,
        string $reason,
        User $actor,
        bool $restoreCommitment = false
    ): FundLedgerEntry {
        $amt = Money::of($realization->amount)->getAmount();

        return $this->append([
            'organization_id' => (int) $realization->organization_id,
            'fund_id' => (int) $realization->fund_id,
            'fund_allocation_id' => (int) $realization->fund_allocation_id,
            'entry_date' => $reversalDate,
            'event_type' => FundLedgerEventType::REALIZATION_REVERSED,
            'source_type' => 'fund_realization',
            'source_id' => (int) $realization->id,
            'journal_entry_id' => $reversalJournalEntryId,
            'bank_account_id' => $realization->bank_account_id,
            'counterparty_id' => $realization->counterparty_id,
            'credit_amount' => $amt,
            'debit_amount' => '0.00',
            'commitment_delta' => $restoreCommitment ? $amt : '0.00',
            'description' => "Reversal realisasi {$realization->realization_number}: {$reason}",
            'created_by' => $actor->id,
        ]);
    }

    public function recordReturnPosted(
        FundReturn $fundReturn,
        int $journalEntryId,
        User $actor
    ): FundLedgerEntry {
        $amt = Money::of($fundReturn->amount)->getAmount();
        $entryDate = $fundReturn->return_date
            ? $fundReturn->return_date->format('Y-m-d')
            : now()->format('Y-m-d');

        return $this->append([
            'organization_id' => (int) $fundReturn->organization_id,
            'fund_id' => (int) $fundReturn->fund_id,
            'fund_allocation_id' => (int) $fundReturn->fund_allocation_id,
            'entry_date' => $entryDate,
            'event_type' => FundLedgerEventType::RETURN_POSTED,
            'source_type' => 'fund_return',
            'source_id' => (int) $fundReturn->id,
            'journal_entry_id' => $journalEntryId,
            'bank_account_id' => $fundReturn->bank_account_id,
            'counterparty_id' => $fundReturn->counterparty_id,
            'credit_amount' => $amt,
            'debit_amount' => '0.00',
            'commitment_delta' => '0.00',
            'description' => "Pengembalian dana {$fundReturn->return_number}: {$fundReturn->reason}",
            'created_by' => $actor->id,
        ]);
    }

    public function recordReturnReversed(
        FundReturn $fundReturn,
        int $reversalJournalEntryId,
        string $reversalDate,
        string $reason,
        User $actor
    ): FundLedgerEntry {
        $amt = Money::of($fundReturn->amount)->getAmount();

        return $this->append([
            'organization_id' => (int) $fundReturn->organization_id,
            'fund_id' => (int) $fundReturn->fund_id,
            'fund_allocation_id' => (int) $fundReturn->fund_allocation_id,
            'entry_date' => $reversalDate,
            'event_type' => FundLedgerEventType::RETURN_REVERSED,
            'source_type' => 'fund_return',
            'source_id' => (int) $fundReturn->id,
            'journal_entry_id' => $reversalJournalEntryId,
            'bank_account_id' => $fundReturn->bank_account_id,
            'counterparty_id' => $fundReturn->counterparty_id,
            'credit_amount' => '0.00',
            'debit_amount' => $amt,
            'commitment_delta' => '0.00',
            'description' => "Reversal pengembalian {$fundReturn->return_number}: {$reason}",
            'created_by' => $actor->id,
        ]);
    }

    /**
     * Reconstructs exact point-in-time Fund balances from append-only fund_ledger_entries.
     *
     * @return array{
     *     fund_id: int,
     *     as_of_date: string,
     *     total_credits: string,
     *     total_debits: string,
     *     gl_balance: string,
     *     committed_balance: string,
     *     available_balance: string,
     *     entries_count: int
     * }
     */
    public function reconstructFundBalances(int $organizationId, int $fundId, ?string $asOfDate = null): array
    {
        $query = FundLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('fund_id', $fundId)
            ->orderBy('entry_date')
            ->orderBy('id');

        if ($asOfDate !== null) {
            $query->where('entry_date', '<=', $asOfDate);
        }

        $totalCredits = '0.00';
        $totalDebits = '0.00';
        $committedBalance = '0.00';
        $count = 0;

        foreach ($query->cursor() as $entry) {
            $totalCredits = bcadd($totalCredits, (string) $entry->credit_amount, 2);
            $totalDebits = bcadd($totalDebits, (string) $entry->debit_amount, 2);
            $committedBalance = bcadd($committedBalance, (string) $entry->commitment_delta, 2);
            $count++;
        }

        $glBalance = bcsub($totalCredits, $totalDebits, 2);
        $availableBalance = bcsub($glBalance, $committedBalance, 2);

        return [
            'fund_id' => $fundId,
            'as_of_date' => $asOfDate ?? now()->format('Y-m-d'),
            'total_credits' => $totalCredits,
            'total_debits' => $totalDebits,
            'gl_balance' => $glBalance,
            'committed_balance' => $committedBalance,
            'available_balance' => $availableBalance,
            'entries_count' => $count,
        ];
    }

    /**
     * @return Collection<int, FundLedgerEntry>
     */
    public function getFundLedger(
        int $organizationId,
        int $fundId,
        ?string $fromDate = null,
        ?string $toDate = null
    ): Collection {
        $query = FundLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('fund_id', $fundId)
            ->with(['journalEntry:id,entry_number,entry_date,status', 'bankAccount:id,bank_name,account_number,account_name', 'counterparty:id,code,name'])
            ->orderBy('entry_date')
            ->orderBy('id');

        if ($fromDate !== null) {
            $query->where('entry_date', '>=', $fromDate);
        }

        if ($toDate !== null) {
            $query->where('entry_date', '<=', $toDate);
        }

        return $query->get();
    }

    private function normalizeSignedDecimal(string $value): string
    {
        $trimmed = trim($value);
        if (! preg_match('/^-?\d+(\.\d{1,2})?$/', $trimmed)) {
            throw new InvalidArgumentException("Nilai desimal tidak valid: '{$value}'.");
        }

        return bcadd($trimmed, '0.00', 2);
    }
}
