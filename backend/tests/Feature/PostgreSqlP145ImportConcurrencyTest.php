<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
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

class PostgreSqlP145ImportConcurrencyTest extends TestCase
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
                            foreach ([
                                'audit_logs',
                                'bank_transactions',
                                'bank_raw_sources',
                                'bank_imports',
                                'bank_accounts',
                                'accounts',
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
                fwrite(STDERR, 'P14.5 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }
            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    public function test_sec_p14_17b_live_postgresql_parallel_upload_race_and_partial_unique_index(): void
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

        // Verify partial unique index uk_bank_imports_org_acc_hash_active exists on PG
        $indexes = collect($conn->select("SELECT indexname FROM pg_indexes WHERE tablename = 'bank_imports'"))
            ->pluck('indexname')
            ->all();
        $this->assertContains('uk_bank_imports_org_acc_hash_active', $indexes);

        $suffix = bin2hex(random_bytes(4));
        TenantContext::setBypassScoping(true);

        $org = Organization::create([
            'code' => "P145-PG-{$suffix}",
            'name' => "P145 Concurrency Org {$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgIds[] = (int) $org->id;

        $user = User::create([
            'organization_id' => $org->id,
            'name' => 'P145 Importer',
            'email' => "p145.importer.{$suffix}@test.local",
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);

        $glAccount = Account::create([
            'organization_id' => $org->id,
            'code' => '1120',
            'name' => 'Bank BRI Giro P145',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $bankAccount = BankAccount::create([
            'organization_id' => $org->id,
            'account_id' => $glAccount->id,
            'bank_name' => 'Bank BRI',
            'account_number' => "0106-P145-{$suffix}",
            'account_name' => 'LP Maarif P145 Test',
            'type' => 'giro',
            'is_active' => true,
        ]);

        $csvPath = sys_get_temp_dir().DIRECTORY_SEPARATOR."p145_conc_{$suffix}.csv";
        file_put_contents($csvPath, implode("\n", [
            'Tanggal;Keterangan;Debet;Kredit;Saldo',
            '2026-07-10;Setoran SPP Parallel 1;;1.000.000,00;1.000.000,00',
            '2026-07-11;Biaya Materai Parallel 2;10.000,00;;990.000,00',
        ]));
        $this->tempFiles[] = $csvPath;
        $fileHash = hash_file('sha256', $csvPath);

        // Spawn 3 concurrent PHP worker processes importing the exact same file simultaneously
        $workerScript = sys_get_temp_dir().DIRECTORY_SEPARATOR."p145_worker_{$suffix}.php";
        $this->tempFiles[] = $workerScript;
        $backendRoot = str_replace('\\', '/', base_path());
        $safeCsvPath = str_replace('\\', '/', $csvPath);

        $scriptCode = <<<PHP
<?php
require '{$backendRoot}/vendor/autoload.php';
\$app = require '{$backendRoot}/bootstrap/app.php';
\$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => 'maarif_keuangan_test']);
Illuminate\Support\Facades\DB::purge('pgsql');
Illuminate\Support\Facades\DB::reconnect('pgsql');
\$startAt = (float) \$argv[1];
while (microtime(true) < \$startAt) {
    usleep(1000);
}
\$user = App\Models\User::findOrFail({$user->id});
App\Domain\Organization\Services\TenantContext::setTenantId({$org->id});
try {
    \$import = app(App\Domain\Bank\Services\BankImportService::class)->importFile('{$safeCsvPath}', {$bankAccount->id}, \$user);
    echo json_encode(['status' => 'imported', 'id' => \$import->id, 'rows' => \$import->imported_rows]);
} catch (App\Domain\Bank\Exceptions\DuplicateImportException \$e) {
    echo json_encode(['status' => 'duplicate']);
} catch (Throwable \$e) {
    echo json_encode(['status' => 'error', 'class' => get_class(\$e), 'msg' => \$e->getMessage()]);
}
PHP;
        file_put_contents($workerScript, $scriptCode);

        $startAt = sprintf('%.6f', microtime(true) + 0.6);
        $procs = [];
        $pipesList = [];
        for ($i = 0; $i < 3; $i++) {
            $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg($workerScript).' '.escapeshellarg($startAt);
            $spec = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open($cmd, $spec, $pipes, $backendRoot);
            $this->assertIsResource($proc);
            fclose($pipes[0]);
            $procs[] = $proc;
            $pipesList[] = $pipes;
        }

        $outcomes = [];
        foreach ($procs as $idx => $proc) {
            $stdout = stream_get_contents($pipesList[$idx][1]);
            $stderr = stream_get_contents($pipesList[$idx][2]);
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            $exit = proc_close($proc);
            $decoded = json_decode(trim((string) $stdout), true);
            $this->assertIsArray($decoded, "Worker #{$idx} failed (exit {$exit}): stdout={$stdout} stderr={$stderr}");
            $outcomes[] = $decoded['status'];
        }

        sort($outcomes);
        $this->assertSame(['duplicate', 'duplicate', 'imported'], $outcomes);

        // Database must hold strictly 1 active import batch and 2 unique transactions
        $this->assertSame(1, BankImport::withoutGlobalScopes()->where('organization_id', $org->id)->count());
        $this->assertSame(2, BankTransaction::withoutGlobalScopes()->where('organization_id', $org->id)->count());

        // Direct DB constraint check: raw SQL duplicate insert with allow_duplicate_override=false violates 23505
        $rawDuplicateRejected = false;
        try {
            $conn->table('bank_imports')->insert([
                'organization_id' => $org->id,
                'bank_account_id' => $bankAccount->id,
                'imported_by' => $user->id,
                'filename' => 'raw_race.csv',
                'file_hash' => $fileHash,
                'format' => 'csv',
                'mapping_version' => 'bri_v1',
                'status' => 'done',
                'allow_duplicate_override' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $this->assertSame('23505', $sqlState);
            $rawDuplicateRejected = true;
        }
        $this->assertTrue($rawDuplicateRejected, 'Expected PostgreSQL partial unique index 23505 on raw duplicate bank_imports insert.');
    }
}
