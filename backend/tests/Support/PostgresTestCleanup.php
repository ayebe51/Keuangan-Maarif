<?php

namespace Tests\Support;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

class PostgresTestCleanup
{
    /**
     * Immutability triggers registered on ledger and audit tables.
     *
     * @var array<string, string>
     */
    private const IMMUTABILITY_TRIGGERS = [
        'fund_ledger_entries' => 'trg_fund_ledger_entries_immutable',
        'reconciliation_events' => 'trg_reconciliation_events_immutable',
        'reconciliation_items' => 'trg_reconciliation_items_lock_on_completed',
        'journal_entries' => 'trg_journal_entries_immutable',
        'journal_lines' => 'trg_journal_lines_immutable',
        'audit_logs' => 'trg_audit_logs_immutable',
        'receivable_ledger_entries' => 'trg_receivable_ledger_entries_immutable',
        'credit_balance_ledger_entries' => 'trg_credit_balance_ledger_entries_immutable',
        'school_student_enrollments' => 'trg_school_student_enrollments_locked_immutable',
        'tuition_billing_batches' => 'trg_tuition_billing_batches_issued_immutable',
        'tuition_billing_batch_items' => 'trg_tuition_billing_batch_items_issued_immutable',
        'attendance_records' => 'trg_attendance_records_locked_immutable',
        'payroll_runs' => 'trg_payroll_runs_approved_immutable',
        'payroll_disbursements' => 'trg_payroll_disbursements_posted_immutable',
        'attendance_scan_events' => 'trg_attendance_scan_events_immutable',
    ];

    /**
     * Temporarily disables database immutability triggers ONLY inside the dedicated
     * PostgreSQL test database so tearDown() can purge temporary test organizations,
     * and unconditionally re-enables every trigger in a finally block.
     */
    public static function withoutImmutabilityTriggers(ConnectionInterface $conn, callable $callback): mixed
    {
        $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
        $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');

        if ($currentDb !== $expectedDb) {
            throw new RuntimeException(
                "Safety guard: refusing to disable immutability triggers on '{$currentDb}' (expected '{$expectedDb}')."
            );
        }

        $triggerNames = array_values(self::IMMUTABILITY_TRIGGERS);
        $placeholders = implode(', ', array_fill(0, count($triggerNames), '?'));

        $existing = $conn->select(
            "SELECT c.relname AS tbl, t.tgname AS trg
             FROM pg_trigger t
             JOIN pg_class c ON c.oid = t.tgrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public'
               AND NOT t.tgisinternal
               AND t.tgname IN ({$placeholders})",
            $triggerNames
        );

        foreach ($existing as $row) {
            $conn->statement("ALTER TABLE \"{$row->tbl}\" DISABLE TRIGGER \"{$row->trg}\"");
        }

        try {
            return $callback();
        } finally {
            foreach ($existing as $row) {
                $conn->statement("ALTER TABLE \"{$row->tbl}\" ENABLE TRIGGER \"{$row->trg}\"");
            }
        }
    }
}
