<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Operations\Services\ReleasePreflightService;
use Illuminate\Console\Command;

class ReleasePreflightCommand extends Command
{
    protected $signature = 'maarif:release:preflight
        {--strict-prod : Paksa validasi ketat parameter produksi (APP_ENV=production, APP_DEBUG=false, HTTPS, pgsql, TTL Sanctum, CORS, json_structured)}
        {--backup-dir= : Override direktori backup PostgreSQL untuk verifikasi artefak}
        {--json : Cetak hasil pemeriksaan lengkap dalam format JSON}';

    protected $description = 'Pemeriksaan preflight otomatis (read-only) untuk kesiapan UAT dan rilis produksi Sistem Keuangan LP Ma\'arif.';

    public function handle(ReleasePreflightService $preflightService): int
    {
        $strictProd = (bool) $this->option('strict-prod');
        $backupDir = $this->option('backup-dir') ? (string) $this->option('backup-dir') : null;
        $asJson = (bool) $this->option('json');

        $report = $preflightService->runPreflight($strictProd, $backupDir);
        $passed = $report['status'] === 'ready';

        if ($asJson) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            if ($passed) {
                $this->info('Release Preflight PASS: sistem memenuhi seluruh cek kesiapan.');
            } else {
                $this->error('Release Preflight BLOCKED:');
                foreach ($report['blockers'] as $blocker) {
                    $this->line(" - [BLOCKER] {$blocker}");
                }
            }

            foreach ($report['warnings'] as $warning) {
                $this->warn(" - [WARN] {$warning}");
            }
        }

        return $passed ? self::SUCCESS : self::FAILURE;
    }
}
