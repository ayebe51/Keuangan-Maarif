<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Migration\Services\Juli2026PostingService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Console\Command;

class PostJuli2026Command extends Command
{
    protected $signature = 'maarif:post-juli-2026
        {--organization=LP-MAARIF-CLP : Kode organisasi target}
        {--maker=operator@maarif-cilacap.org : Email user Maker}
        {--checker=approver@maarif-cilacap.org : Email user Checker}';

    protected $description = 'Subfase P13.5: Menjalankan workflow Draft -> Validate -> Maker-Checker Approval -> Post seluruh 315 transaksi Juli 2026.';

    public function handle(Juli2026PostingService $service): int
    {
        $orgCode = (string) $this->option('organization');
        $makerEmail = (string) $this->option('maker');
        $checkerEmail = (string) $this->option('checker');

        $org = Organization::where('code', $orgCode)->where('is_active', true)->first();

        if (! $org) {
            $this->error("Organisasi '{$orgCode}' tidak ditemukan atau tidak aktif.");

            return self::FAILURE;
        }

        $maker = User::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('email', $makerEmail)
            ->first();

        $checker = User::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('email', $checkerEmail)
            ->first();

        if (! $maker || ! $checker) {
            $this->error("Maker ('{$makerEmail}') atau Checker ('{$checkerEmail}') tidak ditemukan pada organisasi '{$orgCode}'.");

            return self::FAILURE;
        }

        TenantContext::setTenantId($org->id);
        try {
            $result = $service->execute($org->id, $maker, $checker);
        } finally {
            TenantContext::reset();
        }

        $this->info('Posting Juli 2026 (P13.5) selesai:');
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
