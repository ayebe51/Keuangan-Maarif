<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\CreditBalanceLedgerEntry;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

class PostgreSqlP144ImmutabilityTriggersTest extends TestCase
{
    /** @var array<int> */
    private array $tempOrgIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if (! empty($this->tempOrgIds)) {
            try {
                $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
                Config::set('database.default', 'pgsql');
                Config::set('database.connections.pgsql.database', $expectedDb);
                DB::purge('pgsql');
                $conn = DB::connection('pgsql');
                $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');

                if ($currentDb === 'maarif_keuangan_test') {
                    PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn) {
                        foreach ($this->tempOrgIds as $orgId) {
                            foreach ([
                                'audit_logs',
                                'credit_balance_ledger_entries',
                                'counterparty_credit_balances',
                                'receivable_ledger_entries',
                                'receivables',
                                'classification_rules',
                                'journal_entry_sources',
                                'journal_lines',
                                'journal_entries',
                                'journal_sequences',
                                'counterparties',
                                'accounts',
                                'fiscal_periods',
                            ] as $table) {
                                if (Schema::connection('pgsql')->hasTable($table)) {
                                    $conn->table($table)->where('organization_id', $orgId)->delete();
                                }
                            }
                            $userIds = $conn->table('users')->where('organization_id', $orgId)->pluck('id');
                            if ($userIds->isNotEmpty()) {
                                $conn->table('personal_access_tokens')->whereIn('tokenable_id', $userIds)->delete();
                                $conn->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
                                $conn->table('users')->whereIn('id', $userIds)->delete();
                            }
                            $conn->table('organizations')->where('id', $orgId)->delete();
                        }
                    });
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P14.4 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }
            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    private function assertRawSqlRejectedWithState(callable $callback, string $expectedSqlState, string $contextMessage): void
    {
        try {
            $callback();
            $this->fail("{$contextMessage}: expected QueryException with SQLSTATE {$expectedSqlState}, none thrown.");
        } catch (QueryException $e) {
            $sqlState = $e->errorInfo[0] ?? $e->getCode();
            $this->assertSame(
                $expectedSqlState,
                (string) $sqlState,
                "{$contextMessage}: unexpected SQLSTATE ({$e->getMessage()})"
            );
        }
    }

    public function test_sec_p14_13_to_15_live_postgresql_triggers_and_maker_checker_constraints(): void
    {
        $pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        if ($pgTestDb !== 'maarif_keuangan_test') {
            $this->markTestSkipped("Refusing live PG test on non-test DB '{$pgTestDb}'.");
        }

        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $pgTestDb);
        DB::purge('pgsql');
        DB::reconnect('pgsql');

        $conn = DB::connection('pgsql');
        $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
        $this->assertSame('maarif_keuangan_test', $currentDb);

        // Verify all 5 new P14.4 triggers + 2 existing triggers and 2 journal_entries CHECK constraints exist
        $triggers = collect($conn->select(
            "SELECT t.tgname
             FROM pg_trigger t
             JOIN pg_class c ON c.oid = t.tgrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public' AND NOT t.tgisinternal"
        ))->pluck('tgname')->all();

        foreach ([
            'trg_journal_entries_immutable',
            'trg_journal_lines_immutable',
            'trg_audit_logs_immutable',
            'trg_receivable_ledger_entries_immutable',
            'trg_credit_balance_ledger_entries_immutable',
            'trg_fund_ledger_entries_immutable',
            'trg_reconciliation_events_immutable',
        ] as $expectedTrigger) {
            $this->assertContains($expectedTrigger, $triggers, "Missing PostgreSQL trigger {$expectedTrigger}.");
        }

        $constraints = collect($conn->select(
            "SELECT conname FROM pg_constraint WHERE conrelid = 'journal_entries'::regclass AND contype = 'c'"
        ))->pluck('conname')->all();
        $this->assertContains('chk_journal_entries_maker_checker', $constraints);
        $this->assertContains('chk_journal_entries_zero_spoofing', $constraints);

        // Setup isolated ephemeral tenant on PostgreSQL
        $suffix = bin2hex(random_bytes(4));
        TenantContext::setBypassScoping(true);

        $org = Organization::create([
            'code' => "P144-PG-{$suffix}",
            'name' => "P144 Trigger Org {$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgIds[] = (int) $org->id;

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'P144 Maker',
            'email' => "p144.maker.{$suffix}@test.local",
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'P144 Checker',
            'email' => "p144.checker.{$suffix}@test.local",
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $reverser = User::create([
            'organization_id' => $org->id,
            'name' => 'P144 Reverser',
            'email' => "p144.reverser.{$suffix}@test.local",
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);

        $period = FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-08',
            'name' => 'Agustus 2026 Trigger Test',
            'period_type' => 'monthly',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        $cash = Account::create([
            'organization_id' => $org->id,
            'code' => '1110',
            'name' => 'Kas P144',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $expense = Account::create([
            'organization_id' => $org->id,
            'code' => '5110',
            'name' => 'Beban P144',
            'account_type' => Account::TYPE_EXPENSE,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        TenantContext::setTenantId($org->id);

        // 1. Draft JE and lines can be modified/deleted in raw SQL before posting
        $draftToDelete = JournalEntry::create([
            'organization_id' => $org->id,
            'fiscal_period_id' => $period->id,
            'entry_number' => "JE-DRAFT-{$suffix}",
            'entry_date' => '2026-08-10',
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Draft editable',
            'status' => JournalEntry::STATUS_DRAFT,
            'created_by' => $maker->id,
        ]);
        $conn->statement('UPDATE journal_entries SET description = ? WHERE id = ?', ['Draft edited raw SQL', $draftToDelete->id]);
        $conn->statement('DELETE FROM journal_entries WHERE id = ?', [$draftToDelete->id]);

        // 2. SEC-P14-14: Raw SQL self-approval and dual-actor spoofing rejected by PG CHECK (23514)
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->table('journal_entries')->insert([
                'organization_id' => $org->id,
                'fiscal_period_id' => $period->id,
                'entry_number' => "JE-SELF-{$suffix}",
                'entry_date' => '2026-08-10',
                'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
                'description' => 'Self-approved insert attack',
                'status' => JournalEntry::STATUS_POSTED,
                'posted_at' => now(),
                'posted_by' => $maker->id,
                'created_by' => $maker->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]),
            '23514',
            'chk_journal_entries_maker_checker'
        );

        $ruleId = $conn->table('classification_rules')->insertGetId([
            'organization_id' => $org->id,
            'name' => 'Rule Spoof Test',
            'pattern' => 'SPOOF',
            'transaction_type' => 'expense',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertRawSqlRejectedWithState(
            fn () => $conn->table('journal_entries')->insert([
                'organization_id' => $org->id,
                'fiscal_period_id' => $period->id,
                'entry_number' => "JE-SPOOF-{$suffix}",
                'entry_date' => '2026-08-10',
                'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
                'description' => 'Dual-actor spoof attack',
                'status' => JournalEntry::STATUS_POSTED,
                'posted_at' => now(),
                'posted_by' => $checker->id,
                'posted_by_rule_id' => $ruleId,
                'created_by' => $maker->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]),
            '23514',
            'chk_journal_entries_zero_spoofing'
        );

        // 3. SEC-P14-13: Create & post journal cleanly, then test raw SQL immutability (P0001)
        $entry = JournalEntry::create([
            'organization_id' => $org->id,
            'fiscal_period_id' => $period->id,
            'entry_number' => "JE-POST-{$suffix}",
            'entry_date' => '2026-08-11',
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'Posted raw trigger guard test',
            'status' => JournalEntry::STATUS_DRAFT,
            'created_by' => $maker->id,
        ]);

        $line1 = JournalLine::create([
            'organization_id' => $org->id,
            'journal_entry_id' => $entry->id,
            'line_number' => 1,
            'account_id' => $expense->id,
            'debit' => '250000.00',
            'credit' => '0.00',
            'description' => 'Expense debit',
        ]);
        JournalLine::create([
            'organization_id' => $org->id,
            'journal_entry_id' => $entry->id,
            'line_number' => 2,
            'account_id' => $cash->id,
            'debit' => '0.00',
            'credit' => '250000.00',
            'description' => 'Cash credit',
        ]);

        $postingService = app(JournalPostingService::class);
        $posted = $postingService->post($entry, $checker);

        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('UPDATE journal_entries SET description = ? WHERE id = ?', ['Hacked header', $posted->id]),
            'P0001',
            'Raw SQL UPDATE on posted journal_entries header'
        );
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('DELETE FROM journal_entries WHERE id = ?', [$posted->id]),
            'P0001',
            'Raw SQL DELETE on posted journal_entries header'
        );
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement(
                'INSERT INTO journal_lines (organization_id, journal_entry_id, line_number, account_id, debit, credit, description, created_at, updated_at) VALUES (?, ?, 3, ?, 100.00, 0.00, ?, NOW(), NOW())',
                [$org->id, $posted->id, $cash->id, 'Extra line']
            ),
            'P0001',
            'Raw SQL INSERT into posted journal_lines'
        );
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('UPDATE journal_lines SET debit = 999999.00 WHERE id = ?', [$line1->id]),
            'P0001',
            'Raw SQL UPDATE on posted journal_lines'
        );
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('DELETE FROM journal_lines WHERE id = ?', [$line1->id]),
            'P0001',
            'Raw SQL DELETE on posted journal_lines'
        );

        // Authorized POSTED -> REVERSED transition via JournalPostingService::reverse() must succeed
        $reversal = $postingService->reverse($posted->fresh(['lines']), $reverser, '2026-08-12', 'Valid PG reversal');
        $posted->refresh();
        $this->assertSame(JournalEntry::STATUS_REVERSED, $posted->status);
        $this->assertSame($reversal->id, (int) $posted->reversed_entry_id);

        // Reversed journal & lines remain permanently locked even against another status/metadata update
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('UPDATE journal_entries SET status = ? WHERE id = ?', ['posted', $posted->id]),
            'P0001',
            'Raw SQL UPDATE on reversed journal_entries'
        );
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('DELETE FROM journal_entries WHERE id = ?', [$posted->id]),
            'P0001',
            'Raw SQL DELETE on reversed journal_entries'
        );
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('UPDATE journal_lines SET credit = 1.00 WHERE id = ?', [$line1->id]),
            'P0001',
            'Raw SQL UPDATE on reversed journal_lines'
        );

        // 4. SEC-P14-15: Raw SQL UPDATE/DELETE on audit_logs, receivable_ledger_entries, credit_balance_ledger_entries
        $audit = AuditService::log(
            action: 'P144_PG_IMMUTABILITY_TEST',
            modelType: JournalEntry::class,
            modelId: $posted->id,
            oldValues: null,
            newValues: ['status' => 'posted'],
            userId: $checker->id,
            organizationId: $org->id,
            notes: 'PG trigger check'
        );

        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('UPDATE audit_logs SET action = ? WHERE id = ?', ['TAMPERED', $audit->id]),
            'P0001',
            'Raw SQL UPDATE on audit_logs'
        );
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('DELETE FROM audit_logs WHERE id = ?', [$audit->id]),
            'P0001',
            'Raw SQL DELETE on audit_logs'
        );

        $counterparty = Counterparty::create([
            'organization_id' => $org->id,
            'role' => 'madrasah',
            'name' => "Madrasah PG {$suffix}",
        ]);
        $receivable = Receivable::create([
            'organization_id' => $org->id,
            'fiscal_period_id' => $period->id,
            'counterparty_id' => $counterparty->id,
            'receivable_number' => "INV-P144-{$suffix}",
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-08-01',
            'due_date' => '2026-08-31',
            'original_amount' => '100000.00',
            'outstanding_amount' => '100000.00',
            'status' => 'issued',
            'created_by' => $maker->id,
        ]);
        $rle = ReceivableLedgerEntry::create([
            'organization_id' => $org->id,
            'receivable_id' => $receivable->id,
            'counterparty_id' => $counterparty->id,
            'entry_date' => '2026-08-01',
            'entry_type' => 'INVOICE_ISSUED',
            'debit_amount' => '100000.00',
            'credit_amount' => '0.00',
            'running_balance' => '100000.00',
            'reference_type' => 'receivables',
            'reference_id' => $receivable->id,
            'created_by' => $checker->id,
        ]);

        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('UPDATE receivable_ledger_entries SET debit_amount = 1.00 WHERE id = ?', [$rle->id]),
            'P0001',
            'Raw SQL UPDATE on receivable_ledger_entries'
        );
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('DELETE FROM receivable_ledger_entries WHERE id = ?', [$rle->id]),
            'P0001',
            'Raw SQL DELETE on receivable_ledger_entries'
        );

        $creditBalance = CounterpartyCreditBalance::create([
            'organization_id' => $org->id,
            'counterparty_id' => $counterparty->id,
            'credit_number' => "CR-P144-{$suffix}",
            'original_amount' => '30000.00',
            'available_amount' => '30000.00',
            'credit_date' => '2026-08-02',
            'status' => 'available',
            'created_by' => $maker->id,
        ]);
        $cble = CreditBalanceLedgerEntry::create([
            'organization_id' => $org->id,
            'credit_balance_id' => $creditBalance->id,
            'counterparty_id' => $counterparty->id,
            'entry_date' => '2026-08-02',
            'event_type' => 'UNAPPLIED_CREDIT_CREATED',
            'credit_amount' => '30000.00',
            'debit_amount' => '0.00',
            'running_balance' => '30000.00',
            'created_by' => $maker->id,
        ]);

        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('UPDATE credit_balance_ledger_entries SET credit_amount = 1.00 WHERE id = ?', [$cble->id]),
            'P0001',
            'Raw SQL UPDATE on credit_balance_ledger_entries'
        );
        $this->assertRawSqlRejectedWithState(
            fn () => $conn->statement('DELETE FROM credit_balance_ledger_entries WHERE id = ?', [$cble->id]),
            'P0001',
            'Raw SQL DELETE on credit_balance_ledger_entries'
        );
    }
}
