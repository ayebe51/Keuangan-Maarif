<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Migration\Services\Juli2026BankCashImportService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Console\Command;

class ImportJuli2026StatementsCommand extends Command
{
    protected $signature = 'maarif:import-juli-2026-statements
                            {--organization=LP-MAARIF-CLP : Kode organisasi target}
                            {--actor=operator@maarif-cilacap.org : Email user pengimpor}
                            {--file= : Path opsional file .xlsx Juli 2026}';

    protected $description = 'Mengimpor penuh 3 rekening bank BRI (308, 304, 538) dan Jurnal Kas Tunai (1101) Juli 2026 ke bank_imports, bank_raw_sources, dan bank_transactions secara idempoten';

    public function handle(Juli2026BankCashImportService $service): int
    {
        $orgCode = (string) $this->option('organization');
        $actorEmail = (string) $this->option('actor');
        $fileOption = $this->option('file');
        $workbookPath = is_string($fileOption) && trim($fileOption) !== '' ? trim($fileOption) : null;

        $org = Organization::where('code', $orgCode)->where('is_active', true)->first();
        if (! $org) {
            $this->error("Organisasi '{$orgCode}' tidak ditemukan atau tidak aktif.");

            return self::FAILURE;
        }

        $actor = User::withoutGlobalScopes()->where('email', $actorEmail)->first();
        if (! $actor) {
            $this->error("User pengimpor '{$actorEmail}' tidak ditemukan.");

            return self::FAILURE;
        }

        TenantContext::setTenantId($org->id);

        try {
            $result = $service->importAll($org->id, $actor, $workbookPath);

            $this->info('Import Mutasi Bank & Kas Juli 2026 (P13.3) selesai:');
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } finally {
            TenantContext::reset();
        }
    }
}
