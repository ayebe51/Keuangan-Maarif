<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\AllocationModel;
use App\Domain\Fund\Models\AllocationEntitlement;
use App\Domain\Fund\Models\AllocationPolicyRule;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\AllocationCalculationService;
use App\Domain\Fund\Services\AllocationPolicyService;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Fund\Services\FundService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\ReceivableWaiverService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\PostgresTestCleanup;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Multi-Process Concurrency Verification for P21.3 (P0-05).
 *
 * Covers all 8 mandatory concurrency scenarios under real parallel PHP worker processes:
 * 1. Two parallel payments settling the same receivable.
 * 2. Two parallel automated allocations on the same receivable/transaction.
 * 3. Payment and waiver running concurrently on the same receivable.
 * 4. Payment and payment-reversal running concurrently on the same receivable.
 * 5. Two parallel reversals on the same FundRealization.
 * 6. Two parallel reversals on two different FundRealizations of the same AllocationEntitlement.
 * 7. Payment reversal running concurrently with FundRealization approveAndPost (deadlock & gate race).
 * 8. Payment reversal racing with a 2nd partial disbursement on a partially disbursed entitlement.
 *
 * Strictly targets ONLY `maarif_keuangan_test` (`PG_TEST_DATABASE`) and cleans up all
 * temporary organizations/rows via PostgresTestCleanup in tearDown().
 */
class PostgreSqlP213AllocationConcurrencyTest extends TestCase
{
    /** @var list<int> */
    private array $createdOrgIds = [];

    private function skipIfNotPostgreSql(): void
    {
        try {
            $expectedTestDb = env('PG_TEST_DATABASE', 'maarif_keuangan_test');
            config([
                'database.default' => 'pgsql',
                'database.connections.pgsql.database' => $expectedTestDb,
            ]);
            DB::purge('pgsql');
            $conn = DB::connection('pgsql');
            if ($conn->getDriverName() !== 'pgsql') {
                $this->markTestSkipped('PostgreSQL connection is not active.');
            }
            $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
            if ($currentDb !== $expectedTestDb) {
                $this->fail("ABORTED: Refusing to run PG concurrency tests on '{$currentDb}' (expected '{$expectedTestDb}').");
            }
        } catch (\Throwable $e) {
            $this->markTestSkipped('PostgreSQL server is not reachable: '.$e->getMessage());
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if (! empty($this->createdOrgIds)) {
            try {
                $expectedTestDb = env('PG_TEST_DATABASE', 'maarif_keuangan_test');
                config([
                    'database.default' => 'pgsql',
                    'database.connections.pgsql.database' => $expectedTestDb,
                ]);
                DB::purge('pgsql');
                $conn = DB::connection('pgsql');

                if ($conn->getDatabaseName() === $expectedTestDb) {
                    PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn) {
                        foreach ($this->createdOrgIds as $orgId) {
                            $conn->table('audit_logs')->where('organization_id', $orgId)->delete();
                            $conn->table('fund_ledger_entries')->where('organization_id', $orgId)->delete();
                            $conn->table('fund_returns')->where('organization_id', $orgId)->delete();
                            $conn->table('fund_realizations')->where('organization_id', $orgId)->delete();
                            $conn->table('allocation_entitlements')->where('organization_id', $orgId)->delete();
                            $conn->table('allocation_policy_rules')->whereIn(
                                'allocation_policy_id',
                                fn ($q) => $q->select('id')->from('allocation_policies')->where('organization_id', $orgId)
                            )->delete();
                            $conn->table('allocation_policies')->where('organization_id', $orgId)->delete();
                            $conn->table('fund_commitments')->where('organization_id', $orgId)->delete();
                            $conn->table('fund_allocations')->where('organization_id', $orgId)->delete();
                            $conn->table('funds')->where('organization_id', $orgId)->delete();
                            $conn->table('receivable_waivers')->where('organization_id', $orgId)->delete();
                            $conn->table('credit_balance_ledger_entries')->where('organization_id', $orgId)->delete();
                            $conn->table('counterparty_credit_balances')->where('organization_id', $orgId)->delete();
                            $conn->table('receivable_allocations')->where('organization_id', $orgId)->delete();
                            $conn->table('payment_receipts')->where('organization_id', $orgId)->delete();
                            $conn->table('receivable_ledger_entries')->where('organization_id', $orgId)->delete();
                            $conn->table('invoice_items')->where('organization_id', $orgId)->delete();
                            $conn->table('receivables')->where('organization_id', $orgId)->delete();
                            $conn->table('billing_types')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_entry_sources')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_lines')->where('organization_id', $orgId)->delete();
                            $conn->table('business_transactions')->where('organization_id', $orgId)->update(['posted_journal_entry_id' => null]);
                            $conn->table('journal_entries')->where('organization_id', $orgId)->update(['reversed_entry_id' => null, 'business_transaction_id' => null]);
                            $conn->table('journal_entries')->where('organization_id', $orgId)->delete();
                            $conn->table('business_transactions')->where('organization_id', $orgId)->delete();
                            $conn->table('classification_rules')->where('organization_id', $orgId)->delete();
                            $conn->table('bank_transactions')->where('organization_id', $orgId)->delete();
                            $conn->table('bank_accounts')->where('organization_id', $orgId)->delete();
                            $conn->table('counterparties')->where('organization_id', $orgId)->delete();
                            $conn->table('account_mappings')->where('organization_id', $orgId)->delete();
                            $conn->table('fiscal_periods')->where('organization_id', $orgId)->delete();
                            $conn->table('accounts')->where('organization_id', $orgId)->delete();
                            $conn->table('users')->where('organization_id', $orgId)->delete();
                            $conn->table('organizations')->where('id', $orgId)->delete();
                        }
                    });
                }
            } catch (\Throwable) {
                // Best-effort cleanup
            }
            $this->createdOrgIds = [];
        }

        parent::tearDown();
    }

    /**
     * @return array{
     *     org: Organization,
     *     maker: User,
     *     checker: User,
     *     admin: User,
     *     bank: BankAccount,
     *     period: FiscalPeriod,
     *     fund: Fund,
     *     fundAlloc: FundAllocation,
     *     school: Counterparty,
     *     billingType: BillingType,
     *     acc1130: Account,
     *     acc1210: Account,
     *     acc2110: Account,
     *     acc3100: Account,
     *     acc4110: Account,
     *     acc5100: Account
     * }
     */
    private function createIsolatedFixtures(string $tag): array
    {
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
        $suffix = $tag.'-'.uniqid();
        $org = Organization::create([
            'name' => "Org P213 {$suffix}",
            'code' => "P213-{$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->createdOrgIds[] = (int) $org->id;

        (new CoaSeeder)->seedCoaForOrganization($org);

        $maker = User::factory()->create([
            'organization_id' => $org->id,
            'email' => "maker-{$suffix}@test.local",
            'is_active' => true,
        ]);
        $maker->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));

        $checker = User::factory()->create([
            'organization_id' => $org->id,
            'email' => "checker-{$suffix}@test.local",
            'is_active' => true,
        ]);
        $checker->assignRole(Role::findByName(Role::APPROVER, 'sanctum'));

        $admin = User::factory()->create([
            'organization_id' => $org->id,
            'email' => "admin-{$suffix}@test.local",
            'is_active' => true,
        ]);
        $admin->assignRole(Role::findByName(Role::ACCOUNTING_ADMIN, 'sanctum'));

        $acc1130 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1130')->firstOrFail();
        $acc1210 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1210')->firstOrFail();
        $acc2110 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '2110')->firstOrFail();
        $acc3100 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '3100')->firstOrFail();
        $acc4110 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '4110')->firstOrFail();
        $acc5100 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '5100')->firstOrFail();

        $bank = BankAccount::create([
            'organization_id' => $org->id,
            'bank_name' => 'BRI',
            'account_number' => 'P213-'.substr(md5($suffix), 0, 10),
            'account_name' => 'BRI Giro 304 P213',
            'type' => BankAccount::TYPE_GIRO,
            'account_id' => $acc1130->id,
            'is_active' => true,
        ]);

        $period = FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-07',
            'name' => 'Juli 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);

        TenantContext::setTenantId((int) $org->id);

        // Opening cash Rp 50M + Fund Allocation Rp 10M
        $posting = app(JournalPostingService::class);
        $ob = $posting->createDraft([
            'organization_id' => $org->id,
            'entry_date' => '2026-07-01',
            'entry_type' => JournalEntry::TYPE_OPENING_BALANCE,
            'reference' => 'OB-P213-'.$tag,
            'description' => 'Saldo Awal P21.3 PG',
            'lines' => [
                ['account_id' => $acc1130->id, 'debit' => '50000000.00', 'credit' => '0.00', 'bank_account_id' => $bank->id],
                ['account_id' => $acc3100->id, 'debit' => '0.00', 'credit' => '50000000.00'],
            ],
        ], $maker);
        $posting->post($ob, $checker);

        $fund = app(FundService::class)->createFund([
            'organization_id' => $org->id,
            'code' => 'FND-P213-'.strtoupper(substr($tag, 0, 6)),
            'name' => "Fund P213 {$tag}",
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $acc2110->id,
        ], $admin);

        $allocSvc = app(FundAllocationService::class);
        $faDraft = $allocSvc->createDraft([
            'organization_id' => $org->id,
            'fund_id' => $fund->id,
            'allocation_date' => '2026-07-01',
            'source_type' => 'opening_balance',
            'source_account_id' => $acc3100->id,
            'allocated_amount' => '10000000.00',
            'description' => "Alokasi Fund PG {$tag}",
        ], $maker);
        $allocSvc->submit($faDraft->id, $maker);
        $fundAlloc = $allocSvc->approveAndPost($faDraft->id, $admin);

        $school = Counterparty::create([
            'organization_id' => $org->id,
            'code' => 'MI-P213-'.strtoupper(substr($tag, 0, 6)),
            'name' => "MI PG Test {$tag}",
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $billingType = BillingType::create([
            'organization_id' => $org->id,
            'code' => 'BT-P213-'.strtoupper(substr($tag, 0, 6)),
            'name' => 'Modul PG P21.3',
            'category' => 'incidental',
            'billing_cycle' => 'one_time',
            'target_account_id' => $acc4110->id,
            'receivable_account_id' => $acc1210->id,
            'revenue_recognition_mode' => 'full_accrual',
            'is_active' => true,
            'created_by' => $maker->id,
        ]);

        return compact(
            'org', 'maker', 'checker', 'admin', 'bank', 'period', 'fund', 'fundAlloc',
            'school', 'billingType', 'acc1130', 'acc1210', 'acc2110', 'acc3100', 'acc4110', 'acc5100'
        );
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array{invoice: Receivable, entitlement: AllocationEntitlement}
     */
    private function createInvoiceAndEntitlement(array $f, string $unitPrice = '10000.00', string $entRate = '5000.0000', string $tag = 'E1'): array
    {
        $invSvc = app(InvoiceService::class);
        $draft = $invSvc->createDraft(new CreateInvoiceDTO(
            organizationId: $f['org']->id,
            counterpartyId: $f['school']->id,
            bankAccountId: null,
            receivableType: ReceivableType::INCIDENTAL->value,
            billingPeriod: '2026-07',
            issueDate: '2026-07-02',
            dueDate: '2026-07-31',
            description: "Invoice PG {$tag}",
            items: [new InvoiceItemDTO(
                billingTypeId: $f['billingType']->id,
                tariffVersionId: null,
                itemName: 'Modul PG',
                quantity: 100,
                unitPrice: $unitPrice,
            )],
        ), $f['maker']);
        $invoice = $invSvc->issue($invSvc->approve($draft, $f['checker']), $f['checker']);

        $polSvc = app(AllocationPolicyService::class);
        $policy = $polSvc->createDraft([
            'organization_id' => $f['org']->id,
            'policy_code' => "PG-POL-{$tag}-".uniqid(),
            'name' => "Policy PG {$tag}",
            'academic_year' => '2026/2027',
            'effective_from' => '2026-07-01',
            'source_type' => 'MODUL_MI',
            'allocation_model' => AllocationModel::PER_UNIT_TARIFF->value,
            'requires_full_settlement' => true,
            'allow_supplier_advance' => false,
            'rules' => [[
                'layer_level' => 1,
                'recipient_code' => 'KAMAD',
                'recipient_name' => 'Kamad',
                'is_supplier_advance_eligible' => false,
                'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT,
                'rate_value' => $entRate,
                'target_fund_id' => $f['fund']->id,
                'target_account_id' => $f['acc2110']->id,
            ]],
        ], $f['maker']);
        $polSvc->submit($policy->id, $f['maker']);
        $policy = $polSvc->approve($policy->id, $f['admin']);

        $entitlement = app(AllocationCalculationService::class)->accrueEntitlements(
            policy: $policy,
            input: ['units_count' => 100],
            receivableId: $invoice->id,
            fundAllocationId: $f['fundAlloc']->id,
            counterpartyId: $f['school']->id,
            batchKey: "PG-BATCH-{$tag}-".uniqid()
        )[0];

        return ['invoice' => $invoice, 'entitlement' => $entitlement];
    }

    private function assertNoDeadlock(array $results, string $scenarioLabel): void
    {
        foreach ($results as $idx => $r) {
            $msg = (string) ($r['message'] ?? '');
            $this->assertStringNotContainsString('40P01', $msg, "{$scenarioLabel} worker #{$idx} hit PostgreSQL deadlock 40P01: {$msg}");
            $this->assertStringNotContainsString('deadlock detected', strtolower($msg), "{$scenarioLabel} worker #{$idx} hit deadlock: {$msg}");
        }
    }

    // =========================================================================
    // SCENARIO 1: Two parallel payments simultaneously settling same receivable
    // =========================================================================
    public function test_scenario_1_parallel_payments_settling_same_receivable_release_gate_once(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('s1');
        ['invoice' => $invoice, 'entitlement' => $entitlement] = $this->createInvoiceAndEntitlement($f, '10000.00', '5000.0000', 'S1');

        $receiptSvc = app(PaymentReceiptService::class);
        $r1 = VerifiedBankReceiptHelper::registerVerifiedTransfer($receiptSvc, $f['org']->id, $f['bank']->id, '1000000.00', '2026-07-10', $f['maker'], $f['school']->id, null, $f['school']->name);
        $r2 = VerifiedBankReceiptHelper::registerVerifiedTransfer($receiptSvc, $f['org']->id, $f['bank']->id, '1000000.00', '2026-07-10', $f['maker'], $f['school']->id, null, $f['school']->name);

        $results = $this->runParallelPhpWorkers([
            [
                'code' => $this->workerAllocateCode(),
                'args' => [(string) $f['org']->id, (string) $r1->id, (string) $invoice->id, (string) $f['checker']->id],
            ],
            [
                'code' => $this->workerAllocateCode(),
                'args' => [(string) $f['org']->id, (string) $r2->id, (string) $invoice->id, (string) $f['checker']->id],
            ],
        ]);

        $this->assertNoDeadlock($results, 'Scenario 1');
        $this->assertCount(1, array_filter($results, fn ($r) => ($r['ok'] ?? false) === true));
        $this->assertCount(1, array_filter($results, fn ($r) => ($r['ok'] ?? false) === false));

        $invoice->refresh();
        $entitlement->refresh();
        $this->assertSame(InvoiceStatus::PAID, $invoice->status);
        $this->assertSame('0.00', (string) $invoice->outstanding_amount);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $entitlement->settlement_gate_status);
        $this->assertSame(1, ReceivableAllocation::withoutGlobalScopes()->where('receivable_id', $invoice->id)->where('status', AllocationStatus::ALLOCATED->value)->count());
    }

    // =========================================================================
    // SCENARIO 2: Two parallel automated allocations on same transaction/receivable
    // =========================================================================
    public function test_scenario_2_parallel_automated_allocations_are_idempotent_and_release_gate_once(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('s2');
        ['invoice' => $invoice, 'entitlement' => $entitlement] = $this->createInvoiceAndEntitlement($f, '5000.00', '2000.0000', 'S2');

        $rule = ClassificationRule::create([
            'organization_id' => $f['org']->id,
            'name' => 'PG Auto AR S2',
            'priority' => 5,
            'is_active' => true,
            'rule_type' => 'KEYWORD',
            'direction' => 'IN',
            'pattern' => 'PG-AUTO-S2',
            'pattern_type' => 'contains',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'target_account_id' => $f['acc1210']->id,
            'counterparty_id' => $f['school']->id,
            'auto_post' => true,
            'max_auto_post_amount' => '1000000.00',
            'confidence' => 1.00,
            'version' => 1,
            'created_by' => $f['maker']->id,
            'approved_by' => $f['admin']->id,
            'approved_at' => now(),
        ]);

        $bankTx = BankTransaction::create([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank']->id,
            'transaction_date' => '2026-07-10',
            'value_date' => '2026-07-10',
            'description' => "PG-AUTO-S2 {$invoice->receivable_number}",
            'reference_number' => 'REF-PG-S2-'.uniqid(),
            'direction' => BankTransactionDirection::IN,
            'amount' => '500000.00',
            'fingerprint' => hash('sha256', 'pg-s2-'.uniqid()),
            'balance_after' => '50500000.00',
        ]);

        $bt = BusinessTransaction::create([
            'organization_id' => $f['org']->id,
            'fiscal_period_id' => $f['period']->id,
            'bank_transaction_id' => $bankTx->id,
            'transaction_number' => 'BT-PG-S2-'.uniqid(),
            'transaction_date' => '2026-07-10',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'direction' => 'IN',
            'amount' => '500000.00',
            'counterparty_id' => $f['school']->id,
            'target_account_id' => $f['acc1210']->id,
            'matched_receivable_id' => $invoice->id,
            'receivable_match_status' => ReceivableMatchStatus::EXACT_MATCH->value,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'classification_method' => 'RULE',
            'classification_rule_id' => $rule->id,
            'classification_confidence' => 1.00,
            'rule_snapshot' => $rule->toSnapshot(),
            'auto_post_eligible' => true,
            'description' => "PG-AUTO-S2 {$invoice->receivable_number}",
            'status' => 'draft',
            'created_by' => $f['maker']->id,
        ]);

        $workerCode = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[5];
while (microtime(true) < $target) { usleep(5000); }
try {
    $res = app(App\Domain\Accounting\Services\AutoPostExecutionCoordinator::class)->execute((int) $argv[4]);
    echo json_encode(['ok' => (bool) ($res['success'] ?? false), 'is_duplicate' => (bool) ($res['is_duplicate'] ?? false), 'outcome' => $res['outcome'] ?? null]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;

        $results = $this->runParallelPhpWorkers([
            ['code' => $workerCode, 'args' => [(string) $f['org']->id, (string) $bt->id]],
            ['code' => $workerCode, 'args' => [(string) $f['org']->id, (string) $bt->id]],
        ]);

        $this->assertNoDeadlock($results, 'Scenario 2');
        $nonDupSuccesses = array_filter($results, fn ($r) => ($r['ok'] ?? false) === true && ($r['is_duplicate'] ?? false) === false);
        $this->assertCount(1, $nonDupSuccesses, 'Exactly 1 automated worker must execute posting; second must return idempotent ALREADY_POSTED.');

        $invoice->refresh();
        $entitlement->refresh();
        $this->assertSame(InvoiceStatus::PAID, $invoice->status);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $entitlement->settlement_gate_status);
        $this->assertSame(1, ReceivableAllocation::withoutGlobalScopes()->where('receivable_id', $invoice->id)->count());
    }

    // =========================================================================
    // SCENARIO 3: Payment and Waiver running concurrently on same receivable
    // =========================================================================
    public function test_scenario_3_concurrent_payment_and_waiver_serialize_cleanly_without_deadlock(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('s3');
        ['invoice' => $invoice, 'entitlement' => $entitlement] = $this->createInvoiceAndEntitlement($f, '10000.00', '5000.0000', 'S3');

        // Payment for Rp 700,000 + Pending waiver for Rp 300,000 -> together they settle Rp 1,000,000 to PAID!
        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(app(PaymentReceiptService::class), $f['org']->id, $f['bank']->id, '700000.00', '2026-07-10', $f['maker'], $f['school']->id, null, $f['school']->name);

        $waiver = app(ReceivableWaiverService::class)->propose(
            $invoice->id, '300000.00', 'SK-PG-S3', 'Keringanan bersamaan pembayaran', $f['maker'], '2026-07-10', $f['acc5100']->id
        );

        $waiverWorkerCode = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[6];
while (microtime(true) < $target) { usleep(5000); }
try {
    $approver = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[5]);
    $approved = app(App\Domain\Receivable\Services\ReceivableWaiverService::class)->approve((int) $argv[4], $approver, '2026-07-10');
    echo json_encode(['ok' => true, 'waiver_id' => $approved->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;

        $results = $this->runParallelPhpWorkers([
            [
                'code' => $this->workerAllocatePartialCode(),
                'args' => [(string) $f['org']->id, (string) $receipt->id, (string) $invoice->id, (string) $f['checker']->id, '700000.00'],
            ],
            [
                'code' => $waiverWorkerCode,
                'args' => [(string) $f['org']->id, (string) $waiver->id, (string) $f['admin']->id],
            ],
        ]);

        $this->assertNoDeadlock($results, 'Scenario 3');
        $this->assertCount(2, array_filter($results, fn ($r) => ($r['ok'] ?? false) === true), 'Both non-overlapping payment (700k) and waiver (300k) must serialize cleanly and succeed.');

        $invoice->refresh();
        $entitlement->refresh();
        $this->assertSame('700000.00', (string) $invoice->paid_amount);
        $this->assertSame('300000.00', (string) $invoice->waived_amount);
        $this->assertSame('0.00', (string) $invoice->outstanding_amount);
        $this->assertSame(InvoiceStatus::PAID, $invoice->status);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $entitlement->settlement_gate_status);
    }

    // =========================================================================
    // SCENARIO 4: Payment and Reversal running concurrently on same receivable
    // =========================================================================
    public function test_scenario_4_concurrent_payment_and_reversal_maintain_consistent_gate_state(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('s4');
        ['invoice' => $invoice, 'entitlement' => $entitlement] = $this->createInvoiceAndEntitlement($f, '10000.00', '5000.0000', 'S4');

        // Start with partial payment #1 = Rp 600,000
        $receiptSvc = app(PaymentReceiptService::class);
        $r1 = VerifiedBankReceiptHelper::registerVerifiedTransfer($receiptSvc, $f['org']->id, $f['bank']->id, '600000.00', '2026-07-08', $f['maker'], $f['school']->id, null, $f['school']->name);
        $alloc1 = app(PaymentAllocationEngine::class)->allocatePartial(new AllocatePaymentDTO(
            paymentReceiptId: $r1->id, invoiceId: $invoice->id, allocationDate: '2026-07-08', allocationAmount: '600000.00', allowPartial: true
        ), $f['checker']);

        // Race: Worker A allocates partial payment #2 (Rp 400k) while Worker B reverses partial payment #1 (Rp 600k)
        $r2 = VerifiedBankReceiptHelper::registerVerifiedTransfer($receiptSvc, $f['org']->id, $f['bank']->id, '400000.00', '2026-07-10', $f['maker'], $f['school']->id, null, $f['school']->name);

        $results = $this->runParallelPhpWorkers([
            [
                'code' => $this->workerAllocatePartialCode(),
                'args' => [(string) $f['org']->id, (string) $r2->id, (string) $invoice->id, (string) $f['checker']->id, '400000.00'],
            ],
            [
                'code' => $this->workerReverseAllocationCode(),
                'args' => [(string) $f['org']->id, (string) $alloc1->id, (string) $f['admin']->id],
            ],
        ]);

        $this->assertNoDeadlock($results, 'Scenario 4');
        $this->assertCount(2, array_filter($results, fn ($r) => ($r['ok'] ?? false) === true));

        // Regardless of order: net paid = 400,000, outstanding = 600,000, PARTIALLY_PAID, gate MUST be WAITING_SETTLEMENT!
        $invoice->refresh();
        $entitlement->refresh();
        $this->assertSame('400000.00', (string) $invoice->paid_amount);
        $this->assertSame('600000.00', (string) $invoice->outstanding_amount);
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID, $invoice->status);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $entitlement->settlement_gate_status);
    }

    // =========================================================================
    // SCENARIO 5: Two parallel reversals on the SAME FundRealization
    // =========================================================================
    public function test_scenario_5_two_parallel_reversals_on_same_fund_realization_prevent_double_restore(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('s5');
        ['invoice' => $invoice, 'entitlement' => $entitlement] = $this->createInvoiceAndEntitlement($f, '10000.00', '5000.0000', 'S5');

        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(app(PaymentReceiptService::class), $f['org']->id, $f['bank']->id, '1000000.00', '2026-07-10', $f['maker'], $f['school']->id, null, $f['school']->name);
        app(PaymentAllocationEngine::class)->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id, invoiceId: $invoice->id, allocationDate: '2026-07-10'
        ), $f['checker']);

        $realSvc = app(FundRealizationService::class);
        $real = $realSvc->createDraft([
            'organization_id' => $f['org']->id,
            'fund_allocation_id' => $f['fundAlloc']->id,
            'allocation_entitlement_id' => $entitlement->id,
            'bank_account_id' => $f['bank']->id,
            'realization_date' => '2026-07-12',
            'amount' => '500000.00',
            'description' => 'Realization S5',
        ], $f['maker']);
        $realSvc->submit($real->id, $f['maker']);
        $realSvc->approveAndPost($real->id, $f['admin']);

        $results = $this->runParallelPhpWorkers([
            [
                'code' => $this->workerReverseRealizationCode(),
                'args' => [(string) $f['org']->id, (string) $real->id, (string) $f['admin']->id],
            ],
            [
                'code' => $this->workerReverseRealizationCode(),
                'args' => [(string) $f['org']->id, (string) $real->id, (string) $f['admin']->id],
            ],
        ]);

        $this->assertNoDeadlock($results, 'Scenario 5');
        $this->assertCount(1, array_filter($results, fn ($r) => ($r['ok'] ?? false) === true));
        $this->assertCount(1, array_filter($results, fn ($r) => ($r['ok'] ?? false) === false));

        $entitlement->refresh();
        $this->assertSame('0.00', (string) $entitlement->disbursed_amount);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $entitlement->settlement_gate_status);
        $this->assertSame(FundRealization::STATUS_REVERSED, $real->fresh()->status);
    }

    // =========================================================================
    // SCENARIO 6: Two parallel reversals on DIFFERENT realizations of SAME entitlement
    // =========================================================================
    public function test_scenario_6_parallel_reversals_of_different_realizations_on_same_entitlement_zero_lost_update(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('s6');
        ['invoice' => $invoice, 'entitlement' => $entitlement] = $this->createInvoiceAndEntitlement($f, '10000.00', '5000.0000', 'S6');

        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(app(PaymentReceiptService::class), $f['org']->id, $f['bank']->id, '1000000.00', '2026-07-10', $f['maker'], $f['school']->id, null, $f['school']->name);
        app(PaymentAllocationEngine::class)->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id, invoiceId: $invoice->id, allocationDate: '2026-07-10'
        ), $f['checker']);

        $realSvc = app(FundRealizationService::class);
        $real1 = $realSvc->createDraft([
            'organization_id' => $f['org']->id, 'fund_allocation_id' => $f['fundAlloc']->id,
            'allocation_entitlement_id' => $entitlement->id, 'bank_account_id' => $f['bank']->id,
            'realization_date' => '2026-07-12', 'amount' => '200000.00', 'description' => 'Realization S6 #1',
        ], $f['maker']);
        $realSvc->submit($real1->id, $f['maker']);
        $realSvc->approveAndPost($real1->id, $f['admin']);

        $real2 = $realSvc->createDraft([
            'organization_id' => $f['org']->id, 'fund_allocation_id' => $f['fundAlloc']->id,
            'allocation_entitlement_id' => $entitlement->id, 'bank_account_id' => $f['bank']->id,
            'realization_date' => '2026-07-13', 'amount' => '300000.00', 'description' => 'Realization S6 #2',
        ], $f['maker']);
        $realSvc->submit($real2->id, $f['maker']);
        $realSvc->approveAndPost($real2->id, $f['admin']);

        $this->assertSame('500000.00', (string) $entitlement->fresh()->disbursed_amount);

        $results = $this->runParallelPhpWorkers([
            [
                'code' => $this->workerReverseRealizationCode(),
                'args' => [(string) $f['org']->id, (string) $real1->id, (string) $f['admin']->id],
            ],
            [
                'code' => $this->workerReverseRealizationCode(),
                'args' => [(string) $f['org']->id, (string) $real2->id, (string) $f['admin']->id],
            ],
        ]);

        $this->assertNoDeadlock($results, 'Scenario 6');
        $this->assertCount(2, array_filter($results, fn ($r) => ($r['ok'] ?? false) === true));

        $entitlement->refresh();
        $this->assertSame('0.00', (string) $entitlement->disbursed_amount);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $entitlement->settlement_gate_status);
        $this->assertSame('0.00', (string) $f['fundAlloc']->fresh()->disbursed_amount);
    }

    // =========================================================================
    // SCENARIO 7: Payment Reversal concurrent with Fund Realization approveAndPost
    // =========================================================================
    public function test_scenario_7_payment_reversal_concurrent_with_fund_realization_has_zero_deadlock(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('s7');
        ['invoice' => $invoice, 'entitlement' => $entitlement] = $this->createInvoiceAndEntitlement($f, '10000.00', '5000.0000', 'S7');

        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(app(PaymentReceiptService::class), $f['org']->id, $f['bank']->id, '1000000.00', '2026-07-10', $f['maker'], $f['school']->id, null, $f['school']->name);
        $alloc = app(PaymentAllocationEngine::class)->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id, invoiceId: $invoice->id, allocationDate: '2026-07-10'
        ), $f['checker']);

        // Prepare pending realization while invoice is PAID
        $realSvc = app(FundRealizationService::class);
        $real = $realSvc->createDraft([
            'organization_id' => $f['org']->id, 'fund_allocation_id' => $f['fundAlloc']->id,
            'allocation_entitlement_id' => $entitlement->id, 'bank_account_id' => $f['bank']->id,
            'realization_date' => '2026-07-12', 'amount' => '500000.00', 'description' => 'Realization S7 Race',
        ], $f['maker']);
        $realSvc->submit($real->id, $f['maker']);

        $results = $this->runParallelPhpWorkers([
            [
                'code' => $this->workerReverseAllocationCode(),
                'args' => [(string) $f['org']->id, (string) $alloc->id, (string) $f['admin']->id],
            ],
            [
                'code' => $this->workerApproveRealizationCode(),
                'args' => [(string) $f['org']->id, (string) $real->id, (string) $f['admin']->id],
            ],
        ]);

        $this->assertNoDeadlock($results, 'Scenario 7');

        $revRes = $results[0];
        $realRes = $results[1];
        $this->assertTrue($revRes['ok'] === true, 'Payment reversal must succeed cleanly.');

        $invoice->refresh();
        $entitlement->refresh();
        $real->refresh();

        $this->assertSame(InvoiceStatus::ISSUED, $invoice->status);

        // Both valid serializations must satisfy strict invariant: disbursed_amount === SUM(POSTED realizations)
        if ($realRes['ok'] === true) {
            // Realization committed first -> payment reversal preserved disbursed entitlement state
            $this->assertSame(FundRealization::STATUS_POSTED, $real->status);
            $this->assertSame('500000.00', (string) $entitlement->disbursed_amount);
            $this->assertSame(AllocationEntitlement::GATE_DISBURSED, $entitlement->settlement_gate_status);
        } else {
            // Payment reversal committed first -> realization rejected with AllocationFullSettlementRequiredException
            $this->assertStringContainsString('AllocationFullSettlementRequiredException', (string) ($realRes['exception'] ?? ''));
            $this->assertSame(FundRealization::STATUS_PENDING_APPROVAL, $real->status);
            $this->assertSame('0.00', (string) $entitlement->disbursed_amount);
            $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $entitlement->settlement_gate_status);
        }
    }

    // =========================================================================
    // SCENARIO 8: Payment reversal racing with 2nd partial disbursement on entitlement
    // =========================================================================
    public function test_scenario_8_payment_reversal_racing_second_partial_disbursement_preserves_invariant(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('s8');
        ['invoice' => $invoice, 'entitlement' => $entitlement] = $this->createInvoiceAndEntitlement($f, '10000.00', '5000.0000', 'S8');

        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(app(PaymentReceiptService::class), $f['org']->id, $f['bank']->id, '1000000.00', '2026-07-10', $f['maker'], $f['school']->id, null, $f['school']->name);
        $alloc = app(PaymentAllocationEngine::class)->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id, invoiceId: $invoice->id, allocationDate: '2026-07-10'
        ), $f['checker']);

        $realSvc = app(FundRealizationService::class);
        // 1st partial disbursement Rp 200,000 already POSTED
        $real1 = $realSvc->createDraft([
            'organization_id' => $f['org']->id, 'fund_allocation_id' => $f['fundAlloc']->id,
            'allocation_entitlement_id' => $entitlement->id, 'bank_account_id' => $f['bank']->id,
            'realization_date' => '2026-07-12', 'amount' => '200000.00', 'description' => 'Realization S8 #1',
        ], $f['maker']);
        $realSvc->submit($real1->id, $f['maker']);
        $realSvc->approveAndPost($real1->id, $f['admin']);

        // 2nd partial disbursement Rp 300,000 pending approval
        $real2 = $realSvc->createDraft([
            'organization_id' => $f['org']->id, 'fund_allocation_id' => $f['fundAlloc']->id,
            'allocation_entitlement_id' => $entitlement->id, 'bank_account_id' => $f['bank']->id,
            'realization_date' => '2026-07-13', 'amount' => '300000.00', 'description' => 'Realization S8 #2',
        ], $f['maker']);
        $realSvc->submit($real2->id, $f['maker']);

        $results = $this->runParallelPhpWorkers([
            [
                'code' => $this->workerReverseAllocationCode(),
                'args' => [(string) $f['org']->id, (string) $alloc->id, (string) $f['admin']->id],
            ],
            [
                'code' => $this->workerApproveRealizationCode(),
                'args' => [(string) $f['org']->id, (string) $real2->id, (string) $f['admin']->id],
            ],
        ]);

        $this->assertNoDeadlock($results, 'Scenario 8');
        $this->assertTrue($results[0]['ok'] === true);

        $entitlement->refresh();
        $postedSum = '0.00';
        foreach (FundRealization::withoutGlobalScopes()->where('allocation_entitlement_id', $entitlement->id)->where('status', FundRealization::STATUS_POSTED)->pluck('amount') as $amt) {
            $postedSum = bcadd($postedSum, (string) $amt, 2);
        }

        // Strict invariant: disbursed_amount === SUM(valid posted realizations)
        $this->assertSame($postedSum, (string) $entitlement->disbursed_amount);
        if ($results[1]['ok'] === true) {
            $this->assertSame('500000.00', (string) $entitlement->disbursed_amount);
        } else {
            $this->assertStringContainsString('AllocationFullSettlementRequiredException', (string) ($results[1]['exception'] ?? ''));
            $this->assertSame('200000.00', (string) $entitlement->disbursed_amount);
        }
    }

    private function workerAllocateCode(): string
    {
        return <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[7];
while (microtime(true) < $target) { usleep(5000); }
try {
    $actor = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[6]);
    $alloc = app(App\Domain\Receivable\Services\PaymentAllocationEngine::class)->allocate(
        new App\Domain\Receivable\DTOs\AllocatePaymentDTO(
            paymentReceiptId: (int) $argv[4],
            invoiceId: (int) $argv[5],
            allocationDate: '2026-07-10'
        ),
        $actor
    );
    echo json_encode(['ok' => true, 'allocation_id' => $alloc->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;
    }

    private function workerAllocatePartialCode(): string
    {
        return <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[8];
while (microtime(true) < $target) { usleep(5000); }
try {
    $actor = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[6]);
    $alloc = app(App\Domain\Receivable\Services\PaymentAllocationEngine::class)->allocatePartial(
        new App\Domain\Receivable\DTOs\AllocatePaymentDTO(
            paymentReceiptId: (int) $argv[4],
            invoiceId: (int) $argv[5],
            allocationDate: '2026-07-10',
            allocationAmount: (string) $argv[7],
            allowPartial: true
        ),
        $actor
    );
    echo json_encode(['ok' => true, 'allocation_id' => $alloc->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;
    }

    private function workerReverseAllocationCode(): string
    {
        return <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[6];
while (microtime(true) < $target) { usleep(5000); }
try {
    $actor = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[5]);
    $rev = app(App\Domain\Receivable\Services\PaymentAllocationEngine::class)->reverse((int) $argv[4], 'PG concurrent reversal', $actor, '2026-07-15');
    echo json_encode(['ok' => true, 'allocation_id' => $rev->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;
    }

    private function workerApproveRealizationCode(): string
    {
        return <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[6];
while (microtime(true) < $target) { usleep(5000); }
try {
    $actor = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[5]);
    $posted = app(App\Domain\Fund\Services\FundRealizationService::class)->approveAndPost((int) $argv[4], $actor, '2026-07-15');
    echo json_encode(['ok' => true, 'realization_id' => $posted->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;
    }

    private function workerReverseRealizationCode(): string
    {
        return <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[6];
while (microtime(true) < $target) { usleep(5000); }
try {
    $actor = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[5]);
    $rev = app(App\Domain\Fund\Services\FundRealizationService::class)->reverse((int) $argv[4], $actor, 'PG concurrent realization reversal', '2026-07-16');
    echo json_encode(['ok' => true, 'realization_id' => $rev->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;
    }

    /**
     * @param  list<array{code: string, args: list<string>}>  $workers
     * @return list<array<string, mixed>>
     */
    private function runParallelPhpWorkers(array $workers): array
    {
        $pgDb = env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        $basePath = base_path();
        $startAt = microtime(true) + 1.0;

        $procs = [];
        $pipesList = [];
        foreach ($workers as $w) {
            $cmd = array_merge(
                [PHP_BINARY, '-r', $w['code'], $basePath, $pgDb],
                $w['args'],
                [(string) $startAt]
            );
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($proc);
            $procs[] = $proc;
            $pipesList[] = $pipes;
        }

        $results = [];
        foreach ($procs as $idx => $proc) {
            $stdout = stream_get_contents($pipesList[$idx][1]);
            $stderr = stream_get_contents($pipesList[$idx][2]);
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            proc_close($proc);

            $decoded = json_decode(trim((string) $stdout), true);
            $this->assertIsArray($decoded, "PG worker #{$idx} failed to return JSON. STDOUT={$stdout} STDERR={$stderr}");
            $results[] = $decoded;
        }

        return $results;
    }
}
