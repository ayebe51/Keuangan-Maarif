<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundCommitment;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Fund\Services\FundService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Multi-Process & Dual-Connection Concurrency Suite (Subphase P9.8).
 *
 * Verifies real PostgreSQL row-level FOR UPDATE serialization and race-condition immunity for:
 * - RSK-F02: 5 independent OS PHP worker processes racing to disburse Rp 6M each from a Rp 10M allocation
 * - RSK-F14: 5 independent OS PHP worker processes racing to realize the SAME Rp 6.069M commitment
 * - RSK-F09: Real dual-connection FOR UPDATE TOCTOU serialization between FiscalPeriod close & realization approval
 */
class PostgreSqlFundConcurrencyTest extends TestCase
{
    /** @var list<int> */
    private array $createdOrgIds = [];

    private function skipIfNotPostgreSql(): void
    {
        try {
            config([
                'database.default' => 'pgsql',
                'database.connections.pgsql.database' => env('PG_TEST_DATABASE', 'maarif_keuangan_test'),
            ]);
            DB::purge('pgsql');
            if (DB::connection('pgsql')->getDriverName() !== 'pgsql') {
                $this->markTestSkipped('PostgreSQL connection is not active.');
            }
            DB::connection('pgsql')->select('SELECT 1');
        } catch (\Throwable $e) {
            $this->markTestSkipped('PostgreSQL server is not reachable: '.$e->getMessage());
        }
    }

    private function openSeparatePdoConnection(): \PDO
    {
        $cfg = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $cfg['host'] ?? '127.0.0.1',
            $cfg['port'] ?? 5432,
            $cfg['database'] ?? env('PG_TEST_DATABASE', 'maarif_keuangan_test')
        );

        return new \PDO($dsn, $cfg['username'] ?? 'maarif', $cfg['password'] ?? 'maarif_secret_2026', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if (! empty($this->createdOrgIds)) {
            try {
                $expectedTestDb = env('PG_TEST_DATABASE', 'maarif_keuangan_test');
                config([
                    'database.default' => 'pgsql',
                    'database.connections.pgsql.database' => $expectedTestDb,
                ]);
                DB::purge('pgsql');
                $conn = DB::connection('pgsql');

                // Safety guard: NEVER touch anything other than the dedicated test database
                if ($conn->getDatabaseName() === $expectedTestDb) {
                    $conn->statement('ALTER TABLE fund_ledger_entries DISABLE TRIGGER trg_fund_ledger_entries_immutable');
                    try {
                        foreach ($this->createdOrgIds as $orgId) {
                            $conn->table('audit_logs')->where('organization_id', $orgId)->delete();
                            $conn->table('fund_ledger_entries')->where('organization_id', $orgId)->delete();
                            $conn->table('fund_returns')->where('organization_id', $orgId)->delete();
                            $conn->table('fund_realizations')->where('organization_id', $orgId)->delete();
                            $conn->table('fund_commitments')->where('organization_id', $orgId)->delete();
                            $conn->table('fund_allocations')->where('organization_id', $orgId)->delete();
                            $conn->table('funds')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_entry_sources')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_lines')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_entries')->where('organization_id', $orgId)->delete();
                            $conn->table('business_transactions')->where('organization_id', $orgId)->delete();
                            $conn->table('bank_accounts')->where('organization_id', $orgId)->delete();
                            $conn->table('fiscal_periods')->where('organization_id', $orgId)->delete();
                            $conn->table('accounts')->where('organization_id', $orgId)->delete();
                            $conn->table('users')->where('organization_id', $orgId)->delete();
                            $conn->table('organizations')->where('id', $orgId)->delete();
                        }
                    } finally {
                        $conn->statement('ALTER TABLE fund_ledger_entries ENABLE TRIGGER trg_fund_ledger_entries_immutable');
                    }
                }
            } catch (\Throwable) {
                // Best-effort cleanup
            }
            $this->createdOrgIds = [];
        }

        parent::tearDown();
    }

    /**
     * @return array{
     *     org: Organization,
     *     maker: User,
     *     checker: User,
     *     bank: BankAccount,
     *     period: FiscalPeriod,
     *     fund: Fund,
     *     allocation: FundAllocation
     * }
     */
    private function createIsolatedFundFixtures(string $tag, string $allocatedAmount): array
    {
        TenantContext::reset();
        $suffix = $tag.'-'.uniqid();
        $org = Organization::create([
            'name' => "Org P98 {$suffix}",
            'code' => "P98-{$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->createdOrgIds[] = (int) $org->id;

        $acc1130 = Account::create([
            'organization_id' => $org->id,
            'code' => '1130',
            'name' => 'Bank BRI Giro 304',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $acc2110 = Account::create([
            'organization_id' => $org->id,
            'code' => '2110',
            'name' => 'Alokasi Operasional Modul',
            'account_type' => Account::TYPE_LIABILITY,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => "Maker P98 {$suffix}",
            'email' => "maker-{$suffix}@p98.test",
            'password' => bcrypt('secret'),
            'is_active' => true,
        ]);

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => "Checker P98 {$suffix}",
            'email' => "checker-{$suffix}@p98.test",
            'password' => bcrypt('secret'),
            'is_active' => true,
        ]);

        $bank = BankAccount::create([
            'organization_id' => $org->id,
            'bank_name' => 'Bank BRI Giro 304',
            'account_number' => 'P98-'.substr(md5($suffix), 0, 10),
            'account_name' => 'LP MAARIF P98',
            'branch' => 'Cilacap',
            'type' => 'giro',
            'account_id' => $acc1130->id,
            'is_active' => true,
        ]);

        $period = FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-03',
            'name' => 'Maret 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);

        TenantContext::setTenantId((int) $org->id);

        $fund = app(FundService::class)->createFund([
            'organization_id' => $org->id,
            'code' => 'MODUL-P98',
            'name' => 'Alokasi Ops Modul P98',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $acc2110->id,
        ], $checker);

        $allocService = app(FundAllocationService::class);
        $draft = $allocService->createDraft([
            'organization_id' => $org->id,
            'fund_id' => $fund->id,
            'allocation_date' => '2026-03-05',
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $bank->id,
            'allocated_amount' => $allocatedAmount,
            'description' => "Alokasi P98 {$tag}",
        ], $maker);
        $allocService->submit($draft->id, $maker);
        $allocation = $allocService->approveAndPost($draft->id, $checker);

        return compact('org', 'maker', 'checker', 'bank', 'period', 'fund', 'allocation');
    }

    /**
     * RSK-F02: 5 independent OS PHP processes race to approve 5 pending Rp 6.000.000 realizations
     * against the SAME Rp 10.000.000 FundAllocation simultaneously on live PostgreSQL 16.11.
     * EXACTLY 1 MUST succeed, 4 MUST reject cleanly, ZERO negative balance, Rp 0.00 GL discrepancy!
     */
    public function test_rsk_f02_5_process_parallel_fund_disbursement_race_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFundFixtures('rskf02', '10000000.00');

        $realizeService = app(FundRealizationService::class);
        $realizationIds = [];
        for ($i = 0; $i < 5; $i++) {
            $draft = $realizeService->createDraft([
                'organization_id' => $f['org']->id,
                'fund_allocation_id' => $f['allocation']->id,
                'from_committed' => false,
                'realization_date' => '2026-03-12',
                'bank_account_id' => $f['bank']->id,
                'amount' => '6000000.00',
                'description' => "Parallel Disbursement Worker #{$i}",
            ], $f['maker']);
            $realizeService->submit($draft->id, $f['maker']);
            $realizationIds[] = $draft->id;
        }

        $results = $this->runParallelRealizationApprovals(
            orgId: (int) $f['org']->id,
            realizationIds: $realizationIds,
            checkerId: (int) $f['checker']->id
        );

        $successes = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === true);
        $failures = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === false);

        $this->assertCount(1, $successes, 'EXACTLY 1 parallel worker MUST win the Rp 6M disbursement race on a Rp 10M allocation.');
        $this->assertCount(4, $failures, 'EXACTLY 4 parallel workers MUST fail cleanly without negative balance.');

        $f['allocation']->refresh();
        $this->assertSame('6000000.00', (string) $f['allocation']->disbursed_amount);
        $this->assertSame('4000000.00', $f['allocation']->available_amount);

        $postedCount = FundRealization::withoutGlobalScopes()
            ->where('organization_id', $f['org']->id)
            ->where('status', FundRealization::STATUS_POSTED)
            ->count();
        $this->assertSame(1, $postedCount);

        // Total posted journals: 1 allocation + 1 realization = 2
        $this->assertSame(2, JournalEntry::withoutGlobalScopes()->where('organization_id', $f['org']->id)->count());

        $recon = app(FundGlReconciliationService::class)->reconcile((int) $f['org']->id);
        $this->assertSame('BALANCED', $recon['reconciliation_status']);
        $this->assertSame('4000000.00', $recon['summary']['total_gl_control_balance']);
        $this->assertSame('0.00', $recon['summary']['total_discrepancy']);
    }

    /**
     * RSK-F14: 5 independent OS PHP processes race to realize the SAME Rp 6.069.000 active commitment
     * simultaneously on live PostgreSQL 16.11.
     * EXACTLY 1 MUST succeed, 4 MUST reject cleanly, ZERO double-spend, Rp 0.00 GL discrepancy!
     */
    public function test_rsk_f14_5_process_parallel_commitment_realization_race_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFundFixtures('rskf14', '25000000.00');

        $cmtService = app(FundCommitmentService::class);
        $cmt = $cmtService->createDraft([
            'organization_id' => $f['org']->id,
            'fund_allocation_id' => $f['allocation']->id,
            'commitment_date' => '2026-03-10',
            'committed_amount' => '6069000.00',
            'description' => 'Parallel Commitment Race FK2MI',
        ], $f['maker']);
        $cmt = $cmtService->approve($cmt->id, $f['checker']);

        $realizeService = app(FundRealizationService::class);
        $realizationIds = [];
        for ($i = 0; $i < 5; $i++) {
            $draft = $realizeService->createDraft([
                'organization_id' => $f['org']->id,
                'fund_allocation_id' => $f['allocation']->id,
                'fund_commitment_id' => $cmt->id,
                'from_committed' => true,
                'realization_date' => '2026-03-12',
                'bank_account_id' => $f['bank']->id,
                'amount' => '6069000.00',
                'description' => "Parallel Commitment Claim #{$i}",
            ], $f['maker']);
            $realizeService->submit($draft->id, $f['maker']);
            $realizationIds[] = $draft->id;
        }

        $results = $this->runParallelRealizationApprovals(
            orgId: (int) $f['org']->id,
            realizationIds: $realizationIds,
            checkerId: (int) $f['checker']->id
        );

        $successes = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === true);
        $failures = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === false);

        $this->assertCount(1, $successes, 'EXACTLY 1 parallel worker MUST realize the commitment.');
        $this->assertCount(4, $failures, 'EXACTLY 4 parallel workers MUST be rejected.');

        $cmt->refresh();
        $f['allocation']->refresh();
        $this->assertSame(FundCommitment::STATUS_REALIZED, $cmt->status);
        $this->assertSame('6069000.00', (string) $cmt->realized_amount);
        $this->assertSame('0.00', (string) $f['allocation']->committed_amount);
        $this->assertSame('6069000.00', (string) $f['allocation']->disbursed_amount);
        $this->assertSame('18931000.00', $f['allocation']->available_amount);

        $recon = app(FundGlReconciliationService::class)->reconcile((int) $f['org']->id);
        $this->assertSame('BALANCED', $recon['reconciliation_status']);
        $this->assertSame('18931000.00', $recon['summary']['total_gl_control_balance']);
        $this->assertSame('0.00', $recon['summary']['total_discrepancy']);
    }

    /**
     * RSK-F09: Real dual-connection PostgreSQL FOR UPDATE lock contention between
     * FiscalPeriod close and FundRealization approval (TOCTOU immunity).
     */
    public function test_rsk_f09_dual_connection_for_update_period_close_vs_fund_realization_approval(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFundFixtures('rskf09', '10000000.00');

        $realizeService = app(FundRealizationService::class);
        $frl = $realizeService->createDraft([
            'organization_id' => $f['org']->id,
            'fund_allocation_id' => $f['allocation']->id,
            'from_committed' => false,
            'realization_date' => '2026-03-20',
            'bank_account_id' => $f['bank']->id,
            'amount' => '2000000.00',
            'description' => 'TOCTOU Period Close vs Fund Realization',
        ], $f['maker']);
        $realizeService->submit($frl->id, $f['maker']);

        // Connection 1 locks fiscal_periods FOR UPDATE (simulating closePeriod() in progress)
        $pdo = $this->openSeparatePdoConnection();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id FROM fiscal_periods WHERE id = ? FOR UPDATE');
        $stmt->execute([$f['period']->id]);

        try {
            // Connection 2 attempts realization approval with 250ms lock_timeout -> MUST hit SQLSTATE 55P03!
            DB::connection('pgsql')->statement("SET lock_timeout = '250ms'");
            try {
                $realizeService->approveAndPost($frl->id, $f['checker']);
                $this->fail('FundRealization approval MUST wait on fiscal_periods FOR UPDATE lock.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('55P03', $e->getMessage());
            } finally {
                DB::connection('pgsql')->statement("SET lock_timeout = '0'");
            }

            // Connection 1 commits period close
            $upd = $pdo->prepare("UPDATE fiscal_periods SET status = 'closed', closed_at = NOW(), closed_by = ? WHERE id = ?");
            $upd->execute([$f['checker']->id, $f['period']->id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Immediately after close commits, Connection 2 MUST throw ClosedFiscalPeriodException
        $this->expectException(ClosedFiscalPeriodException::class);
        $realizeService->approveAndPost($frl->id, $f['checker']);
    }

    /**
     * Spawns N independent OS PHP worker processes synchronized via microtime barrier.
     *
     * @param  list<int>  $realizationIds
     * @return list<array<string, mixed>>
     */
    private function runParallelRealizationApprovals(int $orgId, array $realizationIds, int $checkerId): array
    {
        $pgDb = env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        $basePath = base_path();
        $startAt = microtime(true) + 1.0;

        $workerCode = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[6];
while (microtime(true) < $target) { usleep(5000); }
try {
    $checker = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[5]);
    $posted = app(App\Domain\Fund\Services\FundRealizationService::class)->approveAndPost((int) $argv[4], $checker);
    echo json_encode(['ok' => true, 'realization_id' => $posted->id, 'journal_id' => $posted->posted_journal_entry_id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;

        $procs = [];
        $pipesList = [];
        foreach ($realizationIds as $frlId) {
            $cmd = [
                PHP_BINARY, '-r', $workerCode,
                $basePath, $pgDb, (string) $orgId, (string) $frlId, (string) $checkerId, (string) $startAt,
            ];
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($proc);
            $procs[] = $proc;
            $pipesList[] = $pipes;
        }

        $results = [];
        foreach ($procs as $idx => $proc) {
            $stdout = stream_get_contents($pipesList[$idx][1]);
            $stderr = stream_get_contents($pipesList[$idx][2]);
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            proc_close($proc);

            $decoded = json_decode(trim((string) $stdout), true);
            $this->assertIsArray($decoded, "Fund worker #{$idx} failed to return JSON. STDOUT={$stdout} STDERR={$stderr}");
            $results[] = $decoded;
        }

        return $results;
    }
}
