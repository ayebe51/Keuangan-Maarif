<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Migration\Services\Juli2026ClassificationAndSettlementService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Console\Command;

class ClassifyAndStageJuli2026Command extends Command
{
    protected $signature = 'maarif:classify-and-stage-juli-2026
                            {--organization=LP-MAARIF-CLP : Kode organisasi target}
                            {--maker=operator@maarif-cilacap.org : Email user Maker}
                            {--checker=approver@maarif-cilacap.org : Email user Checker}';

    protected $description = 'Menjalankan klasifikasi 315 transaksi Juli 2026, transfer pairing D-P13-04, pencocokan piutang 1314..1317, dan staging realisasi dana 22xx (P13.4)';

    public function handle(Juli2026ClassificationAndSettlementService $service): int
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
            $result = $service->execute($org->id, $maker, $checker);

            $this->info('Klasifikasi, Transfer Pairing, AR Matching & Fund Staging (P13.4) selesai:');
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } finally {
            TenantContext::reset();
        }
    }
}
