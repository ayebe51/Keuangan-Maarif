<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Receivable\Enums\ReceivableLedgerEntryType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class ReceivableSubledgerService
{
    /**
     * Acquires a row-level lock on the latest subledger entry for a counterparty (Canonical Lock Order Level 5)
     * before acquiring fiscal period locks (Level 6) to guarantee deadlock-free lock ordering.
     */
    public function lockLatestEntry(int $organizationId, int $counterpartyId): void
    {
        ReceivableLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('counterparty_id', $counterpartyId)
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Appends an INVOICE_ISSUED entry to the receivable subledger.
     * Guaranteed immutable and append-only.
     */
    public function recordInvoiceIssuance(Receivable $invoice, ?int $journalEntryId, User $actor): ReceivableLedgerEntry
    {
        return DB::transaction(function () use ($invoice, $journalEntryId, $actor) {
            $orgId = $invoice->organization_id;
            $counterpartyId = $invoice->counterparty_id;

            // Fetch previous running balance with row lock
            $lastEntry = ReceivableLedgerEntry::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('counterparty_id', $counterpartyId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $prevBalance = $lastEntry ? (string) $lastEntry->running_balance : '0.00';
            $debit = (string) $invoice->original_amount;
            $newBalance = bcadd($prevBalance, $debit, 2);

            $entry = ReceivableLedgerEntry::create([
                'organization_id' => $orgId,
                'receivable_id' => $invoice->id,
                'counterparty_id' => $counterpartyId,
                'entry_date' => $invoice->issue_date->format('Y-m-d'),
                'entry_type' => ReceivableLedgerEntryType::INVOICE_ISSUED,
                'debit_amount' => $debit,
                'credit_amount' => '0.00',
                'running_balance' => $newBalance,
                'reference_type' => 'receivables',
                'reference_id' => $invoice->id,
                'journal_entry_id' => $journalEntryId,
                'notes' => "Penerbitan tagihan {$invoice->receivable_number}",
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            AuditService::log(
                action: 'RECEIVABLE_SUBLEDGER_ENTRY_RECORDED',
                modelType: ReceivableLedgerEntry::class,
                modelId: $entry->id,
                newValues: $entry->toArray(),
                notes: "Mutasi subledger DEBET Rp {$debit} dicatat untuk invoice #{$invoice->id}. Saldo berjalan: Rp {$newBalance}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $entry;
        });
    }

    /**
     * Appends a CANCELLATION entry to the receivable subledger when an issued invoice is cancelled.
     */
    public function recordCancellation(Receivable $invoice, string $reason, ?int $journalEntryId, User $actor, ?string $cancellationDate = null): ?ReceivableLedgerEntry
    {
        return DB::transaction(function () use ($invoice, $reason, $journalEntryId, $actor, $cancellationDate) {
            $orgId = $invoice->organization_id;
            $counterpartyId = $invoice->counterparty_id;

            // Only append subledger entry if the invoice was previously issued and has a positive outstanding amount
            $credit = (string) $invoice->outstanding_amount;
            if (bccomp($credit, '0.00', 2) <= 0) {
                return null;
            }

            $lastEntry = ReceivableLedgerEntry::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('counterparty_id', $counterpartyId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $prevBalance = $lastEntry ? (string) $lastEntry->running_balance : '0.00';
            $newBalance = bcsub($prevBalance, $credit, 2);
            if (bccomp($newBalance, '0.00', 2) < 0) {
                $newBalance = '0.00';
            }

            $entry = ReceivableLedgerEntry::create([
                'organization_id' => $orgId,
                'receivable_id' => $invoice->id,
                'counterparty_id' => $counterpartyId,
                'entry_date' => $cancellationDate ?? now()->format('Y-m-d'),
                'entry_type' => ReceivableLedgerEntryType::CANCELLATION,
                'debit_amount' => '0.00',
                'credit_amount' => $credit,
                'running_balance' => $newBalance,
                'reference_type' => 'receivables',
                'reference_id' => $invoice->id,
                'journal_entry_id' => $journalEntryId,
                'notes' => "Pembatalan tagihan {$invoice->receivable_number}: {$reason}",
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            AuditService::log(
                action: 'RECEIVABLE_SUBLEDGER_CANCELLATION_RECORDED',
                modelType: ReceivableLedgerEntry::class,
                modelId: $entry->id,
                newValues: $entry->toArray(),
                notes: "Mutasi subledger KREDIT (Pembatalan) Rp {$credit} dicatat untuk invoice #{$invoice->id}. Saldo berjalan: Rp {$newBalance}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $entry;
        });
    }

    /**
     * Appends a PAYMENT_ALLOCATED credit entry to the receivable subledger.
     */
    public function recordPaymentAllocation(
        Receivable $invoice,
        string $amount,
        string $allocationDate,
        string $referenceNumber,
        ?int $journalEntryId,
        ?User $actor,
        ?string $notes = null,
        ?int $allocationId = null
    ): ReceivableLedgerEntry {
        return DB::transaction(function () use (
            $invoice,
            $amount,
            $allocationDate,
            $referenceNumber,
            $journalEntryId,
            $actor,
            $notes,
            $allocationId
        ) {
            $orgId = $invoice->organization_id;
            $counterpartyId = $invoice->counterparty_id;

            $lastEntry = ReceivableLedgerEntry::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('counterparty_id', $counterpartyId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $prevBalance = $lastEntry ? (string) $lastEntry->running_balance : '0.00';
            $credit = Money::of($amount)->getAmount();
            $newBalance = bcsub($prevBalance, $credit, 2);
            if (bccomp($newBalance, '0.00', 2) < 0) {
                $newBalance = '0.00';
            }

            $entry = ReceivableLedgerEntry::create([
                'organization_id' => $orgId,
                'receivable_id' => $invoice->id,
                'counterparty_id' => $counterpartyId,
                'entry_date' => $allocationDate,
                'entry_type' => ReceivableLedgerEntryType::PAYMENT_ALLOCATED,
                'debit_amount' => '0.00',
                'credit_amount' => $credit,
                'running_balance' => $newBalance,
                'reference_type' => 'receivable_allocations',
                'reference_id' => $allocationId ?? $invoice->id,
                'journal_entry_id' => $journalEntryId,
                'notes' => $notes ?? "Alokasi pembayaran {$referenceNumber} untuk tagihan {$invoice->receivable_number}",
                'created_by' => $actor?->id,
                'created_at' => now(),
            ]);

            if ($actor) {
                AuditService::log(
                    action: 'RECEIVABLE_SUBLEDGER_PAYMENT_ALLOCATED',
                    modelType: ReceivableLedgerEntry::class,
                    modelId: $entry->id,
                    newValues: $entry->toArray(),
                    notes: "Mutasi subledger KREDIT (Pelunasan) Rp {$credit} dicatat untuk invoice #{$invoice->id}. Saldo berjalan: Rp {$newBalance}",
                    userId: $actor->id,
                    organizationId: $orgId
                );
            } else {
                AuditService::logSystem(
                    action: 'RECEIVABLE_SUBLEDGER_PAYMENT_ALLOCATED',
                    modelType: ReceivableLedgerEntry::class,
                    modelId: $entry->id,
                    newValues: $entry->toArray(),
                    notes: "Mutasi subledger KREDIT otomatis (Pelunasan) Rp {$credit} dicatat untuk invoice #{$invoice->id}. Saldo berjalan: Rp {$newBalance}",
                    organizationId: $orgId
                );
            }

            return $entry;
        });
    }

    /**
     * Appends a REVERSAL debit entry to the receivable subledger when a payment allocation is reversed.
     */
    public function recordAllocationReversal(
        Receivable $invoice,
        string $amount,
        string $referenceNumber,
        ?int $journalEntryId,
        User $actor,
        ?string $notes = null,
        ?int $allocationId = null,
        ?string $reversalDate = null
    ): ReceivableLedgerEntry {
        return DB::transaction(function () use (
            $invoice,
            $amount,
            $referenceNumber,
            $journalEntryId,
            $actor,
            $notes,
            $allocationId,
            $reversalDate
        ) {
            $orgId = $invoice->organization_id;
            $counterpartyId = $invoice->counterparty_id;

            $lastEntry = ReceivableLedgerEntry::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('counterparty_id', $counterpartyId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $prevBalance = $lastEntry ? (string) $lastEntry->running_balance : '0.00';
            $debit = Money::of($amount)->getAmount();
            $newBalance = bcadd($prevBalance, $debit, 2);

            $entry = ReceivableLedgerEntry::create([
                'organization_id' => $orgId,
                'receivable_id' => $invoice->id,
                'counterparty_id' => $counterpartyId,
                'entry_date' => $reversalDate ?? now()->format('Y-m-d'),
                'entry_type' => ReceivableLedgerEntryType::REVERSAL,
                'debit_amount' => $debit,
                'credit_amount' => '0.00',
                'running_balance' => $newBalance,
                'reference_type' => 'receivable_allocations',
                'reference_id' => $allocationId ?? $invoice->id,
                'journal_entry_id' => $journalEntryId,
                'notes' => $notes ?? "Pembalikan alokasi pembayaran {$referenceNumber} untuk tagihan {$invoice->receivable_number}",
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            AuditService::log(
                action: 'RECEIVABLE_SUBLEDGER_ALLOCATION_REVERSED',
                modelType: ReceivableLedgerEntry::class,
                modelId: $entry->id,
                newValues: $entry->toArray(),
                notes: "Mutasi subledger DEBET (Pembalikan Alokasi) Rp {$debit} dicatat untuk invoice #{$invoice->id}. Saldo berjalan: Rp {$newBalance}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $entry;
        });
    }

    /**
     * Appends an authorized WAIVER credit entry to the receivable subledger.
     * Guaranteed immutable and append-only.
     */
    public function recordWaiver(
        Receivable $invoice,
        string $amount,
        string $waiverDate,
        string $waiverNumber,
        string $legalBasisDocument,
        ?int $journalEntryId,
        User $actor,
        int $waiverId
    ): ReceivableLedgerEntry {
        return DB::transaction(function () use (
            $invoice,
            $amount,
            $waiverDate,
            $waiverNumber,
            $legalBasisDocument,
            $journalEntryId,
            $actor,
            $waiverId
        ) {
            $orgId = $invoice->organization_id;
            $counterpartyId = $invoice->counterparty_id;

            $lastEntry = ReceivableLedgerEntry::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('counterparty_id', $counterpartyId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $prevBalance = $lastEntry ? (string) $lastEntry->running_balance : '0.00';
            $credit = Money::of($amount)->getAmount();
            $newBalance = bcsub($prevBalance, $credit, 2);
            if (bccomp($newBalance, '0.00', 2) < 0) {
                $newBalance = '0.00';
            }

            $entry = ReceivableLedgerEntry::create([
                'organization_id' => $orgId,
                'receivable_id' => $invoice->id,
                'counterparty_id' => $counterpartyId,
                'entry_date' => $waiverDate,
                'entry_type' => ReceivableLedgerEntryType::WAIVER,
                'debit_amount' => '0.00',
                'credit_amount' => $credit,
                'running_balance' => $newBalance,
                'reference_type' => 'receivable_waivers',
                'reference_id' => $waiverId,
                'journal_entry_id' => $journalEntryId,
                'notes' => "Pembebasan piutang {$waiverNumber} (SK: {$legalBasisDocument}) untuk tagihan {$invoice->receivable_number}",
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            AuditService::log(
                action: 'RECEIVABLE_SUBLEDGER_WAIVER_RECORDED',
                modelType: ReceivableLedgerEntry::class,
                modelId: $entry->id,
                newValues: $entry->toArray(),
                notes: "Mutasi subledger KREDIT (Pembebasan Piutang) Rp {$credit} dicatat untuk invoice #{$invoice->id} ({$waiverNumber}). Saldo berjalan: Rp {$newBalance}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $entry;
        });
    }

    /**
     * Gets current or historical running balance of a counterparty.
     */
    public function getRunningBalance(int $organizationId, int $counterpartyId, ?string $asOfDate = null): string
    {
        $query = ReceivableLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('counterparty_id', $counterpartyId);

        if ($asOfDate !== null) {
            $query->where('entry_date', '<=', $asOfDate);
        }

        $latest = $query->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->first();

        return $latest ? (string) $latest->running_balance : '0.00';
    }

    /**
     * Retrieves subledger history for a counterparty.
     */
    public function getHistory(
        int $organizationId,
        int $counterpartyId,
        ?string $startDate = null,
        ?string $endDate = null
    ): Collection {
        $query = ReceivableLedgerEntry::withoutGlobalScopes()
            ->with(['receivable', 'journalEntry', 'creator'])
            ->where('organization_id', $organizationId)
            ->where('counterparty_id', $counterpartyId);

        if ($startDate !== null) {
            $query->where('entry_date', '>=', $startDate);
        }

        if ($endDate !== null) {
            $query->where('entry_date', '<=', $endDate);
        }

        return $query->orderBy('entry_date')->orderBy('id')->get();
    }

    /**
     * Reconstructs outstanding balance from ledger entries, optionally as of a historical date.
     */
    public function reconstructOutstandingBalance(Receivable $invoice, ?string $asOfDate = null): string
    {
        $query = ReceivableLedgerEntry::withoutGlobalScopes()
            ->where('organization_id', (int) $invoice->organization_id)
            ->where('receivable_id', $invoice->id)
            ->orderBy('entry_date')
            ->orderBy('id');

        if ($asOfDate !== null) {
            $query->where('entry_date', '<=', $asOfDate);
        }

        $entries = $query->get();

        $debits = '0.00';
        $credits = '0.00';

        foreach ($entries as $entry) {
            $debits = bcadd($debits, (string) $entry->debit_amount, 2);
            $credits = bcadd($credits, (string) $entry->credit_amount, 2);
        }

        $calculated = bcsub($debits, $credits, 2);

        return bccomp($calculated, '0.00', 2) < 0 ? '0.00' : $calculated;
    }
}
