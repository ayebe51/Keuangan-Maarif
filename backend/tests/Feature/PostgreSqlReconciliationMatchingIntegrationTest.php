<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Exceptions\AlreadyReconciledTransactionException;
use App\Domain\Reconciliation\Exceptions\ReconciliationSelfApprovalException;
use App\Domain\Reconciliation\Models\ReconciliationMatchGroup;
use App\Domain\Reconciliation\Services\ReconciliationItemService;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PostgreSqlReconciliationMatchingIntegrationTest extends TestCase
{
    private function activatePostgreSqlTestDatabase(): string
    {
        $targetDb = env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        if ($targetDb !== 'maarif_keuangan_test') {
            $this->fail("Safety guard: PostgreSql test may target ONLY maarif_keuangan_test (got {$targetDb}).");
        }

        try {
            config([
                'database.default' => 'pgsql',
                'database.connections.pgsql.database' => $targetDb,
            ]);
            DB::purge('pgsql');
            $pg = DB::connection('pgsql');
            $pg->select('SELECT 1');
            $actualDb = $pg->selectOne('SELECT current_database() AS db');
            if (! $actualDb || $actualDb->db !== 'maarif_keuangan_test') {
                $this->fail('Connected PostgreSQL database is not maarif_keuangan_test.');
            }
        } catch (\Throwable $e) {
            $this->markTestSkipped('PostgreSQL test database is not reachable: '.$e->getMessage());
        }

        return $targetDb;
    }

    public function test_postgresql_executes_l1_to_l4_matching_services_and_enforces_physical_l3_l4_constraints(): void
    {
        $prevDefault = config('database.default');
        $this->activatePostgreSqlTestDatabase();
        $pg = DB::connection('pgsql');
        TenantContext::reset();

        $pg->beginTransaction();
        try {
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $org = Organization::create([
                'code' => 'PG-P104-'.uniqid(),
                'name' => 'Test Org PG P10.4',
                'type' => 'lp_maarif',
                'is_active' => true,
            ]);

            $maker = User::create([
                'name' => 'Maker PG P104',
                'email' => 'maker-pg-p104-'.uniqid().'@test.local',
                'password' => bcrypt('password123'),
                'organization_id' => $org->id,
                'is_active' => true,
            ]);
            $checker = User::create([
                'name' => 'Checker PG P104',
                'email' => 'checker-pg-p104-'.uniqid().'@test.local',
                'password' => bcrypt('password123'),
                'organization_id' => $org->id,
                'is_active' => true,
            ]);

            $reconcilerRole = Role::where('name', Role::RECONCILER)->where('guard_name', 'sanctum')->first();
            $approverRole = Role::where('name', Role::APPROVER)->where('guard_name', 'sanctum')->first();
            if ($reconcilerRole) {
                $maker->assignRole($reconcilerRole);
            }
            if ($approverRole) {
                $checker->assignRole($approverRole);
            }

            $period = FiscalPeriod::create([
                'organization_id' => $org->id,
                'code' => '2026-03',
                'name' => 'Maret 2026 PG Test',
                'year' => 2026,
                'month' => 3,
                'start_date' => '2026-03-01',
                'end_date' => '2026-03-31',
                'status' => FiscalPeriod::STATUS_OPEN,
            ]);

            $acc1120 = Account::create([
                'organization_id' => $org->id,
                'code' => '1120',
                'name' => 'Bank BRI Giro Test',
                'account_type' => Account::TYPE_ASSET,
                'normal_balance' => Account::BALANCE_DEBIT,
                'is_postable' => true,
                'is_active' => true,
            ]);
            $acc4100 = Account::create([
                'organization_id' => $org->id,
                'code' => '4100',
                'name' => 'Pendapatan Sumbangan Test',
                'account_type' => Account::TYPE_REVENUE,
                'normal_balance' => Account::BALANCE_CREDIT,
                'is_postable' => true,
                'is_active' => true,
            ]);
            $acc5100 = Account::create([
                'organization_id' => $org->id,
                'code' => '5100',
                'name' => 'Beban Operasional Test',
                'account_type' => Account::TYPE_EXPENSE,
                'normal_balance' => Account::BALANCE_DEBIT,
                'is_postable' => true,
                'is_active' => true,
            ]);

            $bank = BankAccount::create([
                'organization_id' => $org->id,
                'bank_name' => 'Bank BRI',
                'account_number' => '0106-PG104-'.uniqid(),
                'account_name' => 'Test Giro PG104',
                'account_type' => BankAccount::TYPE_GIRO,
                'account_id' => $acc1120->id,
                'is_active' => true,
            ]);

            $import = BankImport::create([
                'organization_id' => $org->id,
                'bank_account_id' => $bank->id,
                'filename' => 'pg104.csv',
                'format' => 'csv',
                'file_hash' => hash('sha256', uniqid('pg104-', true)),
                'status' => 'done',
                'imported_by' => $maker->id,
            ]);

            $jps = app(JournalPostingService::class);
            $sessionService = app(ReconciliationSessionService::class);
            $engine = app(ReconciliationMatchingEngine::class);
            $itemService = app(ReconciliationItemService::class);

            // Helper to post balanced bank journal via JournalPostingService (Single Accounting Core)
            $postBankJe = function (string $date, bool $isIn, string $amt, ?string $ref = null) use ($jps, $org, $acc1120, $acc4100, $acc5100, $bank, $maker, $checker) {
                $draft = $jps->createDraft([
                    'organization_id' => $org->id,
                    'entry_date' => $date,
                    'entry_type' => $isIn ? 'receipt' : 'payment',
                    'reference' => $ref,
                    'description' => 'PG P10.4 Journal '.$amt,
                    'lines' => $isIn
                        ? [
                            ['account_id' => $acc1120->id, 'debit' => $amt, 'credit' => '0.00', 'bank_account_id' => $bank->id],
                            ['account_id' => $acc4100->id, 'debit' => '0.00', 'credit' => $amt],
                        ]
                        : [
                            ['account_id' => $acc5100->id, 'debit' => $amt, 'credit' => '0.00'],
                            ['account_id' => $acc1120->id, 'debit' => '0.00', 'credit' => $amt, 'bank_account_id' => $bank->id],
                        ],
                ], $maker);

                return $jps->post($draft, $checker);
            };

            // L1 pair (500,000)
            $btxL1 = BankTransaction::create([
                'organization_id' => $org->id,
                'bank_account_id' => $bank->id,
                'bank_import_id' => $import->id,
                'transaction_date' => '2026-03-04',
                'value_date' => '2026-03-04',
                'direction' => BankTransactionDirection::IN,
                'amount' => '500000.00',
                'description' => 'PG L1 IN',
                'reference_number' => 'REF-PG-L1-01',
                'fingerprint' => hash('sha256', uniqid('pg-b1-', true)),
            ]);
            $postBankJe('2026-03-04', true, '500000.00', 'REF-PG-L1-01');

            // L3 N:1 set (1,500,000 + 2,500,000 = 4,000,000)
            $btxN1A = BankTransaction::create([
                'organization_id' => $org->id,
                'bank_account_id' => $bank->id,
                'bank_import_id' => $import->id,
                'transaction_date' => '2026-03-10',
                'value_date' => '2026-03-10',
                'direction' => BankTransactionDirection::IN,
                'amount' => '1500000.00',
                'description' => 'PG L3 BATCH A',
                'fingerprint' => hash('sha256', uniqid('pg-b2-', true)),
            ]);
            $btxN1B = BankTransaction::create([
                'organization_id' => $org->id,
                'bank_account_id' => $bank->id,
                'bank_import_id' => $import->id,
                'transaction_date' => '2026-03-10',
                'value_date' => '2026-03-10',
                'direction' => BankTransactionDirection::IN,
                'amount' => '2500000.00',
                'description' => 'PG L3 BATCH B',
                'fingerprint' => hash('sha256', uniqid('pg-b3-', true)),
            ]);
            $jeN1 = $postBankJe('2026-03-11', true, '4000000.00');
            $jlN1 = $jeN1->lines()->where('account_id', $acc1120->id)->firstOrFail();

            // L4 pair (outside ±3-day auto window)
            $btxL4 = BankTransaction::create([
                'organization_id' => $org->id,
                'bank_account_id' => $bank->id,
                'bank_import_id' => $import->id,
                'transaction_date' => '2026-03-28',
                'value_date' => '2026-03-28',
                'direction' => BankTransactionDirection::OUT,
                'amount' => '325000.00',
                'description' => 'PG L4 OUT',
                'fingerprint' => hash('sha256', uniqid('pg-b4-', true)),
            ]);
            $jeL4 = $postBankJe('2026-03-15', false, '325000.00');
            $jlL4 = $jeL4->lines()->where('account_id', $acc1120->id)->firstOrFail();

            $recon = $sessionService->create([
                'bank_account_id' => $bank->id,
                'fiscal_period_id' => $period->id,
                'reconciliation_date' => '2026-03-31',
                'statement_opening_balance' => '0.00',
            ], $maker);

            // Run AutoMatch on PostgreSQL 16.11 (finds L1 + L3 N:1 suggestion)
            $auto = $engine->runAutoMatch($recon->id, $maker);
            $this->assertSame(1, $auto['l1_matched_count']);
            $this->assertSame(1, $auto['l3_suggested_groups_count']);
            $this->assertSame(BankReconciliationStatus::MATCHED, $btxL1->fresh()->reconciliation_status);

            $l3Group = ReconciliationMatchGroup::withoutGlobalScopes()
                ->where('organization_id', $org->id)
                ->where('reconciliation_id', $recon->id)
                ->firstOrFail();

            // Confirm suggested L3 group -> passes uk_ri_org_pair_active & uk_ri_org_jl_active_1to1!
            $confirmedGroup = $itemService->confirmAggregateGroup($recon->id, $l3Group->id, $maker);
            $this->assertSame(ReconciliationMatchGroup::STATUS_MATCHED, $confirmedGroup->status);

            // Verify anti-double-match prevents claiming btxN1A (L3 claimed) against a matching-direction JE
            $jeDupTest = $postBankJe('2026-03-10', true, '1500000.00');
            $jlDupTest = $jeDupTest->lines()->where('account_id', $acc1120->id)->firstOrFail();
            try {
                $itemService->createManualMatch($recon->id, $btxN1A->id, $jlDupTest->id, $maker, 'Percobaan klaim ganda mutasi L3');
                $this->fail('Expected AlreadyReconciledTransactionException.');
            } catch (AlreadyReconciledTransactionException $e) {
                $this->assertSame('bank_transaction', $e->sourceType);
                $this->assertSame($btxN1A->id, $e->sourceId);
            }

            // L4 Manual Match Maker-Checker on PostgreSQL 16.11
            $manual = $itemService->createManualMatch(
                $recon->id,
                $btxL4->id,
                $jlL4->id,
                $maker,
                'Bukti otorisasi transfer manual L4 di PostgreSQL #PG-2026-01'
            );

            try {
                $itemService->approveManualMatch($recon->id, $manual->id, $maker);
                $this->fail('Expected ReconciliationSelfApprovalException.');
            } catch (ReconciliationSelfApprovalException $e) {
                $this->assertSame($maker->id, $e->actorId);
            }

            $approvedManual = $itemService->approveManualMatch($recon->id, $manual->id, $checker);
            $this->assertSame(ReconciliationMatchStatus::MATCHED->value, $approvedManual->match_status);

            $finalSnap = $recon->fresh();
            $this->assertSame('4825000.00', (string) $finalSnap->matched_bank_total);
            $this->assertSame('4825000.00', (string) $finalSnap->matched_ledger_total);
            // $jeDupTest (+1,500,000.00 GL debit) remains intentionally unmatched
            $this->assertSame('-1500000.00', (string) $finalSnap->unexplained_difference);

            // Physical PostgreSQL constraint checks via SAVEPOINT
            // A) chk_rmg_positive_and_balanced blocks unmatched totals in matched group -> 23514
            $pg->statement('SAVEPOINT sp_rmg_balance');
            try {
                $pg->table('reconciliation_match_groups')->insert([
                    'organization_id' => $org->id,
                    'reconciliation_id' => $recon->id,
                    'group_code' => 'RMG-BAD-PG',
                    'match_level' => 'L3',
                    'group_type' => 'many_bank_to_one_ledger',
                    'bank_total' => '100000.00',
                    'ledger_total' => '99999.99',
                    'status' => 'matched',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_rmg_positive_and_balanced violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_rmg_balance');
            }

            // B) uk_ri_org_btx_active_1to1 blocks raw DB double-claim on bank_transaction_id -> 23505
            $pg->statement('SAVEPOINT sp_btx_dup_1to1');
            try {
                $pg->table('reconciliation_items')->insert([
                    'organization_id' => $org->id,
                    'reconciliation_id' => $recon->id,
                    'bank_transaction_id' => $btxL1->id,
                    'journal_entry_id' => $jeL4->id,
                    'journal_line_id' => $jlL4->id,
                    'item_type' => 'matched_pair',
                    'reconciliation_side' => 'both',
                    'match_level' => 'L4',
                    'match_status' => 'matched',
                    'amount' => '500000.00',
                    'signed_adjustment_amount' => '0.00',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected uk_ri_org_btx_active_1to1 violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23505', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_btx_dup_1to1');
            }

            // C) chk_ri_maker_checker blocks raw DB self-approval -> 23514
            $pg->statement('SAVEPOINT sp_ri_sod');
            try {
                $pg->table('reconciliation_items')->insert([
                    'organization_id' => $org->id,
                    'reconciliation_id' => $recon->id,
                    'bank_transaction_id' => $btxL4->id,
                    'item_type' => 'matched_pair',
                    'reconciliation_side' => 'both',
                    'match_level' => 'L4',
                    'match_status' => 'pending_approval',
                    'amount' => '10000.00',
                    'signed_adjustment_amount' => '0.00',
                    'created_by' => $maker->id,
                    'approved_by' => $maker->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->fail('Expected chk_ri_maker_checker violation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('23514', $e->getMessage());
                $pg->statement('ROLLBACK TO SAVEPOINT sp_ri_sod');
            }
        } finally {
            if ($pg->transactionLevel() > 0) {
                $pg->rollBack();
            }
            config(['database.default' => $prevDefault]);
            DB::setDefaultConnection($prevDefault);
            TenantContext::reset();
        }
    }
}
