<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Migration\Services\Juli2026ReportVerificationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Console\Command;

class VerifyReportsJuli2026Command extends Command
{
    protected $signature = 'maarif:verify-reports-juli-2026
        {--organization=LP-MAARIF-CLP : Kode organisasi target}
        {--actor=approver@maarif-cilacap.org : Email user pemeriksa laporan}';

    protected $description = 'Subfase P13.7: Menjalankan verifikasi 12 laporan resmi, forensic drill-down, R14/L3 exclusion, dan tabel rekonsiliasi D-P13-01..D-P13-06.';

    public function handle(Juli2026ReportVerificationService $service): int
    {
        $orgCode = (string) $this->option('organization');
        $actorEmail = (string) $this->option('actor');

        $org = Organization::where('code', $orgCode)->where('is_active', true)->first();
        if (! $org) {
            $this->error("Organisasi '{$orgCode}' tidak ditemukan.");

            return self::FAILURE;
        }

        $actor = User::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('email', $actorEmail)
            ->first();

        if (! $actor) {
            $this->error("Actor '{$actorEmail}' tidak ditemukan.");

            return self::FAILURE;
        }

        TenantContext::setTenantId($org->id);
        try {
            $result = $service->verifyAll($org->id, $actor);
        } finally {
            TenantContext::reset();
        }

        $this->info('Verifikasi 12 Laporan Resmi Juli 2026 (P13.7) selesai:');
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $result['all_gates_passed'] ? self::SUCCESS : self::FAILURE;
    }
}
