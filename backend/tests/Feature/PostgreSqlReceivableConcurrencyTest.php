<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\WaiverStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\ReceivableWaiverService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Multi-Connection & Parallel Multi-Process Concurrency Suite (Subphase P8.8).
 *
 * Verifies real RDBMS row-level FOR UPDATE serialization and race-condition immunity for:
 * - RSK-15: 5 parallel OS processes racing to settle the exact same invoice simultaneously
 * - RSK-02: Real dual-connection row lock contention on payment_receipts (anti-double-allocation)
 * - RSK-13: TOCTOU serialization between FiscalPeriod close and ReceivableWaiver approval
 * - Concurrent double-approval race on the same pending ReceivableWaiver across 5 parallel processes
 */
class PostgreSqlReceivableConcurrencyTest extends TestCase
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

    private function openSeparatePdoConnection(): \PDO
    {
        $cfg = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $cfg['host'] ?? '127.0.0.1',
            $cfg['port'] ?? 5432,
            $cfg['database'] ?? env('PG_TEST_DATABASE', 'maarif_keuangan_test')
        );

        return new \PDO($dsn, $cfg['username'] ?? 'maarif', $cfg['password'] ?? 'maarif_secret_2026', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::setTenantId(null);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);

        if (! empty($this->createdOrgIds)) {
            try {
                config([
                    'database.default' => 'pgsql',
                    'database.connections.pgsql.database' => env('PG_TEST_DATABASE', 'maarif_keuangan_test'),
                ]);
                DB::purge('pgsql');
                $conn = DB::connection('pgsql');

                \Tests\Support\PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn) {
                    foreach ($this->createdOrgIds as $orgId) {
                        $conn->table('audit_logs')->where('organization_id', $orgId)->delete();
                        $conn->table('receivable_waivers')->where('organization_id', $orgId)->delete();
                        $conn->table('credit_balance_ledger_entries')->where('organization_id', $orgId)->delete();
                        $conn->table('receivable_ledger_entries')->where('organization_id', $orgId)->delete();
                        $conn->table('receivable_allocations')->where('organization_id', $orgId)->delete();
                        $conn->table('counterparty_credit_balances')->where('organization_id', $orgId)->delete();
                        $conn->table('payment_receipts')->where('organization_id', $orgId)->delete();
                        $conn->table('invoice_items')->where('organization_id', $orgId)->delete();
                        $conn->table('receivables')->where('organization_id', $orgId)->delete();
                        $conn->table('journal_entry_sources')->where('organization_id', $orgId)->delete();
                        $conn->table('journal_lines')->where('organization_id', $orgId)->delete();
                        $conn->table('journal_entries')->where('organization_id', $orgId)->delete();
                        $conn->table('business_transactions')->where('organization_id', $orgId)->delete();
                        $conn->table('billing_types')->where('organization_id', $orgId)->delete();
                        $conn->table('bank_accounts')->where('organization_id', $orgId)->delete();
                        $conn->table('counterparties')->where('organization_id', $orgId)->delete();
                        $conn->table('fiscal_periods')->where('organization_id', $orgId)->delete();
                        $conn->table('accounts')->where('organization_id', $orgId)->delete();
                        $conn->table('users')->where('organization_id', $orgId)->delete();
                        $conn->table('organizations')->where('id', $orgId)->delete();
                    }
                });
            } catch (\Throwable) {
                // Best-effort cleanup
            }
            $this->createdOrgIds = [];
        }

        parent::tearDown();
    }

    private function createIsolatedOrgFixtures(string $tag): array
    {
        TenantContext::setTenantId(null);
        $suffix = $tag.'-'.uniqid();
        $org = Organization::create([
            'name' => "Org P88 {$suffix}",
            'code' => "P88-{$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->createdOrgIds[] = (int) $org->id;

        $acc1120 = Account::create([
            'organization_id' => $org->id,
            'code' => '1120',
            'name' => 'Bank BRI Giro',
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
        $acc2200 = Account::create([
            'organization_id' => $org->id,
            'code' => '2200',
            'name' => 'Titipan Kas / Unapplied Cash',
            'account_type' => Account::TYPE_LIABILITY,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $acc4100 = Account::create([
            'organization_id' => $org->id,
            'code' => '4100',
            'name' => 'Pendapatan Iuran Madrasah',
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);
        $acc5100 = Account::create([
            'organization_id' => $org->id,
            'code' => '5100',
            'name' => 'Beban Operasional / Bantuan Sosial',
            'account_type' => Account::TYPE_EXPENSE,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $maker = User::factory()->create(['organization_id' => $org->id, 'is_active' => true]);
        $checker = User::factory()->create(['organization_id' => $org->id, 'is_active' => true]);

        $bankAccount = BankAccount::create([
            'organization_id' => $org->id,
            'account_number' => '8800'.random_int(100000, 999999),
            'bank_name' => 'Bank BRI',
            'account_name' => "Rekening {$suffix}",
            'account_id' => $acc1120->id,
            'is_active' => true,
        ]);

        $school = Counterparty::create([
            'organization_id' => $org->id,
            'name' => "MI Ma'arif {$suffix}",
            'code' => 'MI-'.substr(md5($suffix), 0, 8),
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $periodMar = FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-03',
            'name' => 'Maret 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);

        $bt = BillingType::create([
            'organization_id' => $org->id,
            'code' => 'IURAN_PG88',
            'name' => 'Iuran Rutin PG88',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $acc4100->id,
            'receivable_account_id' => $acc1210->id,
            'is_active' => true,
            'created_by' => $maker->id,
        ]);

        return compact(
            'org', 'acc1120', 'acc1210', 'acc2200', 'acc4100', 'acc5100',
            'maker', 'checker', 'bankAccount', 'school', 'periodMar', 'bt'
        );
    }

    private function issueInvoice(array $f, string $amount): Receivable
    {
        $svc = app(InvoiceService::class);
        $draft = $svc->createDraft(new CreateInvoiceDTO(
            organizationId: $f['org']->id,
            counterpartyId: $f['school']->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-01',
            dueDate: '2026-03-20',
            billingPeriod: '2026-03',
            items: [new InvoiceItemDTO($f['bt']->id, null, 'Iuran PG88', 1, $amount)],
            bankAccountId: $f['bankAccount']->id
        ), $f['maker']);

        $submitted = $svc->submitForApproval($draft, $f['maker']);
        $approved = $svc->approve($submitted, $f['checker']);

        return $svc->issue($approved, $f['checker']);
    }

    /**
     * RSK-02: Real dual-connection PostgreSQL FOR UPDATE row lock blocks concurrent double allocation
     * of the exact same PaymentReceipt.
     */
    public function test_rsk_02_concurrent_double_allocation_of_same_receipt_blocked_by_row_lock(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('rsk02');
        TenantContext::setTenantId($f['org']->id);

        $inv1 = $this->issueInvoice($f, '1000000.00');
        $inv2 = $this->issueInvoice($f, '1000000.00');
        $receipt = app(PaymentReceiptService::class)->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bankAccount']->id,
            'receipt_date' => '2026-03-10',
            'amount' => '1000000.00',
            'counterparty_id' => $f['school']->id,
        ]), $f['maker']);

        // Worker 1 acquires real row-level FOR UPDATE lock on payment_receipts via independent PDO connection
        $pdo = $this->openSeparatePdoConnection();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id FROM payment_receipts WHERE id = ? FOR UPDATE');
        $stmt->execute([$receipt->id]);

        try {
            // Worker 2 attempts allocation with 250ms lock_timeout -> MUST hit PostgreSQL 55P03 lock contention!
            DB::connection('pgsql')->statement("SET lock_timeout = '250ms'");
            try {
                app(PaymentAllocationEngine::class)->allocate(
                    new AllocatePaymentDTO($receipt->id, $inv1->id, '2026-03-10'),
                    $f['checker']
                );
                $this->fail('Worker 2 MUST block on FOR UPDATE row lock held by Worker 1.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('55P03', $e->getMessage());
            } finally {
                DB::connection('pgsql')->statement("SET lock_timeout = '0'");
            }
        } finally {
            $pdo->rollBack();
        }

        // Now allocate to inv1 cleanly, then verify inv2 is strictly rejected
        app(PaymentAllocationEngine::class)->allocate(
            new AllocatePaymentDTO($receipt->id, $inv1->id, '2026-03-10'),
            $f['checker']
        );

        $inv1->refresh();
        $inv2->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $inv1->status);
        $this->assertEquals(InvoiceStatus::ISSUED, $inv2->status);
        $this->assertEquals('1000000.00', (string) $inv2->outstanding_amount);
    }

    /**
     * RSK-13: TOCTOU race between FiscalPeriod close and ReceivableWaiver approval is strictly
     * serialized by PostgreSQL FOR UPDATE lock on fiscal_periods.
     */
    public function test_rsk_13_toctou_period_close_vs_waiver_approval_serialized_by_for_update(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('rsk13');
        TenantContext::setTenantId($f['org']->id);

        $invoice = $this->issueInvoice($f, '1000000.00');
        $waiver = app(ReceivableWaiverService::class)->propose(
            receivableId: $invoice->id,
            waiverAmount: '500000.00',
            waiverReason: 'TOCTOU period lock verification',
            legalBasisDocument: 'SK-TOCTOU-88',
            proposer: $f['maker'],
            waiverDate: '2026-03-20'
        );

        // Worker 1 locks fiscal_periods FOR UPDATE (mid-closing!)
        $pdo = $this->openSeparatePdoConnection();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id FROM fiscal_periods WHERE id = ? FOR UPDATE');
        $stmt->execute([$f['periodMar']->id]);

        try {
            DB::connection('pgsql')->statement("SET lock_timeout = '250ms'");
            try {
                app(ReceivableWaiverService::class)->approve($waiver->id, $f['checker']);
                $this->fail('Waiver approval MUST wait on fiscal_periods FOR UPDATE lock.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('55P03', $e->getMessage());
            } finally {
                DB::connection('pgsql')->statement("SET lock_timeout = '0'");
            }

            // Worker 1 finalizes closing the period and commits
            $upd = $pdo->prepare("UPDATE fiscal_periods SET status = 'closed', closed_at = NOW(), closed_by = ? WHERE id = ?");
            $upd->execute([$f['checker']->id, $f['periodMar']->id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Immediately after Worker 1 commits, Worker 2 sees status = 'closed' and throws ClosedFiscalPeriodException
        $this->expectException(ClosedFiscalPeriodException::class);
        app(ReceivableWaiverService::class)->approve($waiver->id, $f['checker']);
    }

    /**
     * RSK-15: True multi-process parallel race on live PostgreSQL 16.11 —
     * 5 independent OS PHP worker processes simultaneously attempt to settle the SAME Rp 1.000.000 invoice
     * using 5 distinct Rp 1.000.000 receipts. EXACTLY 1 MUST succeed, 4 MUST reject cleanly,
     * with ZERO negative balance, ZERO duplicate GL, and 0.00 GL-to-Subledger discrepancy!
     */
    public function test_rsk_15_parallel_multi_process_allocation_race_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('rsk15');
        TenantContext::setTenantId($f['org']->id);

        $invoice = $this->issueInvoice($f, '1000000.00');
        $receiptIds = [];
        $receiptSvc = app(PaymentReceiptService::class);
        for ($i = 0; $i < 5; $i++) {
            $r = $receiptSvc->registerManual(RegisterPaymentReceiptDTO::fromArray([
                'organization_id' => $f['org']->id,
                'bank_account_id' => $f['bankAccount']->id,
                'receipt_date' => '2026-03-15',
                'amount' => '1000000.00',
                'counterparty_id' => $f['school']->id,
            ]), $f['maker']);
            $receiptIds[] = $r->id;
        }

        $pgDb = env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        $basePath = base_path();
        $startAt = microtime(true) + 1.0;

        $workerCode = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql.database' => $argv[2]]);
Illuminate\Support\Facades\DB::purge('pgsql');
App\Domain\Organization\Services\TenantContext::setTenantId((int) $argv[3]);
$target = (float) $argv[7];
while (microtime(true) < $target) { usleep(5000); }
try {
    $actor = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[6]);
    $alloc = app(App\Domain\Receivable\Services\PaymentAllocationEngine::class)->allocate(
        new App\Domain\Receivable\DTOs\AllocatePaymentDTO((int) $argv[5], (int) $argv[4], '2026-03-15'),
        $actor
    );
    echo json_encode(['ok' => true, 'allocation_id' => $alloc->id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;

        $procs = [];
        $pipesList = [];
        foreach ($receiptIds as $rid) {
            $cmd = [
                PHP_BINARY, '-r', $workerCode,
                $basePath, $pgDb, (string) $f['org']->id, (string) $invoice->id, (string) $rid, (string) $f['checker']->id, (string) $startAt,
            ];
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
            $this->assertIsArray($decoded, "Worker #{$idx} failed to return JSON. STDOUT={$stdout} STDERR={$stderr}");
            $results[] = $decoded;
        }

        $successes = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === true);
        $failures = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === false);

        $this->assertCount(1, $successes, 'EXACTLY 1 parallel worker MUST win the invoice settlement race.');
        $this->assertCount(4, $failures, 'EXACTLY 4 parallel workers MUST be rejected cleanly.');

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);
        $this->assertEquals('1000000.00', (string) $invoice->paid_amount);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
        $this->assertEquals(1, ReceivableAllocation::withoutGlobalScopes()->where('receivable_id', $invoice->id)->count());

        $recon = app(SubledgerGlReconciliationService::class)->reconcile($f['org']->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('0.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertEquals('0.00', $recon['receivable_reconciliation']['discrepancy']);
    }

    /**
     * Concurrent waiver approval race across 5 parallel OS processes on PostgreSQL 16.11:
     * EXACTLY 1 approval succeeds, 4 fail with InvalidWaiverStateException, ZERO duplicate GL journal!
     */
    public function test_parallel_multi_process_waiver_approval_prevents_double_posting_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('wvr-race');
        TenantContext::setTenantId($f['org']->id);

        $invoice = $this->issueInvoice($f, '1000000.00');
        $waiver = app(ReceivableWaiverService::class)->propose(
            receivableId: $invoice->id,
            waiverAmount: '400000.00',
            waiverReason: 'Parallel waiver approval stress test',
            legalBasisDocument: 'SK-RACE-88',
            proposer: $f['maker'],
            waiverDate: '2026-03-18'
        );

        $pgDb = env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        $basePath = base_path();
        $startAt = microtime(true) + 1.0;

        $workerCode = <<<'PHP'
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
    $actor = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[5]);
    $approved = app(App\Domain\Receivable\Services\ReceivableWaiverService::class)->approve((int) $argv[4], $actor);
    echo json_encode(['ok' => true, 'journal_id' => $approved->journal_entry_id]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;

        $procs = [];
        $pipesList = [];
        for ($i = 0; $i < 5; $i++) {
            $cmd = [
                PHP_BINARY, '-r', $workerCode,
                $basePath, $pgDb, (string) $f['org']->id, (string) $waiver->id, (string) $f['checker']->id, (string) $startAt,
            ];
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
            $this->assertIsArray($decoded, "Waiver worker #{$idx} failed to return JSON. STDOUT={$stdout} STDERR={$stderr}");
            $results[] = $decoded;
        }

        $successes = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === true);
        $failures = array_filter($results, fn (array $r) => ($r['ok'] ?? false) === false);

        $this->assertCount(1, $successes, 'EXACTLY 1 parallel worker MUST win waiver approval.');
        $this->assertCount(4, $failures, 'EXACTLY 4 parallel workers MUST fail cleanly.');

        $waiver->refresh();
        $invoice->refresh();
        $this->assertEquals(WaiverStatus::APPROVED, $waiver->status);
        $this->assertEquals('400000.00', (string) $invoice->waived_amount);
        $this->assertEquals('600000.00', (string) $invoice->outstanding_amount);

        // Total posted journals in this org: 1 issuance + 1 waiver = EXACTLY 2 (zero duplicate waiver journal!)
        $this->assertEquals(2, JournalEntry::withoutGlobalScopes()->where('organization_id', $f['org']->id)->count());

        $recon = app(SubledgerGlReconciliationService::class)->reconcile($f['org']->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('600000.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertEquals('0.00', $recon['receivable_reconciliation']['discrepancy']);
    }
}
