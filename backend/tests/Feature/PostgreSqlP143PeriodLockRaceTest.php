<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Period Close vs Concurrent Post Race Suite (Subphase P14.3 — SEC-P14-12).
 *
 * Verifies real PostgreSQL row-level SELECT ... FOR UPDATE serialization on `fiscal_periods`:
 * 1. Dual-connection deterministic lock proof (SQLSTATE 55P03 while closePeriod holds row lock).
 * 2. Real 2-process OS PHP parallel race (closePeriod vs JournalPostingService::post) across 3 rounds
 *    ensuring ZERO deadlocks and strict invariant: no journal can ever be posted after period close.
 */
class PostgreSqlP143PeriodLockRaceTest extends TestCase
{
    /** @var list<int> */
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
                $currentDb = $conn->selectOne('SELECT current_database() AS db')->db ?? '';

                if ($currentDb === 'maarif_keuangan_test') {
                    PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn) {
                        foreach ($this->tempOrgIds as $orgId) {
                            foreach ([
                                'audit_logs',
                                'journal_entry_sources',
                                'journal_lines',
                                'journal_entries',
                                'journal_sequences',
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
                fwrite(STDERR, 'P14.3 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }
            $this->tempOrgIds = [];
        }

        parent::tearDown();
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

    public function test_sec_p14_12_live_postgresql_period_close_vs_concurrent_journal_post_race(): void
    {
        $pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        if ($pgTestDb !== 'maarif_keuangan_test') {
            $this->markTestSkipped("Refusing live PG test on non-test DB '{$pgTestDb}'.");
        }

        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $pgTestDb);
        DB::purge('pgsql');
        DB::reconnect('pgsql');

        $currentDb = DB::connection('pgsql')->selectOne('SELECT current_database() AS db')->db ?? '';
        $this->assertSame('maarif_keuangan_test', $currentDb);

        $suffix = bin2hex(random_bytes(4));
        TenantContext::setBypassScoping(true);

        $org = Organization::create([
            'code' => "P143-RACE-{$suffix}",
            'name' => "P143 Race Org {$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgIds[] = (int) $org->id;

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'Race Maker',
            'email' => "p143.maker.{$suffix}@test.local",
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'Race Checker',
            'email' => "p143.checker.{$suffix}@test.local",
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);

        $period = FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-08',
            'name' => 'Agustus 2026 Race',
            'period_type' => 'monthly',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);

        $cash = Account::create([
            'organization_id' => $org->id,
            'code' => '1110',
            'name' => 'Kas Race',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $rev = Account::create([
            'organization_id' => $org->id,
            'code' => '4100',
            'name' => 'Pendapatan Race',
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        TenantContext::setBypassScoping(false);
        TenantContext::setTenantId((int) $org->id);

        $postingService = app(JournalPostingService::class);
        $periodService = app(FiscalPeriodService::class);

        // =====================================================================
        // PART A: Deterministic Dual-Connection FOR UPDATE Contention Proof
        // =====================================================================
        $draftA = $postingService->createDraft([
            'organization_id' => $org->id,
            'entry_date' => '2026-08-15',
            'description' => 'Part A Lock Contention Draft',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => '50000.00', 'credit' => '0.00'],
                ['account_id' => $rev->id, 'debit' => '0.00', 'credit' => '50000.00'],
            ],
        ], $maker);

        $pdo = $this->openSeparatePdoConnection();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id FROM fiscal_periods WHERE id = ? FOR UPDATE');
        $stmt->execute([$period->id]);

        try {
            DB::connection('pgsql')->statement("SET lock_timeout = '250ms'");
            try {
                $postingService->post($draftA, $checker);
                $this->fail('JournalPostingService::post() MUST block on fiscal_periods FOR UPDATE lock.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('55P03', $e->getMessage());
            } finally {
                DB::connection('pgsql')->statement("SET lock_timeout = '0'");
            }

            $upd = $pdo->prepare("UPDATE fiscal_periods SET status = 'closed', closed_at = NOW(), closed_by = ? WHERE id = ?");
            $upd->execute([$checker->id, $period->id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Immediately after close commits, post() MUST reject with ClosedFiscalPeriodException
        try {
            $postingService->post($draftA->fresh(), $checker);
            $this->fail('JournalPostingService::post() MUST fail after period closed.');
        } catch (ClosedFiscalPeriodException $e) {
            $this->assertSame(JournalEntry::STATUS_DRAFT, $draftA->fresh()->status);
        }

        // =====================================================================
        // PART B: Real 2-Process Parallel OS Race (closePeriod vs post) x 3 Rounds
        // =====================================================================
        for ($round = 1; $round <= 3; $round++) {
            $periodService->reopenPeriod($period->fresh(), $checker, "Reopen for P14.3 race round #{$round}");

            $raceDraft = $postingService->createDraft([
                'organization_id' => $org->id,
                'entry_date' => '2026-08-20',
                'description' => "Parallel Race Draft Round #{$round}",
                'lines' => [
                    ['account_id' => $cash->id, 'debit' => '75000.00', 'credit' => '0.00'],
                    ['account_id' => $rev->id, 'debit' => '0.00', 'credit' => '75000.00'],
                ],
            ], $maker);

            [$closeResult, $postResult] = $this->runCloseVsPostParallelRace(
                orgId: (int) $org->id,
                periodId: (int) $period->id,
                draftId: (int) $raceDraft->id,
                checkerId: (int) $checker->id
            );

            // Neither process may hit a PostgreSQL deadlock (40P01)
            $this->assertStringNotContainsString('40P01', (string) ($closeResult['message'] ?? ''), "Deadlock in close worker round #{$round}");
            $this->assertStringNotContainsString('40P01', (string) ($postResult['message'] ?? ''), "Deadlock in post worker round #{$round}");

            // Close worker MUST succeed cleanly
            $this->assertTrue(
                (bool) ($closeResult['ok'] ?? false),
                "Close worker must succeed in round #{$round}: ".json_encode($closeResult)
            );

            $period->refresh();
            $raceDraft->refresh();
            $this->assertSame(FiscalPeriod::STATUS_CLOSED, $period->status);

            if (($postResult['ok'] ?? false) === true) {
                // Post acquired lock BEFORE close committed
                $this->assertSame(JournalEntry::STATUS_POSTED, $raceDraft->status);
                $this->assertNotNull($raceDraft->posted_at);
                $this->assertNotNull($period->closed_at);
                $this->assertLessThanOrEqual(
                    $period->closed_at->getTimestamp() + 1,
                    $raceDraft->posted_at->getTimestamp(),
                    "Posted journal timestamp must precede or equal close timestamp in round #{$round}."
                );
            } else {
                // Close acquired lock FIRST -> post MUST have failed with ClosedFiscalPeriodException
                $this->assertSame(
                    ClosedFiscalPeriodException::class,
                    $postResult['exception'] ?? null,
                    "Post worker failed with unexpected exception in round #{$round}: ".json_encode($postResult)
                );
                $this->assertSame(JournalEntry::STATUS_DRAFT, $raceDraft->status);
                $this->assertNull($raceDraft->posted_at);
            }

            // After round ends with period CLOSED, any further post attempt MUST fail
            try {
                if ($raceDraft->isDraft()) {
                    $postingService->post($raceDraft, $checker);
                    $this->fail("Post MUST stay blocked on closed period after round #{$round}.");
                }
            } catch (ClosedFiscalPeriodException) {
                $this->assertTrue(true);
            }
        }
    }

    /**
     * Spawns 2 OS PHP processes synchronized via microtime barrier:
     * - Worker 0: FiscalPeriodService::closePeriod()
     * - Worker 1: JournalPostingService::post()
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function runCloseVsPostParallelRace(int $orgId, int $periodId, int $draftId, int $checkerId): array
    {
        $pgDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        $basePath = base_path();
        $startAt = microtime(true) + 0.8;

        $workerCode = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$mode = $argv[4];
$targetId = (int) $argv[5];
$checkerId = (int) $argv[6];
$startAt = (float) $argv[7];
while (microtime(true) < $startAt) { usleep(2000); }
try {
    $checker = App\Models\User::withoutGlobalScopes()->findOrFail($checkerId);
    if ($mode === 'close') {
        $period = App\Domain\Accounting\Models\FiscalPeriod::withoutGlobalScopes()->findOrFail($targetId);
        $closed = app(App\Domain\Accounting\Services\FiscalPeriodService::class)->closePeriod($period, $checker);
        echo json_encode(['ok' => true, 'mode' => 'close', 'status' => $closed->status]);
    } else {
        $entry = App\Domain\Accounting\Models\JournalEntry::withoutGlobalScopes()->findOrFail($targetId);
        $posted = app(App\Domain\Accounting\Services\JournalPostingService::class)->post($entry, $checker);
        echo json_encode(['ok' => true, 'mode' => 'post', 'status' => $posted->status, 'journal_id' => $posted->id]);
    }
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'mode' => $mode, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;

        $jobs = [
            ['close', $periodId],
            ['post', $draftId],
        ];

        $procs = [];
        $pipesList = [];
        foreach ($jobs as [$mode, $targetId]) {
            $cmd = [
                PHP_BINARY, '-r', $workerCode,
                $basePath, $pgDb, (string) $orgId, $mode, (string) $targetId, (string) $checkerId, (string) $startAt,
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
            $this->assertIsArray($decoded, "P14.3 worker #{$idx} failed to return JSON. STDOUT={$stdout} STDERR={$stderr}");
            $results[] = $decoded;
        }

        return [$results[0], $results[1]];
    }
}
