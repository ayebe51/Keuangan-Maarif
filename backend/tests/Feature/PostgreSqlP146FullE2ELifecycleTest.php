<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\JournalDraftGenerator;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Report\Enums\ReportType;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Support\PostgresTestCleanup;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

class PostgreSqlP146FullE2ELifecycleTest extends TestCase
{
    /** @var array<int> */
    private array $tempOrgIds = [];

    /** @var array<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];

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
                            $conn->table('counterparty_credit_balances')->where('organization_id', $orgId)->update(['source_allocation_id' => null]);
                            foreach ([
                                'audit_logs',
                                'reconciliation_events',
                                'reconciliation_items',
                                'reconciliation_match_groups',
                                'reconciliations',
                                'fund_returns',
                                'fund_realizations',
                                'fund_commitments',
                                'fund_ledger_entries',
                                'fund_allocations',
                                'funds',
                                'credit_balance_ledger_entries',
                                'receivable_allocations',
                                'counterparty_credit_balances',
                                'receivable_ledger_entries',
                                'payment_receipts',
                                'invoice_items',
                                'receivables',
                                'tariff_versions',
                                'billing_types',
                                'classification_suggestions',
                                'classification_rules',
                                'journal_entry_sources',
                                'journal_lines',
                                'journal_entries',
                                'journal_sequences',
                                'business_transactions',
                                'bank_transactions',
                                'bank_raw_sources',
                                'bank_imports',
                                'bank_accounts',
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
                                $conn->table('model_has_permissions')->whereIn('model_id', $userIds)->delete();
                                $conn->table('users')->whereIn('id', $userIds)->delete();
                            }
                            $conn->table('organizations')->where('id', $orgId)->delete();
                        }
                    });
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P14.6 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }
            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    private function loginPg(string $email): string
    {
        $this->app['auth']->forgetGuards();
        $res = $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'password123',
        ]);
        $res->assertStatus(200);

        return (string) $res->json('token');
    }

    private function pgGet(string $token, int $orgId, string $uri): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson($uri, [
            'Authorization' => "Bearer {$token}",
            'X-Organization-ID' => (string) $orgId,
        ]);
    }

    private function pgPost(string $token, int $orgId, string $uri, array $payload = [], array $extraHeaders = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson($uri, $payload, array_merge([
            'Authorization' => "Bearer {$token}",
            'X-Organization-ID' => (string) $orgId,
        ], $extraHeaders));
    }

    public function test_live_postgresql_p14_6_full_ten_module_http_e2e_lifecycle(): void
    {
        $pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        if ($pgTestDb !== 'maarif_keuangan_test') {
            $this->markTestSkipped("Refusing live PG test on non-test DB '{$pgTestDb}'.");
        }

        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $pgTestDb);
        DB::purge('pgsql');
        DB::reconnect('pgsql');

        $currentDb = (string) (DB::connection('pgsql')->selectOne('SELECT current_database() AS db')->db ?? '');
        $this->assertSame('maarif_keuangan_test', $currentDb);

        $this->seed(RbacSeeder::class);

        $suffix = bin2hex(random_bytes(4));
        TenantContext::setBypassScoping(true);

        $org = Organization::create([
            'code' => "P146-E2E-{$suffix}",
            'name' => "P146 Live PG Org {$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgIds[] = (int) $org->id;

        $makeUser = function (string $prefix, string $role) use ($org, $suffix): User {
            $u = User::create([
                'organization_id' => $org->id,
                'name' => "P146 {$prefix}",
                'email' => "p146.{$prefix}.{$suffix}@test.local",
                'password' => Hash::make('password123'),
                'is_active' => true,
            ]);
            $u->assignRole($role);

            return $u;
        };

        $admin = $makeUser('admin', Role::ACCOUNTING_ADMIN);
        $operator = $makeUser('operator', Role::ACCOUNTING_OPERATOR);
        $approver = $makeUser('approver', Role::APPROVER);
        $reconciler = $makeUser('reconciler', Role::RECONCILER);
        $viewer = $makeUser('viewer', Role::REPORT_VIEWER);
        $auditor = $makeUser('auditor', Role::AUDITOR);

        TenantContext::setTenantId($org->id);

        $acc1110 = Account::create(['organization_id' => $org->id, 'code' => '1110', 'name' => 'Kas Tunai', 'account_type' => Account::TYPE_ASSET, 'normal_balance' => Account::BALANCE_DEBIT, 'is_postable' => true, 'is_active' => true]);
        $acc1120 = Account::create(['organization_id' => $org->id, 'code' => '1120', 'name' => 'BRI Giro 308', 'account_type' => Account::TYPE_ASSET, 'normal_balance' => Account::BALANCE_DEBIT, 'is_postable' => true, 'is_active' => true]);
        $acc1130 = Account::create(['organization_id' => $org->id, 'code' => '1130', 'name' => 'BRI Giro 304', 'account_type' => Account::TYPE_ASSET, 'normal_balance' => Account::BALANCE_DEBIT, 'is_postable' => true, 'is_active' => true]);
        $acc1210 = Account::create(['organization_id' => $org->id, 'code' => '1210', 'name' => 'Piutang Madrasah', 'account_type' => Account::TYPE_ASSET, 'normal_balance' => Account::BALANCE_DEBIT, 'is_postable' => true, 'is_active' => true]);
        $acc2110 = Account::create(['organization_id' => $org->id, 'code' => '2110', 'name' => 'Dana Abadi', 'account_type' => Account::TYPE_LIABILITY, 'normal_balance' => Account::BALANCE_CREDIT, 'is_postable' => true, 'is_active' => true]);
        $acc2200 = Account::create(['organization_id' => $org->id, 'code' => '2200', 'name' => 'Unapplied Cash', 'account_type' => Account::TYPE_LIABILITY, 'normal_balance' => Account::BALANCE_CREDIT, 'is_postable' => true, 'is_active' => true]);
        $acc4100 = Account::create(['organization_id' => $org->id, 'code' => '4100', 'name' => 'Pendapatan Iuran', 'account_type' => Account::TYPE_REVENUE, 'normal_balance' => Account::BALANCE_CREDIT, 'is_postable' => true, 'is_active' => true]);
        $acc5100 = Account::create(['organization_id' => $org->id, 'code' => '5100', 'name' => 'Beban Operasional', 'account_type' => Account::TYPE_EXPENSE, 'normal_balance' => Account::BALANCE_DEBIT, 'is_postable' => true, 'is_active' => true]);

        $kasTunai = BankAccount::create(['organization_id' => $org->id, 'account_id' => $acc1110->id, 'bank_name' => 'Kas Tunai', 'account_number' => "KAS-{$suffix}", 'account_name' => 'Kas LP Maarif', 'type' => 'cash', 'is_active' => true]);
        $giro308 = BankAccount::create(['organization_id' => $org->id, 'account_id' => $acc1120->id, 'bank_name' => 'Bank BRI', 'account_number' => "308-{$suffix}", 'account_name' => 'BRI Giro 308', 'type' => 'giro', 'is_active' => true]);
        $giro304 = BankAccount::create(['organization_id' => $org->id, 'account_id' => $acc1130->id, 'bank_name' => 'Bank BRI', 'account_number' => "304-{$suffix}", 'account_name' => 'BRI Giro 304', 'type' => 'giro', 'is_active' => true]);

        $school = Counterparty::create(['organization_id' => $org->id, 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI PG {$suffix}", 'code' => "MI-PG-{$suffix}"]);
        $fund = Fund::create(['organization_id' => $org->id, 'code' => 'DANA-ABADI-PG', 'name' => 'Dana Abadi PG', 'fund_type' => Fund::TYPE_RESTRICTED, 'account_id' => $acc2110->id, 'is_active' => true]);

        TenantContext::reset();

        // 1. Login all actors via HTTP
        $adminToken = $this->loginPg($admin->email);
        $operatorToken = $this->loginPg($operator->email);
        $approverToken = $this->loginPg($approver->email);
        $reconcilerToken = $this->loginPg($reconciler->email);
        $viewerToken = $this->loginPg($viewer->email);
        $auditorToken = $this->loginPg($auditor->email);

        $orgId = (int) $org->id;

        $periodRes = $this->pgPost($adminToken, $orgId, '/api/v1/fiscal-periods', [
            'code' => '2026-07',
            'name' => 'Juli 2026 Live PG',
            'period_type' => 'monthly',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'is_current' => true,
        ]);
        $periodRes->assertStatus(201);
        $periodId = (int) $periodRes->json('data.id');

        // 2. SEC-P14-19: Control account isolation
        $this->pgPost($operatorToken, $orgId, '/api/v1/journal-entries', [
            'entry_date' => '2026-07-04',
            'entry_type' => 'adjustment',
            'description' => 'Bypass AD-F05 PG',
            'lines' => [
                ['account_id' => $acc1110->id, 'debit' => 100000, 'credit' => 0, 'bank_account_id' => $kasTunai->id],
                ['account_id' => $acc2110->id, 'debit' => 0, 'credit' => 100000],
            ],
        ])->assertStatus(422);

        $this->pgPost($adminToken, $orgId, '/api/v1/funds', [
            'code' => 'FUND-PG-2200',
            'name' => 'Fund 2200 PG',
            'fund_type' => 'restricted',
            'account_id' => $acc2200->id,
        ])->assertStatus(422);

        // 3. Bank Import CSV & Manual Classify + Approve
        $csvPath = sys_get_temp_dir().DIRECTORY_SEPARATOR."p146_pg_{$suffix}.csv";
        file_put_contents($csvPath, implode("\n", [
            'Tanggal;Keterangan;Debet;Kredit;Saldo',
            '2026-07-05;Setoran PG Madrasah;;4000000,00;4000000,00',
            '2026-07-06;Biaya Operasional PG;500000,00;;3500000,00',
        ]));
        $this->tempFiles[] = $csvPath;

        $this->pgPost($adminToken, $orgId, '/api/v1/bank-imports', [
            'file' => new UploadedFile($csvPath, "pg_giro_{$suffix}.csv", 'text/csv', null, true),
            'bank_account_id' => $giro308->id,
        ])->assertStatus(201);

        $btxRows = $this->pgGet($adminToken, $orgId, "/api/v1/bank-transactions?bank_account_id={$giro308->id}")->assertStatus(200)->json('data');
        $inBtx = collect($btxRows)->firstWhere('direction', 'IN');
        $outBtx = collect($btxRows)->firstWhere('direction', 'OUT');

        $this->pgPost($operatorToken, $orgId, '/api/v1/classification-rules', [
            'name' => 'Rule Setoran PG E2E',
            'priority' => 20,
            'is_active' => true,
            'rule_type' => 'KEYWORD',
            'direction' => 'IN',
            'pattern' => 'SETORAN PG MADRASAH',
            'pattern_type' => 'contains',
            'transaction_type' => 'DIRECT_INCOME',
            'target_account_id' => $acc4100->id,
            'counterparty_id' => $school->id,
            'auto_post' => true,
            'confidence' => 1.00,
        ])->assertStatus(201);

        $this->pgPost($operatorToken, $orgId, '/api/v1/classification-rules', [
            'name' => 'Rule Biaya PG E2E',
            'priority' => 21,
            'is_active' => true,
            'rule_type' => 'KEYWORD',
            'direction' => 'OUT',
            'pattern' => 'BIAYA OPERASIONAL PG',
            'pattern_type' => 'contains',
            'transaction_type' => 'OPERATING_EXPENSE',
            'target_account_id' => $acc5100->id,
            'auto_post' => true,
            'confidence' => 1.00,
        ])->assertStatus(201);

        $this->pgPost($operatorToken, $orgId, '/api/v1/transactions/classify-batch', [
            'bank_transaction_ids' => [$inBtx['id'], $outBtx['id']],
        ])->assertStatus(200);

        $btRows = $this->pgGet($adminToken, $orgId, '/api/v1/business-transactions')->assertStatus(200)->json('data');
        $btInId = (int) collect($btRows)->firstWhere('bank_transaction_id', $inBtx['id'])['id'];
        $btOutId = (int) collect($btRows)->firstWhere('bank_transaction_id', $outBtx['id'])['id'];

        $draftGen = app(JournalDraftGenerator::class);
        TenantContext::setTenantId($orgId);
        $draftGen->generate(BusinessTransaction::findOrFail($btInId), $operator);
        $draftGen->generate(BusinessTransaction::findOrFail($btOutId), $operator);
        TenantContext::reset();

        $this->pgPost($approverToken, $orgId, "/api/v1/business-transactions/{$btInId}/approve-and-post")->assertStatus(200);
        $this->pgPost($approverToken, $orgId, "/api/v1/business-transactions/{$btOutId}/approve-and-post")->assertStatus(200);

        // 4. AR Invoice -> Issue -> Overpayment Allocation (1210 + 2200)
        $btId = (int) $this->pgPost($adminToken, $orgId, '/api/v1/billing-types', [
            'code' => "SPP-PG-{$suffix}",
            'name' => 'Iuran PG',
            'category' => 'routine',
            'billing_cycle' => 'monthly',
            'target_account_id' => $acc4100->id,
            'receivable_account_id' => $acc1210->id,
            'is_active' => true,
        ])->assertStatus(201)->json('data.id');

        $invId = (int) $this->pgPost($operatorToken, $orgId, '/api/v1/receivables', [
            'counterparty_id' => $school->id,
            'bank_account_id' => $giro304->id,
            'receivable_type' => 'school_fee',
            'billing_period' => '2026-07',
            'issue_date' => '2026-07-10',
            'due_date' => '2026-07-31',
            'items' => [['billing_type_id' => $btId, 'item_name' => 'SPP Juli PG', 'quantity' => 1, 'unit_price' => 1000000]],
        ])->assertStatus(201)->json('data.id');
        $this->pgPost($operatorToken, $orgId, "/api/v1/receivables/{$invId}/submit")->assertStatus(200);
        $this->pgPost($approverToken, $orgId, "/api/v1/receivables/{$invId}/approve")->assertStatus(200);
        $this->pgPost($approverToken, $orgId, "/api/v1/receivables/{$invId}/issue")->assertStatus(200);

        $verifiedBt = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $orgId,
            $giro304->id,
            '1200000.00',
            '2026-07-12',
            $school->id,
            'Transfer PG P146 E2E',
            $school->name
        );

        $rcpId = (int) $this->pgPost($operatorToken, $orgId, '/api/v1/payment-receipts', [
            'bank_transaction_id' => $verifiedBt->id,
            'counterparty_id' => $school->id,
            'payer_name' => $school->name,
        ])->assertStatus(201)->json('data.id');

        $this->pgPost($adminToken, $orgId, '/api/v1/receivable-allocations/overpayment', [
            'payment_receipt_id' => $rcpId,
            'invoice_id' => $invId,
            'allocation_date' => '2026-07-12',
        ], ['Idempotency-Key' => "idem-pg-over-{$suffix}"])->assertStatus(201);

        // 5. Fund 21xx Lifecycle (Allocate -> Commit -> Realize -> Return)
        $falId = (int) $this->pgPost($operatorToken, $orgId, '/api/v1/fund-allocations', [
            'fund_id' => $fund->id,
            'allocation_date' => '2026-07-13',
            'source_type' => 'cash_receipt',
            'bank_account_id' => $giro304->id,
            'allocated_amount' => '2000000.00',
            'description' => 'Alokasi PG E2E',
        ], ['Idempotency-Key' => "idem-pg-fal-{$suffix}"])->assertStatus(201)->json('data.id');
        $this->pgPost($operatorToken, $orgId, "/api/v1/fund-allocations/{$falId}/submit")->assertStatus(200);
        $this->pgPost($approverToken, $orgId, "/api/v1/fund-allocations/{$falId}/approve")->assertStatus(200);

        $frlId = (int) $this->pgPost($operatorToken, $orgId, '/api/v1/fund-realizations', [
            'fund_allocation_id' => $falId,
            'from_committed' => false,
            'realization_date' => '2026-07-15',
            'bank_account_id' => $giro304->id,
            'counterparty_id' => $school->id,
            'amount' => '800000.00',
            'description' => 'Realisasi PG E2E',
        ], ['Idempotency-Key' => "idem-pg-frl-{$suffix}"])->assertStatus(201)->json('data.id');
        $this->pgPost($operatorToken, $orgId, "/api/v1/fund-realizations/{$frlId}/submit")->assertStatus(200);
        $this->pgPost($approverToken, $orgId, "/api/v1/fund-realizations/{$frlId}/approve")->assertStatus(200);

        $frtId = (int) $this->pgPost($operatorToken, $orgId, '/api/v1/fund-returns', [
            'fund_realization_id' => $frlId,
            'return_date' => '2026-07-16',
            'bank_account_id' => $giro304->id,
            'counterparty_id' => $school->id,
            'amount' => '100000.00',
            'reason' => 'LPJ Sisa PG E2E',
        ], ['Idempotency-Key' => "idem-pg-frt-{$suffix}"])->assertStatus(201)->json('data.id');
        $this->pgPost($operatorToken, $orgId, "/api/v1/fund-returns/{$frtId}/submit")->assertStatus(200);
        $this->pgPost($approverToken, $orgId, "/api/v1/fund-returns/{$frtId}/approve")->assertStatus(200);

        // 6. Bank Reconciliation -> 12 Reports + Exports + Audit + Period Close
        $recId = (int) $this->pgPost($reconcilerToken, $orgId, '/api/v1/reconciliations', [
            'bank_account_id' => $giro308->id,
            'fiscal_period_id' => $periodId,
            'reconciliation_date' => '2026-07-31',
            'statement_opening_balance' => '0.00',
        ], ['Idempotency-Key' => "idem-pg-rec-{$suffix}"])->assertStatus(201)->json('data.id');

        $this->pgPost($reconcilerToken, $orgId, "/api/v1/reconciliations/{$recId}/auto-match")
            ->assertStatus(200)
            ->assertJsonPath('data.unexplained_difference', '0.00');
        $this->pgPost($reconcilerToken, $orgId, "/api/v1/reconciliations/{$recId}/submit")->assertStatus(200);
        $this->pgPost($approverToken, $orgId, "/api/v1/reconciliations/{$recId}/approve")->assertStatus(200);

        $this->pgGet($viewerToken, $orgId, "/api/v1/reports/balance-sheet?fiscal_period_id={$periodId}")
            ->assertStatus(200)
            ->assertJsonPath('summary.is_balanced', true);
        $this->pgGet($viewerToken, $orgId, "/api/v1/reports/cash-flow?fiscal_period_id={$periodId}")
            ->assertStatus(200)
            ->assertJsonPath('summary.is_reconciled_to_gl', true);
        $this->pgGet($viewerToken, $orgId, "/api/v1/reports/drill-down?fiscal_period_id={$periodId}&target_type=account&target_id={$acc1120->id}")
            ->assertStatus(200)
            ->assertJsonPath('account.ending_balance', '3500000.00');

        $this->app['auth']->forgetGuards();
        $pdfRes = $this->get('/api/v1/reports/'.ReportType::TRIAL_BALANCE->value."/export?format=pdf&fiscal_period_id={$periodId}", [
            'Authorization' => "Bearer {$viewerToken}",
            'X-Organization-ID' => (string) $orgId,
        ]);
        $pdfRes->assertStatus(200);
        $this->assertStringStartsWith('%PDF-1.', $pdfRes->getContent());

        $this->pgGet($auditorToken, $orgId, '/api/v1/audit-logs')->assertStatus(200);
        $this->pgPost($adminToken, $orgId, "/api/v1/fiscal-periods/{$periodId}/close")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'closed');

        // Verify post-close journal draft creation is rejected immediately (422 ClosedFiscalPeriodException)
        $this->pgPost($operatorToken, $orgId, '/api/v1/journal-entries', [
            'entry_date' => '2026-07-29',
            'entry_type' => 'adjustment',
            'description' => 'Draft post-close PG',
            'lines' => [
                ['account_id' => $acc1110->id, 'debit' => 50000, 'credit' => 0, 'bank_account_id' => $kasTunai->id],
                ['account_id' => $acc4100->id, 'debit' => 0, 'credit' => 50000],
            ],
        ])->assertStatus(422);
    }
}
