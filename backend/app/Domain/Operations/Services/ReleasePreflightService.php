<?php

declare(strict_types=1);

namespace App\Domain\Operations\Services;

use App\Domain\Accounting\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Read-only release readiness preflight verifier for Phase 16 (GAP-P16-02).
 *
 * Inspects environment hardening, database schema/trigger/CHECK integrity,
 * active tenant & fiscal period readiness, GL trial balance parity (BCMath),
 * R14/L3 exclusion, queue/scheduler status, and PostgreSQL backup integrity.
 */
class ReleasePreflightService
{
    public function __construct(
        private readonly PostgresBackupService $backupService,
        private readonly PostgresRestoreDrillService $restoreDrillService,
    ) {}

    /**
     * Execute comprehensive read-only release preflight checks.
     *
     * @return array<string, mixed>
     */
    public function runPreflight(bool $strictProd = false, ?string $backupDir = null): array
    {
        $blockers = [];
        $warnings = [];

        $environment = $this->inspectEnvironment($strictProd, $blockers, $warnings);
        $database = $this->inspectDatabaseAndSchema($blockers);
        $tenantPeriod = $this->inspectTenantAndFiscalPeriod($blockers);
        $accounts = $this->inspectOperationalAccountHygiene($strictProd, $blockers, $warnings);
        $accounting = $this->inspectAccountingIntegrity($blockers);
        $queueScheduler = $this->inspectQueueAndScheduler($blockers, $warnings);
        $backup = $this->inspectBackupReadiness($backupDir, $blockers);

        $checks = [
            'app_key_configured' => (bool) $environment['app_key_configured'],
            'db_connected' => (bool) $database['connected'],
            'migrations_complete' => (bool) $database['migrations_ok'],
            'schema_constraints_intact' => (bool) $database['constraints_ok'],
            'active_organization_exists' => (int) $tenantPeriod['active_organizations_count'] >= 1,
            'open_fiscal_period_exists' => (int) $tenantPeriod['open_fiscal_periods_count'] >= 1,
            'trial_balance_balanced' => (bool) $accounting['trial_balance_balanced'],
            'r14_l3_clean' => (bool) $accounting['r14_l3_clean'],
            'queue_failed_zero' => (int) $queueScheduler['failed_jobs'] === 0,
            'backup_verified' => (bool) $backup['verified'],
        ];

        if ($strictProd) {
            $checks['strict_app_env_production'] = (bool) $environment['strict_checks']['app_env_production'];
            $checks['strict_app_debug_disabled'] = (bool) $environment['strict_checks']['app_debug_disabled'];
            $checks['strict_app_url_https'] = (bool) $environment['strict_checks']['app_url_https'];
            $checks['strict_pgsql_active'] = (bool) $environment['strict_checks']['pgsql_driver_active'];
            $checks['strict_sanctum_ttl_set'] = (bool) $environment['strict_checks']['sanctum_ttl_configured'];
            $checks['strict_cors_restricted'] = (bool) $environment['strict_checks']['cors_no_wildcard'];
            $checks['strict_structured_log'] = (bool) $environment['strict_checks']['structured_logging_active'];
            $checks['strict_no_default_passwords'] = (bool) $accounts['no_default_passwords'];
        }

        $ready = empty($blockers) && ! in_array(false, $checks, true);
        $status = $ready ? 'ready' : 'blocked';

        Log::channel('json_structured')->info('Release preflight executed', [
            'status' => $status,
            'strict_prod' => $strictProd,
            'blockers_count' => count($blockers),
            'warnings_count' => count($warnings),
        ]);

        return [
            'status' => $status,
            'strict_prod' => $strictProd,
            'checked_at' => CarbonImmutable::now()->toIso8601String(),
            'checks' => $checks,
            'blockers' => $blockers,
            'warnings' => $warnings,
            'details' => [
                'environment' => $environment,
                'database' => $database,
                'tenant_and_period' => $tenantPeriod,
                'account_hygiene' => $accounts,
                'accounting' => $accounting,
                'queue_and_scheduler' => $queueScheduler,
                'backup' => $backup,
            ],
        ];
    }

    /**
     * @param  array<int, string>  $blockers
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>
     */
    private function inspectEnvironment(bool $strictProd, array &$blockers, array &$warnings): array
    {
        $appEnv = (string) config('app.env', 'production');
        $appDebug = (bool) config('app.debug', false);
        $appUrl = (string) config('app.url', '');
        $appKeyConfigured = trim((string) config('app.key', '')) !== '';
        $dbDriver = DB::connection()->getDriverName();
        $sanctumExp = config('sanctum.expiration');
        $logChannel = (string) config('logging.default', 'stack');
        $queueConn = (string) config('queue.default', 'database');
        $corsOrigins = (array) config('cors.allowed_origins', []);

        if (! $appKeyConfigured) {
            $blockers[] = 'APP_KEY belum dikonfigurasi.';
        }

        $strictChecks = [
            'app_env_production' => $appEnv === 'production',
            'app_debug_disabled' => $appDebug === false,
            'app_url_https' => str_starts_with(strtolower($appUrl), 'https://'),
            'pgsql_driver_active' => $dbDriver === 'pgsql',
            'sanctum_ttl_configured' => is_int($sanctumExp) && $sanctumExp > 0,
            'cors_no_wildcard' => ! empty($corsOrigins) && ! in_array('*', $corsOrigins, true),
            'structured_logging_active' => $logChannel === 'json_structured',
        ];

        $strictMessages = [
            'app_env_production' => "APP_ENV harus 'production' pada mode strict-prod (saat ini: '{$appEnv}').",
            'app_debug_disabled' => 'APP_DEBUG harus false pada mode strict-prod.',
            'app_url_https' => "APP_URL harus menggunakan skema https:// pada mode strict-prod (saat ini: '{$appUrl}').",
            'pgsql_driver_active' => "Driver database harus 'pgsql' pada mode strict-prod (saat ini: '{$dbDriver}').",
            'sanctum_ttl_configured' => 'SANCTUM_TOKEN_EXPIRATION harus bernilai > 0 menit pada mode strict-prod.',
            'cors_no_wildcard' => 'CORS_ALLOWED_ORIGINS tidak boleh kosong atau wildcard (*) pada mode strict-prod.',
            'structured_logging_active' => "LOG_CHANNEL harus 'json_structured' pada mode strict-prod (saat ini: '{$logChannel}').",
        ];

        foreach ($strictChecks as $key => $passed) {
            if (! $passed) {
                if ($strictProd) {
                    $blockers[] = $strictMessages[$key];
                } else {
                    $warnings[] = $strictMessages[$key];
                }
            }
        }

        return [
            'app_env' => $appEnv,
            'app_debug' => $appDebug,
            'app_url' => $appUrl,
            'app_key_configured' => $appKeyConfigured,
            'db_driver' => $dbDriver,
            'sanctum_expiration_minutes' => $sanctumExp,
            'log_channel' => $logChannel,
            'queue_connection' => $queueConn,
            'cors_allowed_origins' => array_values($corsOrigins),
            'strict_checks' => $strictChecks,
        ];
    }

    /**
     * @param  array<int, string>  $blockers
     * @return array<string, mixed>
     */
    private function inspectDatabaseAndSchema(array &$blockers): array
    {
        try {
            $conn = DB::connection();
            $conn->selectOne('SELECT 1 AS ok');
            $driver = $conn->getDriverName();
            $migrationsCount = (int) $conn->table('migrations')->count();
            $migrationsOk = $migrationsCount >= 56;

            if (! $migrationsOk) {
                $blockers[] = "Jumlah migrasi belum mencapai baseline Phase 15 (>= 56): {$migrationsCount}.";
            }

            if ($driver === 'pgsql') {
                $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
                $tablesCount = (int) ($conn->selectOne(
                    "SELECT COUNT(*) AS cnt FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'"
                )->cnt ?? 0);
                $triggers = $conn->select(
                    "SELECT tgenabled FROM pg_trigger t JOIN pg_class cl ON t.tgrelid = cl.oid JOIN pg_namespace n ON cl.relnamespace = n.oid WHERE n.nspname = 'public' AND NOT t.tgisinternal"
                );
                $enabledTriggers = count(array_filter($triggers, fn (object $t) => $t->tgenabled === 'O'));
                $disabledTriggers = count($triggers) - $enabledTriggers;
                $checksCount = (int) ($conn->selectOne(
                    "SELECT COUNT(*) AS cnt FROM pg_constraint con JOIN pg_namespace n ON con.connamespace = n.oid WHERE n.nspname = 'public' AND con.contype = 'c'"
                )->cnt ?? 0);

                $constraintsOk = $tablesCount >= 56 && $enabledTriggers >= 8 && $disabledTriggers === 0 && $checksCount >= 114;
                if (! $constraintsOk) {
                    $blockers[] = "Integritas skema PostgreSQL tidak lengkap (tables={$tablesCount}, enabled_triggers={$enabledTriggers}, disabled_triggers={$disabledTriggers}, checks={$checksCount}).";
                }

                return [
                    'connected' => true,
                    'driver' => $driver,
                    'database' => $currentDb,
                    'tables_count' => $tablesCount,
                    'migrations_count' => $migrationsCount,
                    'migrations_ok' => $migrationsOk,
                    'enabled_triggers_count' => $enabledTriggers,
                    'disabled_triggers_count' => $disabledTriggers,
                    'check_constraints_count' => $checksCount,
                    'constraints_ok' => $constraintsOk,
                ];
            }

            // SQLite / test driver fallback: inspect schema tables without PG catalog queries
            $tablesCount = (int) ($conn->selectOne(
                "SELECT COUNT(*) AS cnt FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
            )->cnt ?? 0);
            $constraintsOk = $tablesCount >= 56;
            if (! $constraintsOk) {
                $blockers[] = "Jumlah tabel skema belum mencapai baseline (>= 56): {$tablesCount}.";
            }

            return [
                'connected' => true,
                'driver' => $driver,
                'database' => (string) config("database.connections.{$driver}.database", ''),
                'tables_count' => $tablesCount,
                'migrations_count' => $migrationsCount,
                'migrations_ok' => $migrationsOk,
                'enabled_triggers_count' => null,
                'disabled_triggers_count' => null,
                'check_constraints_count' => null,
                'constraints_ok' => $constraintsOk,
            ];
        } catch (Throwable $e) {
            $blockers[] = 'Koneksi atau inspeksi database gagal: '.$e->getMessage();

            return [
                'connected' => false,
                'driver' => DB::getDefaultConnection(),
                'migrations_count' => 0,
                'migrations_ok' => false,
                'constraints_ok' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param  array<int, string>  $blockers
     * @return array<string, mixed>
     */
    private function inspectTenantAndFiscalPeriod(array &$blockers): array
    {
        $activeOrgs = (int) DB::table('organizations')->where('is_active', true)->count();
        $openPeriods = (int) DB::table('fiscal_periods')->where('status', 'open')->count();
        $orgCodes = DB::table('organizations')->where('is_active', true)->orderBy('code')->pluck('code')->all();

        if ($activeOrgs < 1) {
            $blockers[] = 'Tidak ada organisasi aktif di tabel organizations.';
        }
        if ($openPeriods < 1) {
            $blockers[] = 'Tidak ada periode fiskal berstatus open.';
        }

        return [
            'active_organizations_count' => $activeOrgs,
            'active_organization_codes' => $orgCodes,
            'open_fiscal_periods_count' => $openPeriods,
        ];
    }

    /**
     * Detect active users still carrying well-known seeded/default passwords.
     *
     * @param  array<int, string>  $blockers
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>
     */
    private function inspectOperationalAccountHygiene(bool $strictProd, array &$blockers, array &$warnings): array
    {
        $weakCandidates = ['password123', 'password', '12345678'];
        $activeUsers = DB::table('users')
            ->where('is_active', true)
            ->select(['id', 'email', 'password'])
            ->get();

        $weakEmails = [];
        foreach ($activeUsers as $user) {
            $hash = (string) ($user->password ?? '');
            if ($hash === '') {
                continue;
            }
            foreach ($weakCandidates as $candidate) {
                if (Hash::check($candidate, $hash)) {
                    $weakEmails[] = (string) $user->email;
                    break;
                }
            }
        }

        $noDefaultPasswords = count($weakEmails) === 0;
        if (! $noDefaultPasswords) {
            $msg = 'Terdapat '.count($weakEmails).' akun aktif yang masih memakai kata sandi bawaan/lemah ('.implode(', ', $weakEmails).'). Wajib rotasi kata sandi sebelum go-live produksi.';
            if ($strictProd) {
                $blockers[] = $msg;
            } else {
                $warnings[] = $msg;
            }
        }

        return [
            'active_users_count' => $activeUsers->count(),
            'weak_default_password_count' => count($weakEmails),
            'weak_default_password_emails' => $weakEmails,
            'no_default_passwords' => $noDefaultPasswords,
        ];
    }

    /**
     * @param  array<int, string>  $blockers
     * @return array<string, mixed>
     */
    private function inspectAccountingIntegrity(array &$blockers): array
    {
        $postedJournalsCount = (int) DB::table('journal_entries')->where('status', 'posted')->count();

        $totalDebit = '0.00';
        $totalCredit = '0.00';
        $cursor = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.status', 'posted')
            ->select(['jl.debit', 'jl.credit'])
            ->cursor();

        foreach ($cursor as $line) {
            $totalDebit = bcadd($totalDebit, Money::of($line->debit ?? '0.00')->getAmount(), 2);
            $totalCredit = bcadd($totalCredit, Money::of($line->credit ?? '0.00')->getAmount(), 2);
        }

        $variance = bcsub($totalDebit, $totalCredit, 2);
        $balanced = bccomp($variance, '0.00', 2) === 0;
        if (! $balanced) {
            $blockers[] = "Trial Balance tidak seimbang (varians {$variance}).";
        }

        $r14Needle = '%'.'RINCIAN'.' '.'MAKMUR'.'%';
        $r14Matches = 0;
        $r14Matches += (int) DB::table('accounts')->whereRaw('UPPER(name) LIKE ?', [$r14Needle])->count();
        $r14Matches += (int) DB::table('funds')->whereRaw('UPPER(name) LIKE ?', [$r14Needle])->count();
        $r14Matches += (int) DB::table('bank_imports')->whereRaw('UPPER(filename) LIKE ?', [$r14Needle])->count();
        $r14Matches += (int) DB::table('bank_transactions')->whereRaw("UPPER(COALESCE(description, '')) LIKE ?", [$r14Needle])->count();

        $r14Clean = $r14Matches === 0;
        if (! $r14Clean) {
            $blockers[] = "Ditemukan {$r14Matches} baris terlarang RINCIAN MAKMUR (R14/L3).";
        }

        return [
            'posted_journal_entries_count' => $postedJournalsCount,
            'posted_total_debit' => $totalDebit,
            'posted_total_credit' => $totalCredit,
            'trial_balance_variance' => $variance,
            'trial_balance_balanced' => $balanced,
            'r14_l3_matches' => $r14Matches,
            'r14_l3_clean' => $r14Clean,
        ];
    }

    /**
     * @param  array<int, string>  $blockers
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>
     */
    private function inspectQueueAndScheduler(array &$blockers, array &$warnings): array
    {
        $pendingJobs = (int) DB::table('jobs')->count();
        $failedJobs = (int) DB::table('failed_jobs')->count();

        if ($failedJobs > 0) {
            $blockers[] = "Terdapat {$failedJobs} entri pada failed_jobs yang belum ditangani.";
        }

        $scheduledCommands = [];
        try {
            $schedule = app(Schedule::class);
            foreach ($schedule->events() as $event) {
                $cmd = (string) ($event->command ?? $event->description ?? '');
                if ($cmd !== '') {
                    $scheduledCommands[] = $cmd;
                }
            }
        } catch (Throwable) {
            // Schedule inspection best-effort
        }

        $joined = implode(' | ', $scheduledCommands);
        $hasBackupSchedule = str_contains($joined, 'maarif:db:backup');
        $hasQueuePruneSchedule = str_contains($joined, 'maarif:queue:prune-failed');
        if (! $hasBackupSchedule || ! $hasQueuePruneSchedule) {
            $warnings[] = 'Jadwal cron Laravel untuk backup harian atau queue prune belum terbaca di instance runtime saat ini.';
        }

        return [
            'pending_jobs' => $pendingJobs,
            'failed_jobs' => $failedJobs,
            'backup_schedule_registered' => $hasBackupSchedule,
            'queue_prune_schedule_registered' => $hasQueuePruneSchedule,
        ];
    }

    /**
     * @param  array<int, string>  $blockers
     * @return array<string, mixed>
     */
    private function inspectBackupReadiness(?string $backupDir, array &$blockers): array
    {
        $targetDir = rtrim($backupDir ?? (string) config('backup.directory', storage_path('app/private/backups/postgresql')), '\\/');

        try {
            $latestDump = $this->restoreDrillService->findLatestBackup($targetDir);
            $verification = $this->backupService->verifyBackup($latestDump);
            if (! $verification['valid']) {
                $blockers[] = 'Backup PostgreSQL terbaru gagal verifikasi SHA-256: '.$verification['reason'];
            }

            $manifest = is_array($verification['manifest']) ? $verification['manifest'] : [];

            return [
                'directory' => $targetDir,
                'latest_backup_found' => true,
                'latest_dump_filename' => basename($latestDump),
                'created_at' => (string) ($manifest['created_at'] ?? ''),
                'size_bytes' => (int) ($manifest['size_bytes'] ?? 0),
                'sha256' => $verification['sha256'],
                'verified' => (bool) $verification['valid'],
                'reason' => $verification['reason'],
            ];
        } catch (Throwable $e) {
            $blockers[] = 'Backup PostgreSQL terbaru belum tersedia atau tidak valid: '.$e->getMessage();

            return [
                'directory' => $targetDir,
                'latest_backup_found' => false,
                'verified' => false,
                'reason' => $e->getMessage(),
            ];
        }
    }
}
