<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P151PerformanceIndexesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_p15_1_composite_performance_indexes_exist_and_support_rollback_cleanly(): void
    {
        $expectedByTable = [
            'audit_logs' => ['idx_audit_logs_org_occurred_id'],
            'business_transactions' => ['idx_biz_tx_org_status_date_id', 'idx_biz_tx_org_date_id'],
            'bank_transactions' => ['idx_btx_org_date_id', 'idx_btx_org_dir_date'],
            'bank_imports' => ['idx_bank_imports_org_id', 'idx_bank_imports_org_created_id'],
            'payment_receipts' => ['idx_pr_org_status_date'],
        ];

        $this->assertIndexesPresent($expectedByTable);

        $migration = require database_path('migrations/2026_12_12_100000_add_production_performance_indexes_for_p151.php');
        $migration->down();

        foreach ($expectedByTable as $table => $names) {
            $present = $this->getIndexNames($table);
            foreach ($names as $name) {
                $this->assertNotContains($name, $present, "Expected index {$name} on {$table} to be dropped by down()");
            }
        }

        $migration->up();
        $this->assertIndexesPresent($expectedByTable);
    }

    public function test_p15_1_operational_endpoints_execute_cleanly_using_new_filter_and_sort_paths(): void
    {
        $org = Organization::create([
            'code' => 'P151-ORG',
            'name' => 'P151 Index Test Org',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        $admin = User::create([
            'organization_id' => $org->id,
            'name' => 'Admin P151',
            'email' => 'p151.admin@test.local',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $admin->assignRole(Role::ACCOUNTING_ADMIN);

        Sanctum::actingAs($admin);
        TenantContext::setTenantId((int) $org->id);

        $this->getJson('/api/v1/audit-logs?per_page=10')->assertOk();
        $this->getJson('/api/v1/business-transactions?status=draft')->assertOk();
        $this->getJson('/api/v1/bank-transactions?direction=IN&date_from=2026-07-01&date_to=2026-07-31')->assertOk();
        $this->getJson('/api/v1/bank-imports?per_page=10')->assertOk();
        $this->getJson('/api/v1/payment-receipts?status=pending')->assertOk();
    }

    /**
     * @param  array<string, array<int, string>>  $expectedByTable
     */
    private function assertIndexesPresent(array $expectedByTable): void
    {
        foreach ($expectedByTable as $table => $names) {
            $present = $this->getIndexNames($table);
            foreach ($names as $name) {
                $this->assertContains($name, $present, "Missing index {$name} on {$table}");
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function getIndexNames(string $table): array
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            return collect(DB::select("PRAGMA index_list('{$table}')"))
                ->pluck('name')
                ->map(fn ($v) => (string) $v)
                ->all();
        }

        return collect(DB::select(
            'SELECT indexname FROM pg_indexes WHERE schemaname = ? AND tablename = ?',
            ['public', $table]
        ))
            ->pluck('indexname')
            ->map(fn ($v) => (string) $v)
            ->all();
    }
}
