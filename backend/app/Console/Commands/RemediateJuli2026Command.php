<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Migration\Services\Juli2026CutOffRemediationService;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Illuminate\Console\Command;

class RemediateJuli2026Command extends Command
{
    protected $signature = 'maarif:remediate-juli-2026
                            {--organization_id=1 : ID Organisasi LP Ma\'arif}
                            {--maker-email= : Email Maker (Operator/Admin)}
                            {--checker-email= : Email Checker (Approver)}';

    protected $description = 'Menjalankan remediasi idempoten Cut-Off 1 Juli 2026 & Blok Merah Muda (P20.5) via JournalPostingService (DEC-002).';

    public function handle(Juli2026CutOffRemediationService $remediationService): int
    {
        $orgId = (int) $this->option('organization_id');
        $makerEmail = $this->option('maker-email');
        $checkerEmail = $this->option('checker-email');

        $maker = $makerEmail
            ? User::where('organization_id', $orgId)->where('email', $makerEmail)->firstOrFail()
            : User::where('organization_id', $orgId)->where('is_active', true)->orderBy('id')->firstOrFail();

        $checker = $checkerEmail
            ? User::where('organization_id', $orgId)->where('email', $checkerEmail)->firstOrFail()
            : User::where('organization_id', $orgId)->where('is_active', true)->where('id', '!=', $maker->id)->orderByDesc('id')->firstOrFail();

        TenantContext::setTenantId($orgId);
        try {
            $result = $remediationService->execute($orgId, $maker, $checker);
            $this->info(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } finally {
            TenantContext::reset();
        }
    }
}
