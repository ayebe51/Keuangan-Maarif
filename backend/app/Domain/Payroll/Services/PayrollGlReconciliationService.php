<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\PayrollDisbursementStatus;
use App\Domain\Payroll\Enums\PayrollRunStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles the Payroll Payable Subledger (Account 2300 - Utang Honor & Gaji Staff)
 * against posted GL balances and detects any unattributed manual journal entries.
 */
class PayrollGlReconciliationService
{
    /**
     * @return array{
     *     organization_id: int,
     *     as_of_date: string,
     *     account_code: string,
     *     subledger_accrued_payable: string,
     *     subledger_disbursed: string,
     *     subledger_outstanding_balance: string,
     *     gl_2300_balance: string,
     *     discrepancy: string,
     *     is_balanced: bool,
     *     exceptions: list<array<string, mixed>>
     * }
     */
    public function reconcile(int $organizationId, string $asOfDate, ?User $actor = null): array
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Rekonsiliasi Subledger Honor lintas organisasi ditolak.');
        }
        if ($actor !== null && (int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException('Aktor rekonsiliasi lintas organisasi ditolak.');
        }

        $accruedRaw = DB::table('payroll_runs')
            ->where('organization_id', $organizationId)
            ->whereIn('status', [
                PayrollRunStatus::APPROVED->value,
                PayrollRunStatus::PARTIALLY_DISBURSED->value,
                PayrollRunStatus::DISBURSED->value,
            ])
            ->where('accrual_date', '<=', $asOfDate)
            ->sum('total_net_payable');

        $disbursedRaw = DB::table('payroll_disbursements')
            ->where('organization_id', $organizationId)
            ->where('status', PayrollDisbursementStatus::POSTED->value)
            ->where('disbursement_date', '<=', $asOfDate)
            ->sum('total_amount');

        $subledgerAccrued = bcadd((string) ($accruedRaw ?? '0'), '0.00', 2);
        $subledgerDisbursed = bcadd((string) ($disbursedRaw ?? '0'), '0.00', 2);
        $subledgerBalance = bcsub($subledgerAccrued, $subledgerDisbursed, 2);

        $acc2300 = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', '2300')
            ->first();

        $glBalance = '0.00';
        $exceptions = [];

        if ($acc2300) {
            $glRow = DB::table('journal_lines as jl')
                ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
                ->where('jl.organization_id', $organizationId)
                ->where('je.organization_id', $organizationId)
                ->where('jl.account_id', $acc2300->id)
                ->whereIn('je.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
                ->where('je.entry_date', '<=', $asOfDate)
                ->selectRaw('COALESCE(SUM(jl.credit), 0) AS total_credit, COALESCE(SUM(jl.debit), 0) AS total_debit')
                ->first();

            $glCredit = bcadd((string) ($glRow->total_credit ?? '0'), '0.00', 2);
            $glDebit = bcadd((string) ($glRow->total_debit ?? '0'), '0.00', 2);
            $glBalance = bcsub($glCredit, $glDebit, 2);

            // Detect unattributed postings directly touching 2300 outside payroll_run / payroll_disbursement / reversal
            $unattributed = DB::table('journal_lines as jl')
                ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
                ->leftJoin('journal_entry_sources as jes', function ($join) use ($organizationId) {
                    $join->on('jes.journal_entry_id', '=', 'je.id')
                        ->where('jes.organization_id', '=', $organizationId);
                })
                ->where('jl.organization_id', $organizationId)
                ->where('je.organization_id', $organizationId)
                ->where('jl.account_id', $acc2300->id)
                ->whereIn('je.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
                ->where('je.entry_date', '<=', $asOfDate)
                ->whereNotIn('je.entry_type', [JournalEntry::TYPE_OPENING_BALANCE, JournalEntry::TYPE_REVERSAL])
                ->where(function ($q) {
                    $q->whereNull('jes.id')
                        ->orWhereNotIn('jes.source_type', [
                            JournalEntrySource::TYPE_PAYROLL_RUN,
                            JournalEntrySource::TYPE_PAYROLL_DISBURSEMENT,
                            'reversal',
                        ]);
                })
                ->select('je.id', 'je.entry_number')
                ->distinct()
                ->get();

            foreach ($unattributed as $badEntry) {
                $exceptions[] = [
                    'code' => 'UNATTRIBUTED_PAYROLL_GL_POSTING',
                    'message' => "Jurnal {$badEntry->entry_number} memposting langsung ke akun kontrol 2300 di luar modul Honor Staff.",
                    'journal_entry_id' => (int) $badEntry->id,
                ];
            }
        }

        $discrepancy = bcsub($subledgerBalance, $glBalance, 2);
        if (bccomp($discrepancy, '0.00', 2) !== 0) {
            $exceptions[] = [
                'code' => 'PAYROLL_SUBLEDGER_GL_2300_VARIANCE',
                'message' => "Selisih antara Subledger Utang Honor ({$subledgerBalance}) dan GL Akun 2300 ({$glBalance}) sebesar {$discrepancy}.",
                'subledger_balance' => $subledgerBalance,
                'gl_balance' => $glBalance,
                'discrepancy' => $discrepancy,
            ];
        }

        return [
            'organization_id' => $organizationId,
            'as_of_date' => $asOfDate,
            'account_code' => '2300',
            'subledger_accrued_payable' => $subledgerAccrued,
            'subledger_disbursed' => $subledgerDisbursed,
            'subledger_outstanding_balance' => $subledgerBalance,
            'gl_2300_balance' => $glBalance,
            'discrepancy' => $discrepancy,
            'is_balanced' => bccomp($discrepancy, '0.00', 2) === 0 && empty($exceptions),
            'exceptions' => $exceptions,
        ];
    }
}
