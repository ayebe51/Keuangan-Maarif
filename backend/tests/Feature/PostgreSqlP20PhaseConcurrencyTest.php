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
use App\Domain\Bank\Services\BankTransactionSplitService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\AllocationModel;
use App\Domain\Fund\Models\AllocationEntitlement;
use App\Domain\Fund\Models\AllocationPolicyRule;
use App\Domain\Fund\Models\Fund;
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
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Multi-Process Concurrency Verification for Phase 20 (P20.6 & P20.7).
 *
 * Strictly targets ONLY `maarif_keuangan_test` (`PG_TEST_DATABASE`) and cleans up all
 * temporary organizations/rows via PostgresTestCleanup in tearDown().
 */
class PostgreSqlP20PhaseConcurrencyTest extends TestCase
{
    /** @var list<int> */
    private array $createdOrgIds = [];

    private function skipIfNotPostgreSql(): void
    {
        try {
            config([
                'database.default' => 'pgsql',
                'database.connections.pgsql.database' => env('PG_TEST_DATABASE', 'maarif_keuangan_test'),
            ]);
            DB::purge('pgsql');
            if (DB::connection('pgsql')->getDriverName() !== 'pgsql') {
                $this->markTestSkipped('PostgreSQL connection is not active.');
            }
            DB::connection('pgsql')->select('SELECT 1');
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
                            $conn->table('bank_transaction_splits')->where('organization_id', $orgId)->delete();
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
                            $conn->table('receivable_allocations')->where('organization_id', $orgId)->delete();
                            $conn->table('payment_receipts')->where('organization_id', $orgId)->delete();
                            $conn->table('receivable_ledger_entries')->where('organization_id', $orgId)->delete();
                            $conn->table('invoice_items')->where('organization_id', $orgId)->delete();
                            $conn->table('receivables')->where('organization_id', $orgId)->delete();
                            $conn->table('billing_types')->where('organization_id', $orgId)->delete();
                            $conn->table('counterparties')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_entry_sources')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_lines')->where('organization_id', $orgId)->delete();
                            $conn->table('journal_entries')->where('organization_id', $orgId)->delete();
                            $conn->table('business_transactions')->where('organization_id', $orgId)->delete();
                            $conn->table('bank_transactions')->where('organization_id', $orgId)->delete();
                            $conn->table('bank_accounts')->where('organization_id', $orgId)->delete();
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
     * @return array{org: Organization, maker: User, checker: User, bank: BankAccount, period: FiscalPeriod, acc1130: Account, acc1210: Account, acc2110: Account, acc3100: Account, acc4110: Account, acc4120: Account}
     */
    private function createIsolatedFixtures(string $tag): array
    {
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
        $suffix = $tag.'-'.uniqid();
        $org = Organization::create([
            'name' => "Org P208 {$suffix}",
            'code' => "P208-{$suffix}",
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
        $checker->assignRole(Role::findByName(Role::ACCOUNTING_ADMIN, 'sanctum'));

        $acc1130 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1130')->firstOrFail();
        $acc1210 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1210')->firstOrFail();
        $acc2110 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '2110')->firstOrFail();
        $acc3100 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '3100')->firstOrFail();
        $acc4110 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '4110')->firstOrFail();
        $acc4120 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '4120')->firstOrFail();

        $bank = BankAccount::create([
            'organization_id' => $org->id,
            'bank_name' => 'BRI',
            'account_number' => 'P208-'.substr(md5($suffix), 0, 10),
            'account_name' => 'BRI Giro 304 Test',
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

        return compact('org', 'maker', 'checker', 'bank', 'period', 'acc1130', 'acc1210', 'acc2110', 'acc3100', 'acc4110', 'acc4120');
    }

    public function test_concurrent_bank_split_post_under_pg_lock_for_update_prevents_duplicate_journal(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('split');

        $bankTx = BankTransaction::create([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank']->id,
            'transaction_date' => '2026-07-15',
            'value_date' => '2026-07-15',
            'description' => 'Concurrent 1-to-N Split Race',
            'reference_number' => 'REF-PG-SPLIT-'.uniqid(),
            'direction' => BankTransactionDirection::IN,
            'amount' => '6000000.00',
            'fingerprint' => hash('sha256', uniqid('fp_pg_', true)),
            'balance_after' => '20000000.00',
        ]);

        app(BankTransactionSplitService::class)->split($bankTx->id, [
            ['amount' => '4000000.00', 'target_account_id' => $f['acc4110']->id, 'description' => 'Split 1'],
            ['amount' => '2000000.00', 'target_account_id' => $f['acc4120']->id, 'description' => 'Split 2'],
        ], $f['maker']);

        $results = $this->runParallelPhpWorkers(
            workerCode: <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[6];
while (microtime(true) < $target) { usleep(5000); }
try {
    $checker = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[5]);
    $res = app(App\Domain\Bank\Services\BankTransactionSplitService::class)->approveAndPostComposite((int) $argv[4], $checker);
    echo json_encode(['ok' => true, 'journal_id' => $res['journal_entry']->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP,
            workerArgsList: [
                [(string) $f['org']->id, (string) $bankTx->id, (string) $f['checker']->id],
                [(string) $f['org']->id, (string) $bankTx->id, (string) $f['checker']->id],
            ]
        );

        $successes = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === true);
        $failures = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === false);

        $this->assertCount(1, $successes, 'EXACTLY 1 worker MUST post the split composite journal.');
        $this->assertCount(1, $failures, 'Concurrent second worker MUST be blocked cleanly under FOR UPDATE.');

        $journalCount = JournalEntry::withoutGlobalScopes()->where('organization_id', $f['org']->id)->count();
        $this->assertSame(1, $journalCount);
    }

    public function test_concurrent_entitlement_disbursement_respects_entitled_cap_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedFixtures('ent');

        // Seed Giro 304 Opening Cash Rp 50M
        $posting = app(JournalPostingService::class);
        $ob = $posting->createDraft([
            'organization_id' => $f['org']->id,
            'entry_date' => '2026-07-01',
            'entry_type' => JournalEntry::TYPE_OPENING_BALANCE,
            'reference' => 'OB-PG-P20',
            'description' => 'Saldo Awal Giro 304',
            'lines' => [
                ['account_id' => $f['acc1130']->id, 'debit' => '50000000.00', 'credit' => '0.00', 'bank_account_id' => $f['bank']->id],
                ['account_id' => $f['acc3100']->id, 'debit' => '0.00', 'credit' => '50000000.00'],
            ],
        ], $f['maker']);
        $posting->post($ob, $f['checker']);

        $fund = app(FundService::class)->createFund([
            'organization_id' => $f['org']->id,
            'code' => 'FND-PG-2110',
            'name' => 'Fund PG Concurrency',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $f['acc2110']->id,
        ], $f['checker']);

        $allocSvc = app(FundAllocationService::class);
        $fundAlloc = $allocSvc->createDraft([
            'organization_id' => $f['org']->id,
            'fund_id' => $fund->id,
            'allocation_date' => '2026-07-01',
            'source_type' => 'opening_balance',
            'source_account_id' => $f['acc3100']->id,
            'allocated_amount' => '10000000.00',
            'description' => 'Alokasi Fund PG',
        ], $f['maker']);
        $allocSvc->submit($fundAlloc->id, $f['maker']);
        $allocSvc->approveAndPost($fundAlloc->id, $f['checker']);

        $school = Counterparty::create([
            'organization_id' => $f['org']->id,
            'code' => 'MI-PG-TEST',
            'name' => 'MI PG Test',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $bt = BillingType::create([
            'organization_id' => $f['org']->id,
            'code' => 'BT-PG-MODUL',
            'name' => 'Modul PG',
            'category' => 'incidental',
            'billing_cycle' => 'one_time',
            'target_account_id' => $f['acc4110']->id,
            'receivable_account_id' => $f['acc1210']->id,
            'revenue_recognition_mode' => 'full_accrual',
            'is_active' => true,
            'created_by' => $f['maker']->id,
        ]);

        $invSvc = app(InvoiceService::class);
        $invDraft = $invSvc->createDraft(new CreateInvoiceDTO(
            organizationId: $f['org']->id,
            counterpartyId: $school->id,
            bankAccountId: null,
            receivableType: ReceivableType::INCIDENTAL->value,
            billingPeriod: '2026-07',
            issueDate: '2026-07-02',
            dueDate: '2026-07-31',
            description: 'Tagihan PG Entitlement',
            items: [new InvoiceItemDTO(
                billingTypeId: $bt->id,
                tariffVersionId: null,
                itemName: 'Modul PG',
                quantity: 100,
                unitPrice: '50000.00',
            )],
        ), $f['maker']);
        $invoice = $invSvc->issue($invSvc->approve($invDraft, $f['checker']), $f['checker']);

        $policySvc = app(AllocationPolicyService::class);
        $policy = $policySvc->createDraft([
            'organization_id' => $f['org']->id,
            'policy_code' => 'PG-GATE-POL',
            'name' => 'Policy PG Concurrency',
            'academic_year' => '2026/2027',
            'effective_from' => '2026-07-01',
            'source_type' => 'MODUL_MI',
            'allocation_model' => AllocationModel::PER_UNIT_TARIFF->value,
            'requires_full_settlement' => true,
            'allow_supplier_advance' => false,
            'rules' => [
                ['layer_level' => 1, 'recipient_code' => 'KAMAD', 'recipient_name' => 'Kamad', 'is_supplier_advance_eligible' => false, 'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT, 'rate_value' => '30000.0000', 'target_fund_id' => $fund->id, 'target_account_id' => $f['acc2110']->id],
            ],
        ], $f['maker']);
        $policySvc->submit($policy->id, $f['maker']);
        $policy = $policySvc->approve($policy->id, $f['checker']);

        $entitlement = app(AllocationCalculationService::class)->accrueEntitlements(
            policy: $policy,
            input: ['units_count' => 100],
            receivableId: $invoice->id,
            fundAllocationId: $fundAlloc->id,
            counterpartyId: $school->id,
            batchKey: 'PG-RACE-1'
        )[0];

        // Fully settle invoice so entitlement unlocks (Rp 3,000,000.00 eligible)
        $receipt = app(PaymentReceiptService::class)->registerManual(new RegisterPaymentReceiptDTO(
            organizationId: $f['org']->id,
            bankAccountId: $f['bank']->id,
            receiptDate: '2026-07-10',
            amount: '5000000.00',
            counterpartyId: $school->id,
            paymentMethod: 'bank_transfer',
            payerName: $school->name,
        ), $f['maker']);

        app(PaymentAllocationEngine::class)->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $invoice->id,
            allocationDate: '2026-07-10'
        ), $f['checker']);

        $realSvc = app(FundRealizationService::class);
        $realIds = [];
        for ($i = 0; $i < 2; $i++) {
            $r = $realSvc->createDraft([
                'organization_id' => $f['org']->id,
                'fund_allocation_id' => $fundAlloc->id,
                'allocation_entitlement_id' => $entitlement->id,
                'bank_account_id' => $f['bank']->id,
                'realization_date' => '2026-07-18',
                'amount' => '2000000.00',
                'description' => "Concurrent Entitlement Disbursement #{$i}",
            ], $f['maker']);
            $realSvc->submit($r->id, $f['maker']);
            $realIds[] = $r->id;
        }

        $results = $this->runParallelPhpWorkers(
            workerCode: <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[6];
while (microtime(true) < $target) { usleep(5000); }
try {
    $checker = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[5]);
    $posted = app(App\Domain\Fund\Services\FundRealizationService::class)->approveAndPost((int) $argv[4], $checker);
    echo json_encode(['ok' => true, 'realization_id' => $posted->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP,
            workerArgsList: [
                [(string) $f['org']->id, (string) $realIds[0], (string) $f['checker']->id],
                [(string) $f['org']->id, (string) $realIds[1], (string) $f['checker']->id],
            ]
        );

        $successes = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === true);
        $failures = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === false);

        $this->assertCount(1, $successes, 'EXACTLY 1 worker MUST disburse Rp 2M from a Rp 3M entitlement.');
        $this->assertCount(1, $failures, 'Second Rp 2M worker MUST fail cleanly against remaining Rp 1M cap.');

        $entitlement->refresh();
        $this->assertSame('2000000.00', (string) $entitlement->disbursed_amount);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $entitlement->settlement_gate_status);
        $this->assertSame(1, FundRealization::withoutGlobalScopes()->where('organization_id', $f['org']->id)->where('status', FundRealization::STATUS_POSTED)->count());
    }

    /**
     * @param  list<list<string>>  $workerArgsList
     * @return list<array<string, mixed>>
     */
    private function runParallelPhpWorkers(string $workerCode, array $workerArgsList): array
    {
        $pgDb = env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        $basePath = base_path();
        $startAt = microtime(true) + 1.0;

        $procs = [];
        $pipesList = [];
        foreach ($workerArgsList as $args) {
            $cmd = array_merge(
                [PHP_BINARY, '-r', $workerCode, $basePath, $pgDb],
                array_slice($args, 0, 3),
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
