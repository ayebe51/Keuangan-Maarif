<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Report\DTOs\ReportFilterDTO;
use App\Domain\Report\Services\ActivityStatementReportService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P20_4_ActivityStatementIsak35Test extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private User $viewer;

    private Account $acc1130;

    private Account $acc3100;

    private Account $acc4110;

    private Account $acc5100;

    private BankAccount $giro304;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = $this->createUser('op-p204@test.org', Role::ACCOUNTING_OPERATOR);
        $this->approver = $this->createUser('app-p204@test.org', Role::APPROVER);
        $this->viewer = $this->createUser('viewer-p204@test.org', Role::AUDITOR);

        $this->acc1130 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1130')->firstOrFail();
        $this->acc3100 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '3100')->firstOrFail();
        $this->acc4110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '4110')->firstOrFail();
        $this->acc5100 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '5100')->firstOrFail();

        $this->giro304 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('account_number', '010601002332304')
            ->firstOrFail();

        FiscalPeriod::create([
            'organization_id' => $this->org->id,
            'code' => '2026-07',
            'name' => 'Juli 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriod::STATUS_OPEN,
            'is_current' => true,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_activity_statement_computes_isak_35_surplus_deficit_and_net_assets_and_exports_cleanly(): void
    {
        TenantContext::setTenantId((int) $this->org->id);
        $posting = app(JournalPostingService::class);

        $ob = $posting->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => '2026-07-01',
            'entry_type' => JournalEntry::TYPE_OPENING_BALANCE,
            'reference' => 'OB-P204',
            'description' => 'Saldo Awal Giro 304',
            'lines' => [
                ['account_id' => $this->acc1130->id, 'debit' => '50000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
                ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => '50000000.00'],
            ],
        ], $this->operator);
        $posting->post($ob, $this->approver);

        $rev = $posting->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => '2026-07-10',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'reference' => 'REV-P204',
            'description' => 'Pendapatan Administrasi SK',
            'lines' => [
                ['account_id' => $this->acc1130->id, 'debit' => '22550000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
                ['account_id' => $this->acc4110->id, 'debit' => '0.00', 'credit' => '22550000.00'],
            ],
        ], $this->operator);
        $posting->post($rev, $this->approver);

        $exp = $posting->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => '2026-07-15',
            'entry_type' => JournalEntry::TYPE_PAYMENT,
            'reference' => 'EXP-P204',
            'description' => 'Beban Operasional Kantor',
            'lines' => [
                ['account_id' => $this->acc5100->id, 'debit' => '4550000.00', 'credit' => '0.00'],
                ['account_id' => $this->acc1130->id, 'debit' => '0.00', 'credit' => '4550000.00', 'bank_account_id' => $this->giro304->id],
            ],
        ], $this->operator);
        $posting->post($exp, $this->approver);

        $report = app(ActivityStatementReportService::class)->generate(
            ReportFilterDTO::fromArray((int) $this->org->id, [
                'date_from' => '2026-07-01',
                'date_to' => '2026-07-31',
                'as_of_date' => '2026-07-31',
            ]),
            $this->viewer
        );

        $this->assertSame('activity-statement', $report['report_type']);
        $this->assertSame('22550000.00', $report['summary']['total_revenue']);
        $this->assertSame('4550000.00', $report['summary']['total_expense']);
        $this->assertSame('18000000.00', $report['summary']['surplus_deficit']);
        $this->assertSame('50000000.00', $report['summary']['opening_net_assets']);
        $this->assertSame('68000000.00', $report['summary']['ending_net_assets']);

        // HTTP API endpoint + PDF/XLSX Export
        Sanctum::actingAs($this->viewer);
        $this->getJson('/api/v1/reports/activity-statement?date_from=2026-07-01&date_to=2026-07-31&as_of_date=2026-07-31')
            ->assertOk()
            ->assertJsonPath('summary.surplus_deficit', '18000000.00');

        $pdfResp = $this->get('/api/v1/reports/activity-statement/export?format=pdf&date_from=2026-07-01&date_to=2026-07-31&as_of_date=2026-07-31');
        $pdfResp->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $pdfResp->getContent());

        $xlsxResp = $this->get('/api/v1/reports/activity-statement/export?format=xlsx&date_from=2026-07-01&date_to=2026-07-31&as_of_date=2026-07-31');
        $xlsxResp->assertOk();
        $this->assertStringStartsWith("PK\x03\x04", $xlsxResp->getContent());
    }

    private function createUser(string $email, string $roleName): User
    {
        $user = User::factory()->create([
            'organization_id' => $this->org->id,
            'email' => $email,
            'is_active' => true,
        ]);
        $user->assignRole(Role::findByName($roleName, 'sanctum'));

        return $user;
    }
}
