<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Migration\Services\Juli2026OpeningMigrationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Console\Command;

class MigrateJuli2026OpeningBalanceCommand extends Command
{
    protected $signature = 'maarif:migrate-juli-2026-opening
                            {--organization=LP-MAARIF-CLP : Kode organisasi target}
                            {--maker=operator@maarif-cilacap.org : Email user Maker}
                            {--checker=approver@maarif-cilacap.org : Email user Checker}';

    protected $description = 'Menjalankan migrasi idempoten Saldo Awal (1 Juli 2026), Opening AR (1210), dan Opening Fund (21xx) untuk Golden Baseline Juli 2026';

    public function handle(Juli2026OpeningMigrationService $service): int
    {
        $orgCode = (string) $this->option('organization');
        $makerEmail = (string) $this->option('maker');
        $checkerEmail = (string) $this->option('checker');

        $org = Organization::where('code', $orgCode)->where('is_active', true)->first();
        if (! $org) {
            $this->error("Organisasi '{$orgCode}' tidak ditemukan atau tidak aktif.");

            return self::FAILURE;
        }

        $maker = User::withoutGlobalScopes()->where('email', $makerEmail)->first();
        $checker = User::withoutGlobalScopes()->where('email', $checkerEmail)->first();

        if (! $maker || ! $checker) {
            $this->error("Maker ('{$makerEmail}') atau Checker ('{$checkerEmail}') tidak ditemukan.");

            return self::FAILURE;
        }

        TenantContext::setTenantId($org->id);

        try {
            $result = $service->migrate($org->id, $maker, $checker);

            $this->info('Migrasi Saldo Awal 1 Juli 2026 (P13.2) selesai:');
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } finally {
            TenantContext::reset();
        }
    }
}
