<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\AutoPostDecisionOutcome;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\AutoPostExecutionCoordinator;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\ReceivableBankMatchingService;
use App\Domain\Receivable\Services\ReceivableSubledgerService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PostgreSqlP86BankMatchingAndAutoPostTest extends TestCase
{
    private bool $pgAvailable = false;

    /** @var list<int> */
    private array $createdOrgIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            config([
                'database.default' => 'pgsql',
                'database.connections.pgsql.database' => env('PG_TEST_DATABASE', 'maarif_keuangan_test'),
            ]);
            DB::purge('pgsql');
            DB::connection('pgsql')->getPdo();
            $this->pgAvailable = true;
        } catch (\Throwable) {
            $this->pgAvailable = false;
        }
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);

        if ($this->pgAvailable && ! empty($this->createdOrgIds)) {
            try {
                $ids = $this->createdOrgIds;
                DB::connection('pgsql')->transaction(function () use ($ids) {
                    DB::connection('pgsql')->table('credit_balance_ledger_entries')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('counterparty_credit_balances')->whereIn('organization_id', $ids)->update(['source_allocation_id' => null]);
                    DB::connection('pgsql')->table('receivable_allocations')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('counterparty_credit_balances')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('receivable_ledger_entries')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('payment_receipts')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('journal_entry_sources')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('bank_transactions')->whereIn('organization_id', $ids)->update(['business_transaction_id' => null]);
                    DB::connection('pgsql')->table('business_transactions')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('bank_transactions')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('bank_imports')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('invoice_items')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('receivables')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('journal_lines')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('journal_entries')->whereIn('organization_id', $ids)->update(['reversed_entry_id' => null]);
                    DB::connection('pgsql')->table('journal_entries')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('classification_rules')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('billing_types')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('bank_accounts')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('counterparties')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('fiscal_periods')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('accounts')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('audit_logs')->whereIn('organization_id', $ids)->delete();
                    $userIds = DB::connection('pgsql')->table('users')->whereIn('organization_id', $ids)->pluck('id')->all();
                    if (! empty($userIds)) {
                        DB::connection('pgsql')->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
                        DB::connection('pgsql')->table('model_has_permissions')->whereIn('model_id', $userIds)->delete();
                    }
                    DB::connection('pgsql')->table('users')->whereIn('organization_id', $ids)->delete();
                    DB::connection('pgsql')->table('organizations')->whereIn('id', $ids)->delete();
                });
            } catch (\Throwable) {
                // Best effort cleanup for ephemeral test orgs
            }
            $this->createdOrgIds = [];
        }

        parent::tearDown();
    }

    private function createIsolatedFixtures(string $tag): array
    {
        $suffix = substr(uniqid($tag.'-', true), 0, 18);

        $org = Organization::create([
            'name' => "PG P86 Org {$suffix}",
            'code' => "P86-{$suffix}",
            'is_active' => true,
        ]);
        $this->createdOrgIds[] = (int) $org->id;

        $operator = User::factory()->create(['organization_id' => $org->id, 'is_active' => true]);
        $ruleCreator = User::factory()->create(['organization_id' => $org->id, 'is_active' => true]);
        $approver = User::factory()->create(['organization_id' => $org->id, 'is_active' => true]);

        // Grant journal.approve permission on sanctum guard for approver
        $perm = Permission::firstOrCreate(['name' => 'journal.approve', 'guard_name' => 'sanctum']);
        $approver->givePermissionTo($perm);

        $acc1120 = Account::create([
            'organization_id' => $org->id,
            'code' => '1120',
            'name' => 'Bank BRI Giro 308',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $acc1210 = Account::create([
            'organization_id' => $org->id,
            'code' => '1210',
            'name' => 'Piutang Madrasah',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $acc4100 = Account::create([
            'organization_id' => $org->id,
            'code' => '4100',
            'name' => 'Pendapatan Iuran',
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $bankAccount = BankAccount::create([
            'organization_id' => $org->id,
            'account_number' => '308-'.substr(uniqid(), -8),
            'bank_name' => 'Bank BRI',
            'account_name' => 'BRI Giro 308',
            'account_id' => $acc1120->id,
            'is_active' => true,
        ]);

        $period = FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-03',
            'name' => 'Maret 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => 'open',
        ]);

        $school = Counterparty::create([
            'organization_id' => $org->id,
            'name' => 'MI Darwata Sindangbarang',
            'code' => 'MI-DRW-'.substr(uniqid(), -4),
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $billingType = BillingType::create([
            'organization_id' => $org->id,
            'code' => 'IURAN_RUTIN',
            'name' => 'Iuran Rutin',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $acc4100->id,
            'receivable_account_id' => $acc1210->id,
            'is_active' => true,
            'created_by' => $operator->id,
        ]);

        $rule = ClassificationRule::create([
            'organization_id' => $org->id,
            'name' => 'Auto-Post Pelunasan Piutang PG',
            'priority' => 1,
            'version' => 1,
            'rule_type' => 'deterministic',
            'direction' => 'IN',
            'bank_account_id' => $bankAccount->id,
            'pattern' => 'INV/LPM/',
            'pattern_type' => 'contains',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'target_account_id' => $acc1210->id,
            'auto_post' => true,
            'max_auto_post_amount' => '10000000.00',
            'confidence' => 1.00,
            'is_active' => true,
            'created_by' => $ruleCreator->id,
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'effective_from' => '2026-03-01',
            'effective_to' => '2026-12-31',
        ]);

        return compact('org', 'operator', 'ruleCreator', 'approver', 'acc1120', 'acc1210', 'acc4100', 'bankAccount', 'period', 'school', 'billingType', 'rule');
    }

    public function test_01_postgresql_check_constraint_rejects_invalid_receivable_match_status(): void
    {
        if (! $this->pgAvailable) {
            $this->markTestSkipped('PostgreSQL not available.');
        }

        $f = $this->createIsolatedFixtures('chk');
        TenantContext::setTenantId($f['org']->id);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_biz_tx_rcv_match_status/i');

        DB::connection('pgsql')->table('business_transactions')->insert([
            'organization_id' => $f['org']->id,
            'transaction_number' => 'BT-BAD-STATUS-1',
            'fiscal_period_id' => $f['period']->id,
            'transaction_date' => '2026-03-10',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'direction' => 'IN',
            'amount' => 100000.00,
            'description' => 'Invalid match status test',
            'status' => 'draft',
            'receivable_match_status' => 'INVALID_MAGIC_STATUS',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
