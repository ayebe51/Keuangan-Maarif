<?php

namespace App\Domain\Fund\Services;

use App\Domain\Bank\Models\BankAccount;
use App\Domain\Fund\Enums\FundLedgerEventType;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundLedgerEntry;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;

/**
 * Dimensional Fund Position Projection Engine (Subphase P9.7 — Rincian Kas Riil Readiness).
 *
 * Reconstructs exact point-in-time Fund × BankAccount × Program positions from the append-only
 * immutable fund_ledger_entries subledger using pure BCMath with ZERO floating-point casts.
 *
 * Mathematical Tie-Out Guarantee:
 * SUM(by_fund.gl_carrying_balance) === SUM(by_bank_account.net_fund_balance)
 * === SUM(fund_x_bank_matrix.net_balance) === totals.gl_carrying_balance.
 */
class FundPositionService
{
    /**
     * Generates a dimensional fund position summary as of an optional historical date.
     *
     * @param array{
     *     as_of_date?: string|null,
     *     fund_id?: int|null,
     *     bank_account_id?: int|null,
     *     program_id?: int|null,
     *     fund_type?: string|null
     * } $filters
     * @return array<string, mixed>
     */
    public function getPosition(int $organizationId, array $filters = []): array
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk laporan posisi dana organisasi #{$organizationId}."
            );
        }

        $asOfDate = $filters['as_of_date'] ?? null;
        $fundIdFilter = isset($filters['fund_id']) ? (int) $filters['fund_id'] : null;
        $bankAccountIdFilter = isset($filters['bank_account_id']) ? (int) $filters['bank_account_id'] : null;
        $programIdFilter = isset($filters['program_id']) ? (int) $filters['program_id'] : null;
        $fundTypeFilter = $filters['fund_type'] ?? null;

        // 1. Load matching Fund Master records
        $fundsQuery = Fund::withoutGlobalScopes()
            ->with(['account', 'program'])
            ->where('organization_id', $organizationId)
            ->orderBy('code');

        if ($fundIdFilter !== null) {
            $fundsQuery->where('id', $fundIdFilter);
        }
        if ($programIdFilter !== null) {
            $fundsQuery->where('program_id', $programIdFilter);
        }
        if ($fundTypeFilter !== null && $fundTypeFilter !== '') {
            $fundsQuery->where('fund_type', $fundTypeFilter);
        }

        $funds = $fundsQuery->get()->keyBy('id');
        $fundIds = $funds->keys()->map(fn ($id) => (int) $id)->all();

        $bankAccounts = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        // 2. Query append-only fund_ledger_entries
        $entries = collect();
        if (! empty($fundIds)) {
            $fleQuery = FundLedgerEntry::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereIn('fund_id', $fundIds)
                ->orderBy('entry_date')
                ->orderBy('id');

            if ($asOfDate !== null) {
                $fleQuery->where('entry_date', '<=', $asOfDate);
            }
            if ($bankAccountIdFilter !== null) {
                $fleQuery->where('bank_account_id', $bankAccountIdFilter);
            }

            $entries = $fleQuery->get();
        }

        // Accumulators
        $fundBuckets = [];
        foreach ($funds as $fund) {
            $fid = (int) $fund->id;
            $fundBuckets[$fid] = [
                'fund_id' => $fid,
                'fund_code' => $fund->code,
                'fund_name' => $fund->name,
                'fund_type' => $fund->fund_type,
                'status' => $fund->status,
                'control_account_id' => $fund->account_id ? (int) $fund->account_id : null,
                'control_account_code' => $fund->account?->code,
                'program_id' => $fund->program_id ? (int) $fund->program_id : null,
                'program_code' => $fund->program?->code,
                'program_name' => $fund->program?->name,
                'academic_year' => $fund->academic_year,
                'legacy_code' => $fund->legacy_code,
                'allocated' => '0.00',
                'committed' => '0.00',
                'disbursed' => '0.00',
                'returned' => '0.00',
                'net_realized' => '0.00',
                'gl_carrying_balance' => '0.00',
                'available_balance' => '0.00',
            ];
        }

        $bankBuckets = [];
        $matrixBuckets = [];
        $programBuckets = [];

        foreach ($entries as $entry) {
            $fid = (int) $entry->fund_id;
            if (! isset($fundBuckets[$fid])) {
                continue;
            }

            $credit = (string) $entry->credit_amount;
            $debit = (string) $entry->debit_amount;
            $commitDelta = (string) $entry->commitment_delta;
            $netDelta = bcsub($credit, $debit, 2);
            $eventType = $entry->event_type;

            // Classify event into allocated / disbursed / returned components
            if ($eventType === FundLedgerEventType::ALLOCATION_POSTED) {
                $fundBuckets[$fid]['allocated'] = bcadd($fundBuckets[$fid]['allocated'], $credit, 2);
            } elseif ($eventType === FundLedgerEventType::ALLOCATION_REVERSED || $eventType === FundLedgerEventType::CLOSURE_REALLOCATED) {
                $fundBuckets[$fid]['allocated'] = bcsub($fundBuckets[$fid]['allocated'], $debit, 2);
            } elseif ($eventType === FundLedgerEventType::REALIZATION_POSTED) {
                $fundBuckets[$fid]['disbursed'] = bcadd($fundBuckets[$fid]['disbursed'], $debit, 2);
            } elseif ($eventType === FundLedgerEventType::REALIZATION_REVERSED) {
                $fundBuckets[$fid]['disbursed'] = bcsub($fundBuckets[$fid]['disbursed'], $credit, 2);
            } elseif ($eventType === FundLedgerEventType::RETURN_POSTED) {
                $fundBuckets[$fid]['returned'] = bcadd($fundBuckets[$fid]['returned'], $credit, 2);
            } elseif ($eventType === FundLedgerEventType::RETURN_REVERSED) {
                $fundBuckets[$fid]['returned'] = bcsub($fundBuckets[$fid]['returned'], $debit, 2);
            }

            $fundBuckets[$fid]['committed'] = bcadd($fundBuckets[$fid]['committed'], $commitDelta, 2);
            $fundBuckets[$fid]['gl_carrying_balance'] = bcadd($fundBuckets[$fid]['gl_carrying_balance'], $netDelta, 2);

            // Bank Account dimensional bucket (only for GL-affecting cash/fund movements)
            if (bccomp($credit, '0.00', 2) > 0 || bccomp($debit, '0.00', 2) > 0) {
                $bankKey = $entry->bank_account_id !== null ? (string) ((int) $entry->bank_account_id) : 'unbanked';
                $bankModel = $entry->bank_account_id !== null ? $bankAccounts->get((int) $entry->bank_account_id) : null;

                if (! isset($bankBuckets[$bankKey])) {
                    $bankBuckets[$bankKey] = [
                        'bank_account_id' => $entry->bank_account_id !== null ? (int) $entry->bank_account_id : null,
                        'bank_name' => $bankModel?->bank_name ?? 'Internal Earmark / Non-Bank',
                        'account_number' => $bankModel?->account_number,
                        'account_name' => $bankModel?->account_name ?? 'Alokasi Non-Rekening Bank',
                        'total_inflow' => '0.00',
                        'total_outflow' => '0.00',
                        'net_fund_balance' => '0.00',
                        '_fund_ids' => [],
                    ];
                }

                $bankBuckets[$bankKey]['total_inflow'] = bcadd($bankBuckets[$bankKey]['total_inflow'], $credit, 2);
                $bankBuckets[$bankKey]['total_outflow'] = bcadd($bankBuckets[$bankKey]['total_outflow'], $debit, 2);
                $bankBuckets[$bankKey]['net_fund_balance'] = bcadd($bankBuckets[$bankKey]['net_fund_balance'], $netDelta, 2);
                $bankBuckets[$bankKey]['_fund_ids'][$fid] = true;

                // Fund × Bank Matrix bucket (Rincian Kas Riil core cell)
                $matrixKey = "{$fid}:{$bankKey}";
                if (! isset($matrixBuckets[$matrixKey])) {
                    $matrixBuckets[$matrixKey] = [
                        'fund_id' => $fid,
                        'fund_code' => $fundBuckets[$fid]['fund_code'],
                        'fund_name' => $fundBuckets[$fid]['fund_name'],
                        'bank_account_id' => $entry->bank_account_id !== null ? (int) $entry->bank_account_id : null,
                        'bank_name' => $bankBuckets[$bankKey]['bank_name'],
                        'account_number' => $bankBuckets[$bankKey]['account_number'],
                        'inflow' => '0.00',
                        'outflow' => '0.00',
                        'net_balance' => '0.00',
                    ];
                }

                $matrixBuckets[$matrixKey]['inflow'] = bcadd($matrixBuckets[$matrixKey]['inflow'], $credit, 2);
                $matrixBuckets[$matrixKey]['outflow'] = bcadd($matrixBuckets[$matrixKey]['outflow'], $debit, 2);
                $matrixBuckets[$matrixKey]['net_balance'] = bcadd($matrixBuckets[$matrixKey]['net_balance'], $netDelta, 2);
            }
        }

        // Finalize Fund metrics, Program rollup, and Grand Totals
        $totals = [
            'allocated' => '0.00',
            'committed' => '0.00',
            'disbursed' => '0.00',
            'returned' => '0.00',
            'net_realized' => '0.00',
            'gl_carrying_balance' => '0.00',
            'available_balance' => '0.00',
        ];

        $byFund = [];
        foreach ($fundBuckets as $bucket) {
            $bucket['net_realized'] = bcsub($bucket['disbursed'], $bucket['returned'], 2);
            $bucket['available_balance'] = bcsub($bucket['gl_carrying_balance'], $bucket['committed'], 2);

            $totals['allocated'] = bcadd($totals['allocated'], $bucket['allocated'], 2);
            $totals['committed'] = bcadd($totals['committed'], $bucket['committed'], 2);
            $totals['disbursed'] = bcadd($totals['disbursed'], $bucket['disbursed'], 2);
            $totals['returned'] = bcadd($totals['returned'], $bucket['returned'], 2);
            $totals['net_realized'] = bcadd($totals['net_realized'], $bucket['net_realized'], 2);
            $totals['gl_carrying_balance'] = bcadd($totals['gl_carrying_balance'], $bucket['gl_carrying_balance'], 2);
            $totals['available_balance'] = bcadd($totals['available_balance'], $bucket['available_balance'], 2);

            $byFund[] = $bucket;

            // Program dimension rollup
            $progKey = $bucket['program_id'] !== null ? (string) $bucket['program_id'] : 'unassigned';
            if (! isset($programBuckets[$progKey])) {
                $programBuckets[$progKey] = [
                    'program_id' => $bucket['program_id'],
                    'program_code' => $bucket['program_code'],
                    'program_name' => $bucket['program_name'] ?? 'Tanpa Program Khusus',
                    'funds_count' => 0,
                    'allocated' => '0.00',
                    'committed' => '0.00',
                    'net_realized' => '0.00',
                    'gl_carrying_balance' => '0.00',
                    'available_balance' => '0.00',
                ];
            }
            $programBuckets[$progKey]['funds_count']++;
            $programBuckets[$progKey]['allocated'] = bcadd($programBuckets[$progKey]['allocated'], $bucket['allocated'], 2);
            $programBuckets[$progKey]['committed'] = bcadd($programBuckets[$progKey]['committed'], $bucket['committed'], 2);
            $programBuckets[$progKey]['net_realized'] = bcadd($programBuckets[$progKey]['net_realized'], $bucket['net_realized'], 2);
            $programBuckets[$progKey]['gl_carrying_balance'] = bcadd($programBuckets[$progKey]['gl_carrying_balance'], $bucket['gl_carrying_balance'], 2);
            $programBuckets[$progKey]['available_balance'] = bcadd($programBuckets[$progKey]['available_balance'], $bucket['available_balance'], 2);
        }

        $byBankAccount = [];
        foreach ($bankBuckets as $b) {
            $b['funds_count'] = count($b['_fund_ids']);
            unset($b['_fund_ids']);
            $byBankAccount[] = $b;
        }

        return [
            'organization_id' => $organizationId,
            'as_of_date' => $asOfDate ?? now()->format('Y-m-d'),
            'filters' => [
                'fund_id' => $fundIdFilter,
                'bank_account_id' => $bankAccountIdFilter,
                'program_id' => $programIdFilter,
                'fund_type' => $fundTypeFilter,
            ],
            'totals' => $totals,
            'by_fund' => $byFund,
            'by_bank_account' => $byBankAccount,
            'by_program' => array_values($programBuckets),
            'fund_x_bank_matrix' => array_values($matrixBuckets),
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
