<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Reconciliation\Enums\BankReconciliationStatus;
use App\Domain\Reconciliation\Enums\ReconciliationEventType;
use App\Domain\Reconciliation\Enums\ReconciliationMatchStatus;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Models\ReconciliationEvent;
use App\Domain\Reconciliation\Models\ReconciliationItem;
use App\Domain\Reconciliation\Services\ReconciliationItemService;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Multi-Process & Dual-Connection Concurrency Suite (Subphase P10.8).
 *
 * Targets ONLY `maarif_keuangan_test` (strict DB name guard) and verifies:
 * - RSK-R02: 5 independent OS PHP processes racing to claim the SAME bank_transaction_id
 * - RSK-R03: 5 independent OS PHP processes racing to claim the SAME journal_line_id
 * - RSK-R10: 5 independent OS PHP processes racing to finalize (approveAndFinalize) the SAME reconciliation session
 * - RSK-R12: Dual-connection PostgreSQL FOR UPDATE contention between FiscalPeriod close & approveAndFinalize()
 */
class PostgreSqlReconciliationConcurrencyTest extends TestCase
{
    /** @var list<int> */
    private array $createdOrgIds = [];

    private function skipIfNotPostgreSql(): void
    {
        $expectedTestDb = env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        if ($expectedTestDb !== 'maarif_keuangan_test') {
            $this->fail("Safety guard: PostgreSql test may target ONLY maarif_keuangan_test (got {$expectedTestDb}).");
        }

        try {
            config([
                'database.default' => 'pgsql',
                'database.connections.pgsql.database' => $expectedTestDb,
            ]);
            DB::purge('pgsql');
            $conn = DB::connection('pgsql');
            if ($conn->getDriverName() !== 'pgsql') {
                $this->markTestSkipped('PostgreSQL connection is not active.');
            }
            $conn->select('SELECT 1');
            $actual = $conn->selectOne('SELECT current_database() AS db');
            if (! $actual || $actual->db !== 'maarif_keuangan_test') {
                $this->fail('Connected PostgreSQL database is not maarif_keuangan_test.');
            }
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

                if ($conn->getDatabaseName() === $expectedTestDb) {
                    $conn->statement('ALTER TABLE reconciliation_events DISABLE TRIGGER trg_reconciliation_events_immutable');
                    $conn->statement('ALTER TABLE reconciliation_items DISABLE TRIGGER trg_reconciliation_items_lock_on_completed');
                    try {
                        foreach ($this->createdOrgIds as $orgId) {
                            $conn->table('audit_logs')->where('organization_id', $orgId)->delete();
                            $conn->table('reconciliation_events')->where('organization_id', $orgId)->delete();
                            $conn->table('reconciliation_items')->where('organization_id', $orgId)->delete();
                            $conn->table('reconciliation_match_groups')->where('organization_id', $orgId)->delete();
                            $conn->table('reconciliations')->where('organization_id', $orgId)->delete();
                            $conn->table('bank_transactions')->where('organization_id', $orgId)->delete();
                            $conn->table('bank_raw_sources')->where('organization_id', $orgId)->delete();
                            $conn->table('bank_imports')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_entry_sources')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_lines')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_entries')->where('organization_id', $orgId)->delete();
                            $conn->table('bank_accounts')->where('organization_id', $orgId)->delete();
                            $conn->table('fiscal_periods')->where('organization_id', $orgId)->delete();
                            $conn->table('accounts')->where('organization_id', $orgId)->delete();
                            $conn->table('users')->where('organization_id', $orgId)->delete();
                            $conn->table('organizations')->where('id', $orgId)->delete();
                        }
                    } finally {
                        $conn->statement('ALTER TABLE reconciliation_items ENABLE TRIGGER trg_reconciliation_items_lock_on_completed');
                        $conn->statement('ALTER TABLE reconciliation_events ENABLE TRIGGER trg_reconciliation_events_immutable');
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
     * RSK-R02: 5 independent OS PHP processes race to approve 5 L4 manual match proposals
     * claiming the SAME bank_transaction_id simultaneously on live PostgreSQL 16.11.
     * EXACTLY 1 MUST succeed, 4 MUST be rejected cleanly!
     */
    public function test_rsk_r02_5_process_parallel_bank_transaction_match_race_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('rskr02');

        $btx = $this->createBankTx($f, '2026-03-10', BankTransactionDirection::IN, '1000000.00');
        $recon = app(ReconciliationSessionService::class)->create([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank']->id,
            'fiscal_period_id' => $f['period']->id,
        ], $f['maker']);

        $itemService = app(ReconciliationItemService::class);
        $itemIds = [];
        for ($i = 0; $i < 5; $i++) {
            $je = $this->postBankJournal($f, '2026-03-10', 'IN', '1000000.00', "RACE-BTX-{$i}");
            $jlId = (int) $je->lines->firstWhere('account_id', $f['acc1120']->id)->id;
            $item = $itemService->createManualMatch(
                reconciliationId: $recon->id,
                bankTransactionId: $btx->id,
                journalLineId: $jlId,
                actor: $f['maker'],
                evidence: "Proposal L4 paralel #{$i} memperebutkan bank_transaction sama"
            );
            $itemIds[] = $item->id;
        }

        $results = $this->runParallelWorkerAction(
            mode: 'approve_manual',
            orgId: (int) $f['org']->id,
            reconId: $recon->id,
            actorId: (int) $f['checker']->id,
            targets: $itemIds
        );

        $successes = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === true);
        $failures = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === false);

        $this->assertCount(1, $successes, 'EXACTLY 1 worker MUST win the bank_transaction_id match race.');
        $this->assertCount(4, $failures, 'EXACTLY 4 workers MUST fail cleanly without double-matching.');

        $activeMatchedCount = ReconciliationItem::withoutGlobalScopes()
            ->where('organization_id', $f['org']->id)
            ->where('bank_transaction_id', $btx->id)
            ->where('match_status', ReconciliationMatchStatus::MATCHED->value)
            ->count();
        $this->assertSame(1, $activeMatchedCount);
    }

    /**
     * RSK-R03: 5 independent OS PHP processes race to create an L3 aggregate match
     * claiming the SAME journal_line_id simultaneously on live PostgreSQL 16.11.
     * EXACTLY 1 MUST succeed, 4 MUST be rejected cleanly!
     */
    public function test_rsk_r03_5_process_parallel_journal_line_match_race_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('rskr03');

        $je = $this->postBankJournal($f, '2026-03-12', 'IN', '2000000.00', 'RACE-JL-TARGET');
        $jlId = (int) $je->lines->firstWhere('account_id', $f['acc1120']->id)->id;

        $recon = app(ReconciliationSessionService::class)->create([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank']->id,
            'fiscal_period_id' => $f['period']->id,
        ], $f['maker']);

        $btxPairs = [];
        for ($i = 0; $i < 5; $i++) {
            $btx1 = $this->createBankTx($f, '2026-03-12', BankTransactionDirection::IN, '1000000.00');
            $btx2 = $this->createBankTx($f, '2026-03-12', BankTransactionDirection::IN, '1000000.00');
            $btxPairs[] = [$btx1->id, $btx2->id];
        }

        $targets = array_map(fn (array $pair) => json_encode(['btx_ids' => $pair, 'jl_id' => $jlId]), $btxPairs);

        $results = $this->runParallelWorkerAction(
            mode: 'aggregate_match',
            orgId: (int) $f['org']->id,
            reconId: $recon->id,
            actorId: (int) $f['maker']->id,
            targets: $targets
        );

        $successes = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === true);
        $failures = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === false);

        $this->assertCount(1, $successes, 'EXACTLY 1 worker MUST win the journal_line_id match race.');
        $this->assertCount(4, $failures, 'EXACTLY 4 workers MUST fail cleanly without double-matching.');

        $winningGroupCount = ReconciliationItem::withoutGlobalScopes()
            ->where('organization_id', $f['org']->id)
            ->where('journal_line_id', $jlId)
            ->where('match_status', ReconciliationMatchStatus::MATCHED->value)
            ->distinct('match_group_id')
            ->count('match_group_id');
        $this->assertSame(1, $winningGroupCount);

        $activeMatchedCount = ReconciliationItem::withoutGlobalScopes()
            ->where('organization_id', $f['org']->id)
            ->where('journal_line_id', $jlId)
            ->where('match_status', ReconciliationMatchStatus::MATCHED->value)
            ->count();
        $this->assertSame(2, $activeMatchedCount);
    }

    /**
     * RSK-R10: 5 independent OS PHP processes race to finalize (approveAndFinalize)
     * the SAME pending_approval reconciliation session simultaneously on live PostgreSQL 16.11.
     * EXACTLY 1 MUST succeed, 4 MUST be rejected cleanly!
     */
    public function test_rsk_r10_5_process_parallel_finalization_race_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('rskr10');

        $btx = $this->createBankTx($f, '2026-03-15', BankTransactionDirection::IN, '1500000.00');
        $je = $this->postBankJournal($f, '2026-03-15', 'IN', '1500000.00', 'RACE-FIN');
        $jlId = (int) $je->lines->firstWhere('account_id', $f['acc1120']->id)->id;

        $sessionService = app(ReconciliationSessionService::class);
        $recon = $sessionService->create([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank']->id,
            'fiscal_period_id' => $f['period']->id,
        ], $f['maker']);

        $manual = app(ReconciliationItemService::class)->createManualMatch(
            $recon->id,
            $btx->id,
            $jlId,
            $f['maker'],
            'Match valid sebelum finalisasi paralel'
        );
        app(ReconciliationItemService::class)->approveManualMatch($recon->id, $manual->id, $f['checker']);
        $sessionService->submit($recon->id, $f['maker']);

        $results = $this->runParallelWorkerAction(
            mode: 'finalize',
            orgId: (int) $f['org']->id,
            reconId: $recon->id,
            actorId: (int) $f['checker']->id,
            targets: [1, 2, 3, 4, 5]
        );

        $successes = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === true);
        $failures = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === false);

        $this->assertCount(1, $successes, 'EXACTLY 1 worker MUST win approveAndFinalize race.');
        $this->assertCount(4, $failures, 'EXACTLY 4 workers MUST fail cleanly.');

        $recon->refresh();
        $this->assertSame(Reconciliation::STATUS_COMPLETED, $recon->status);
        $this->assertSame('0.00', (string) $recon->unexplained_difference);
        $this->assertSame(BankReconciliationStatus::RECONCILED, $btx->fresh()->reconciliation_status);
        $this->assertSame(
            1,
            ReconciliationEvent::withoutGlobalScopes()
                ->where('reconciliation_id', $recon->id)
                ->where('event_type', ReconciliationEventType::COMPLETED)
                ->count()
        );
    }

    /**
     * RSK-R12: Real dual-connection PostgreSQL FOR UPDATE lock contention between
     * FiscalPeriod close and ReconciliationSessionService::approveAndFinalize() (TOCTOU immunity).
     */
    public function test_rsk_r12_dual_connection_for_update_period_close_vs_reconciliation_finalize(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('rskr12');

        $btx = $this->createBankTx($f, '2026-03-18', BankTransactionDirection::IN, '900000.00');
        $je = $this->postBankJournal($f, '2026-03-18', 'IN', '900000.00', 'TOCTOU-R12');
        $jlId = (int) $je->lines->firstWhere('account_id', $f['acc1120']->id)->id;

        $sessionService = app(ReconciliationSessionService::class);
        $recon = $sessionService->create([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank']->id,
            'fiscal_period_id' => $f['period']->id,
        ], $f['maker']);

        $manual = app(ReconciliationItemService::class)->createManualMatch(
            $recon->id,
            $btx->id,
            $jlId,
            $f['maker'],
            'Match valid untuk uji lock period close'
        );
        app(ReconciliationItemService::class)->approveManualMatch($recon->id, $manual->id, $f['checker']);
        $sessionService->submit($recon->id, $f['maker']);

        // Connection 1 locks fiscal_periods FOR UPDATE (simulating FiscalPeriodService::closePeriod() in progress)
        $pdo = $this->openSeparatePdoConnection();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id FROM fiscal_periods WHERE id = ? FOR UPDATE');
        $stmt->execute([$f['period']->id]);

        try {
            // Connection 2 attempts approveAndFinalize with 250ms lock_timeout -> MUST hit SQLSTATE 55P03!
            DB::connection('pgsql')->statement("SET lock_timeout = '250ms'");
            try {
                $sessionService->approveAndFinalize($recon->id, $f['checker']);
                $this->fail('approveAndFinalize MUST block on fiscal_periods FOR UPDATE lock.');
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
        $sessionService->approveAndFinalize($recon->id, $f['checker']);
    }

    /**
     * Spawns N independent OS PHP worker processes synchronized via microtime barrier.
     *
     * @param  array<int, int|string>  $targets
     * @return list<array<string, mixed>>
     */
    private function runParallelWorkerAction(
        string $mode,
        int $orgId,
        int $reconId,
        int $actorId,
        array $targets
    ): array {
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
$mode = $argv[4];
$reconId = (int) $argv[5];
$actorId = (int) $argv[6];
$targetPayload = $argv[7];
$barrier = (float) $argv[8];
while (microtime(true) < $barrier) { usleep(5000); }
try {
    $actor = App\Models\User::withoutGlobalScopes()->findOrFail($actorId);
    if ($mode === 'approve_manual') {
        $item = app(App\Domain\Reconciliation\Services\ReconciliationItemService::class)
            ->approveManualMatch($reconId, (int) $targetPayload, $actor);
        echo json_encode(['ok' => true, 'item_id' => $item->id]);
    } elseif ($mode === 'aggregate_match') {
        $pair = json_decode($targetPayload, true);
        $btxIds = array_map('intval', $pair['btx_ids'] ?? []);
        $group = app(App\Domain\Reconciliation\Services\ReconciliationItemService::class)
            ->createAggregateMatch($reconId, $btxIds, [(int) $pair['jl_id']], $actor, 'Parallel race aggregate N:1');
        echo json_encode(['ok' => true, 'group_id' => $group->id]);
    } elseif ($mode === 'finalize') {
        $completed = app(App\Domain\Reconciliation\Services\ReconciliationSessionService::class)
            ->approveAndFinalize($reconId, $actor);
        echo json_encode(['ok' => true, 'status' => $completed->status]);
    } else {
        throw new InvalidArgumentException("Unknown mode {$mode}");
    }
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;

        $procs = [];
        $pipesList = [];
        foreach ($targets as $target) {
            $cmd = [
                PHP_BINARY, '-r', $workerCode,
                $basePath, $pgDb, (string) $orgId, $mode, (string) $reconId, (string) $actorId, (string) $target, (string) $startAt,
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
            $this->assertIsArray($decoded, "Reconciliation worker #{$idx} failed to return JSON. STDOUT={$stdout} STDERR={$stderr}");
            $results[] = $decoded;
        }

        return $results;
    }

    /**
     * @return array{
     *     org: Organization,
     *     maker: User,
     *     checker: User,
     *     acc1120: Account,
     *     acc4100: Account,
     *     bank: BankAccount,
     *     import: BankImport,
     *     period: FiscalPeriod
     * }
     */
    private function createIsolatedFixtures(string $tag): array
    {
        TenantContext::reset();
        $suffix = $tag.'-'.uniqid();

        $org = Organization::create([
            'name' => "Org P108 {$suffix}",
            'code' => "P108-{$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->createdOrgIds[] = (int) $org->id;

        $acc1120 = Account::create([
            'organization_id' => $org->id,
            'code' => '1120',
            'name' => 'Bank BRI Giro 308 P108',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $acc4100 = Account::create([
            'organization_id' => $org->id,
            'code' => '4100',
            'name' => 'Pendapatan Sumbangan P108',
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => "Maker P108 {$suffix}",
            'email' => "maker-{$suffix}@p108.test",
            'password' => bcrypt('secret'),
            'is_active' => true,
        ]);
        $checker = User::create([
            'organization_id' => $org->id,
            'name' => "Checker P108 {$suffix}",
            'email' => "checker-{$suffix}@p108.test",
            'password' => bcrypt('secret'),
            'is_active' => true,
        ]);

        $bank = BankAccount::create([
            'organization_id' => $org->id,
            'bank_name' => 'Bank BRI',
            'account_number' => 'P108-'.substr(md5($suffix), 0, 10),
            'account_name' => 'LP MAARIF P108',
            'account_type' => BankAccount::TYPE_GIRO,
            'account_id' => $acc1120->id,
            'is_active' => true,
        ]);

        $import = BankImport::create([
            'organization_id' => $org->id,
            'bank_account_id' => $bank->id,
            'filename' => "p108-{$suffix}.csv",
            'format' => 'csv',
            'file_hash' => hash('sha256', uniqid('p108-file-', true)),
            'status' => 'done',
            'imported_by' => $maker->id,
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

        return compact('org', 'maker', 'checker', 'acc1120', 'acc4100', 'bank', 'import', 'period');
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function createBankTx(array $f, string $date, BankTransactionDirection $dir, string $amount): BankTransaction
    {
        return BankTransaction::create([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank']->id,
            'bank_import_id' => $f['import']->id,
            'transaction_date' => $date,
            'value_date' => $date,
            'direction' => $dir,
            'amount' => $amount,
            'description' => "P108 {$dir->value} {$amount}",
            'fingerprint' => hash('sha256', uniqid('p108-btx-', true)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function postBankJournal(array $f, string $date, string $direction, string $amount, string $ref): JournalEntry
    {
        $jps = app(JournalPostingService::class);
        $draft = $jps->createDraft([
            'organization_id' => $f['org']->id,
            'entry_date' => $date,
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => $ref,
            'description' => "P108 JE {$ref}",
            'lines' => [
                ['account_id' => $f['acc1120']->id, 'debit' => $amount, 'credit' => '0.00', 'bank_account_id' => $f['bank']->id],
                ['account_id' => $f['acc4100']->id, 'debit' => '0.00', 'credit' => $amount],
            ],
        ], $f['maker']);

        return $jps->post($draft, $f['checker']);
    }
}
