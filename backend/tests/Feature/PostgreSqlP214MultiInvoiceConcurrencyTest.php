<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Exceptions\BatchIdempotencyConflictException;
use App\Domain\Receivable\Exceptions\DuplicatePaymentSourceException;
use App\Domain\Receivable\Exceptions\InsufficientReceiptBalanceException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\PostgresTestCleanup;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Multi-Process Concurrency Verification for P21.4 (DEC-P214-02 & DEC-P214-03).
 *
 * Strictly targets ONLY `maarif_keuangan_test` (`PG_TEST_DATABASE`) and cleans up every
 * temporary organization/row in tearDown() leaving exact 0 delta.
 */
class PostgreSqlP214MultiInvoiceConcurrencyTest extends TestCase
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
     * @return array{org: Organization, maker: User, checker: User, bank: BankAccount, school: Counterparty, bt: BillingType}
     */
    private function createFixtures(string $tag): array
    {
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
        $suffix = $tag.'-'.uniqid();

        $org = Organization::create([
            'name' => "Org P214 {$suffix}",
            'code' => "P214-{$suffix}",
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

        $acc1130 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1130')->firstOrFail();
        $acc1210 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1210')->firstOrFail();
        $acc4110 = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '4110')->firstOrFail();

        $bank = BankAccount::create([
            'organization_id' => $org->id,
            'bank_name' => 'BRI',
            'account_number' => 'P214-'.substr(md5($suffix), 0, 10),
            'account_name' => 'BRI Giro 304 P214',
            'type' => BankAccount::TYPE_GIRO,
            'account_id' => $acc1130->id,
            'is_active' => true,
        ]);

        FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-07',
            'name' => 'Juli 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);

        $school = Counterparty::create([
            'organization_id' => $org->id,
            'code' => 'MI-'.substr(md5($suffix), 0, 6),
            'name' => "MI Ma'arif P214 {$tag}",
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $bt = BillingType::create([
            'organization_id' => $org->id,
            'code' => 'BT_P214_'.strtoupper($tag),
            'name' => "Tagihan P214 {$tag}",
            'category' => BillingCategory::INCIDENTAL->value,
            'billing_cycle' => BillingCycle::SEMESTER->value,
            'target_account_id' => $acc4110->id,
            'receivable_account_id' => $acc1210->id,
            'is_active' => true,
            'created_by' => $maker->id,
        ]);

        TenantContext::setTenantId((int) $org->id);

        return compact('org', 'maker', 'checker', 'bank', 'school', 'bt');
    }

    private function issueInvoice(array $f, string $amount, string $name): Receivable
    {
        $svc = app(InvoiceService::class);
        $draft = $svc->createDraft(new CreateInvoiceDTO(
            organizationId: $f['org']->id,
            counterpartyId: $f['school']->id,
            receivableType: ReceivableType::INCIDENTAL->value,
            issueDate: '2026-07-02',
            dueDate: '2026-07-31',
            billingPeriod: '2026-07',
            items: [new InvoiceItemDTO($f['bt']->id, null, $name, 1, $amount)],
            bankAccountId: $f['bank']->id
        ), $f['maker']);

        return $svc->issue($svc->approve($svc->submitForApproval($draft, $f['maker']), $f['checker']), $f['checker']);
    }

    // 1. Concurrent duplicate allocateMulti() with identical Idempotency-Key & payload -> 1 fresh + 1 replay, 0 duplicate allocations
    public function test_pg_concurrent_duplicate_multi_allocation_replays_cleanly_without_duplicates(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createFixtures('dup');

        $inv1 = $this->issueInvoice($f, '2000000.00', 'Modul MI');
        $inv2 = $this->issueInvoice($f, '2500000.00', 'LKS');
        $inv3 = $this->issueInvoice($f, '2000000.00', 'SK Guru');

        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            app(PaymentReceiptService::class),
            $f['org']->id,
            $f['bank']->id,
            '5000000.00',
            '2026-07-15',
            $f['maker'],
            $f['school']->id
        );

        $payloadJson = json_encode([
            'payment_receipt_id' => $receipt->id,
            'allocation_date' => '2026-07-15',
            'remaining_action' => 'keep_unallocated',
            'idempotency_key' => 'pg-p214-dup-'.uniqid(),
            'allocations' => [
                ['receivable_id' => $inv1->id, 'amount' => '2000000.00'],
                ['receivable_id' => $inv2->id, 'amount' => '2500000.00'],
                ['receivable_id' => $inv3->id, 'amount' => '500000.00'],
            ],
        ], JSON_THROW_ON_ERROR);

        $results = $this->runParallelPhpWorkers([
            ['code' => $this->workerAllocateMultiCode(), 'args' => [(string) $f['org']->id, (string) $f['checker']->id, $payloadJson]],
            ['code' => $this->workerAllocateMultiCode(), 'args' => [(string) $f['org']->id, (string) $f['checker']->id, $payloadJson]],
        ]);

        $this->assertTrue($results[0]['ok'], 'Worker 0 failed: '.json_encode($results[0]));
        $this->assertTrue($results[1]['ok'], 'Worker 1 failed: '.json_encode($results[1]));

        $replayedFlags = [$results[0]['replayed'], $results[1]['replayed']];
        sort($replayedFlags);
        $this->assertSame([false, true], $replayedFlags, 'Exactly 1 fresh execution and 1 idempotent replay expected.');

        $allocCount = ReceivableAllocation::withoutGlobalScopes()->where('organization_id', $f['org']->id)->count();
        $this->assertSame(3, $allocCount);

        $recon = app(SubledgerGlReconciliationService::class)->reconcile($f['org']->id);
        $this->assertSame('BALANCED', $recon['reconciliation_status']);
        $this->assertSame('1500000.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertSame('0.00', $recon['receivable_reconciliation']['discrepancy']);
    }

    // 2. Concurrent allocateMulti() with SAME Idempotency-Key & DIFFERENT payload -> 1 posts, 1 throws BatchIdempotencyConflictException (409)
    public function test_pg_concurrent_same_key_different_payload_rejects_with_409_conflict(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createFixtures('cfl');

        $inv1 = $this->issueInvoice($f, '1000000.00', 'Modul A');
        $inv2 = $this->issueInvoice($f, '1000000.00', 'LKS B');
        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            app(PaymentReceiptService::class),
            $f['org']->id,
            $f['bank']->id,
            '2000000.00',
            '2026-07-15',
            $f['maker'],
            $f['school']->id
        );

        $sharedKey = 'pg-p214-conflict-'.uniqid();
        $p1 = json_encode([
            'payment_receipt_id' => $receipt->id,
            'allocation_date' => '2026-07-15',
            'idempotency_key' => $sharedKey,
            'allocations' => [
                ['receivable_id' => $inv1->id, 'amount' => '1000000.00'],
                ['receivable_id' => $inv2->id, 'amount' => '500000.00'],
            ],
        ], JSON_THROW_ON_ERROR);
        $p2 = json_encode([
            'payment_receipt_id' => $receipt->id,
            'allocation_date' => '2026-07-15',
            'idempotency_key' => $sharedKey,
            'allocations' => [
                ['receivable_id' => $inv1->id, 'amount' => '1000000.00'],
                ['receivable_id' => $inv2->id, 'amount' => '750000.00'],
            ],
        ], JSON_THROW_ON_ERROR);

        $results = $this->runParallelPhpWorkers([
            ['code' => $this->workerAllocateMultiCode(), 'args' => [(string) $f['org']->id, (string) $f['checker']->id, $p1]],
            ['code' => $this->workerAllocateMultiCode(), 'args' => [(string) $f['org']->id, (string) $f['checker']->id, $p2]],
        ]);

        $succeeded = array_values(array_filter($results, fn ($r) => $r['ok'] === true));
        $failed = array_values(array_filter($results, fn ($r) => $r['ok'] === false));

        $this->assertCount(1, $succeeded);
        $this->assertCount(1, $failed);
        $this->assertSame(BatchIdempotencyConflictException::class, $failed[0]['exception']);
    }

    // 3. Concurrent allocateMulti() on overlapping invoices in REVERSE order ([invA, invB] vs [invB, invA]) -> ZERO deadlock (40P01)
    public function test_pg_concurrent_reverse_order_multi_allocation_has_zero_deadlock(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createFixtures('dlk');

        $invA = $this->issueInvoice($f, '2000000.00', 'Modul A');
        $invB = $this->issueInvoice($f, '2000000.00', 'LKS B');

        $r1 = VerifiedBankReceiptHelper::registerVerifiedTransfer(app(PaymentReceiptService::class), $f['org']->id, $f['bank']->id, '1500000.00', '2026-07-15', $f['maker'], $f['school']->id);
        $r2 = VerifiedBankReceiptHelper::registerVerifiedTransfer(app(PaymentReceiptService::class), $f['org']->id, $f['bank']->id, '1500000.00', '2026-07-15', $f['maker'], $f['school']->id);

        $p1 = json_encode([
            'payment_receipt_id' => $r1->id,
            'allocation_date' => '2026-07-15',
            'idempotency_key' => 'pg-dlk-1-'.uniqid(),
            'allocations' => [
                ['receivable_id' => $invA->id, 'amount' => '1000000.00'],
                ['receivable_id' => $invB->id, 'amount' => '500000.00'],
            ],
        ], JSON_THROW_ON_ERROR);
        $p2 = json_encode([
            'payment_receipt_id' => $r2->id,
            'allocation_date' => '2026-07-15',
            'idempotency_key' => 'pg-dlk-2-'.uniqid(),
            'allocations' => [
                ['receivable_id' => $invB->id, 'amount' => '1000000.00'],
                ['receivable_id' => $invA->id, 'amount' => '500000.00'],
            ],
        ], JSON_THROW_ON_ERROR);

        $results = $this->runParallelPhpWorkers([
            ['code' => $this->workerAllocateMultiCode(), 'args' => [(string) $f['org']->id, (string) $f['checker']->id, $p1]],
            ['code' => $this->workerAllocateMultiCode(), 'args' => [(string) $f['org']->id, (string) $f['checker']->id, $p2]],
        ]);

        foreach ($results as $r) {
            $this->assertTrue($r['ok'], 'Expected zero deadlock & both batches to succeed: '.json_encode($r));
        }

        $this->assertSame('500000.00', (string) $invA->fresh()->outstanding_amount);
        $this->assertSame('500000.00', (string) $invB->fresh()->outstanding_amount);

        $recon = app(SubledgerGlReconciliationService::class)->reconcile($f['org']->id);
        $this->assertSame('BALANCED', $recon['reconciliation_status']);
        $this->assertSame('1000000.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
    }

    // 4. Concurrent allocateMulti() competing on the SAME PaymentReceipt -> zero over-allocation, unallocated >= 0.00
    public function test_pg_concurrent_competing_batches_on_same_receipt_prevent_over_allocation(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createFixtures('rcp');

        $inv1 = $this->issueInvoice($f, '2000000.00', 'Modul 1');
        $inv2 = $this->issueInvoice($f, '2000000.00', 'LKS 2');
        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(app(PaymentReceiptService::class), $f['org']->id, $f['bank']->id, '2000000.00', '2026-07-15', $f['maker'], $f['school']->id);

        $p1 = json_encode([
            'payment_receipt_id' => $receipt->id,
            'allocation_date' => '2026-07-15',
            'idempotency_key' => 'pg-rcp-1-'.uniqid(),
            'allocations' => [
                ['receivable_id' => $inv1->id, 'amount' => '1000000.00'],
                ['receivable_id' => $inv2->id, 'amount' => '500000.00'],
            ],
        ], JSON_THROW_ON_ERROR);
        $p2 = json_encode([
            'payment_receipt_id' => $receipt->id,
            'allocation_date' => '2026-07-15',
            'idempotency_key' => 'pg-rcp-2-'.uniqid(),
            'allocations' => [
                ['receivable_id' => $inv1->id, 'amount' => '1000000.00'],
                ['receivable_id' => $inv2->id, 'amount' => '500000.00'],
            ],
        ], JSON_THROW_ON_ERROR);

        $results = $this->runParallelPhpWorkers([
            ['code' => $this->workerAllocateMultiCode(), 'args' => [(string) $f['org']->id, (string) $f['checker']->id, $p1]],
            ['code' => $this->workerAllocateMultiCode(), 'args' => [(string) $f['org']->id, (string) $f['checker']->id, $p2]],
        ]);

        $succeeded = array_values(array_filter($results, fn ($r) => $r['ok'] === true));
        $failed = array_values(array_filter($results, fn ($r) => $r['ok'] === false));

        $this->assertCount(1, $succeeded);
        $this->assertCount(1, $failed);
        $this->assertSame(InsufficientReceiptBalanceException::class, $failed[0]['exception']);

        $receipt->refresh();
        $this->assertSame('500000.00', (string) $receipt->unallocated_amount);
        $this->assertSame(2, ReceivableAllocation::withoutGlobalScopes()->where('organization_id', $f['org']->id)->count());
    }

    // 5. Concurrent linkBankTransaction() on the SAME Cash-In BankTransaction -> strictly 1 succeeds, 1 throws DuplicatePaymentSourceException
    public function test_pg_concurrent_link_bank_transaction_enforces_single_winner_409(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createFixtures('lnk');

        $receiptSvc = app(PaymentReceiptService::class);
        $claim1 = $receiptSvc->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank']->id,
            'receipt_date' => '2026-07-15',
            'amount' => '1000000.00',
            'counterparty_id' => $f['school']->id,
            'payment_method' => 'bank_transfer',
        ]), $f['maker']);
        $claim2 = $receiptSvc->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank']->id,
            'receipt_date' => '2026-07-15',
            'amount' => '1000000.00',
            'counterparty_id' => $f['school']->id,
            'payment_method' => 'bank_transfer',
        ]), $f['maker']);

        $bankTx = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $f['org']->id,
            $f['bank']->id,
            '1000000.00',
            '2026-07-15',
            $f['school']->id
        );

        $results = $this->runParallelPhpWorkers([
            ['code' => $this->workerLinkBankTxCode(), 'args' => [(string) $f['org']->id, (string) $f['maker']->id, (string) $claim1->id, (string) $bankTx->id]],
            ['code' => $this->workerLinkBankTxCode(), 'args' => [(string) $f['org']->id, (string) $f['maker']->id, (string) $claim2->id, (string) $bankTx->id]],
        ]);

        $succeeded = array_values(array_filter($results, fn ($r) => $r['ok'] === true));
        $failed = array_values(array_filter($results, fn ($r) => $r['ok'] === false));

        $this->assertCount(1, $succeeded);
        $this->assertCount(1, $failed);
        $this->assertSame(DuplicatePaymentSourceException::class, $failed[0]['exception']);

        $linkedCount = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $f['org']->id)
            ->where('bank_transaction_id', $bankTx->id)
            ->count();
        $this->assertSame(1, $linkedCount);
    }

    // 6. C-M2: Concurrent cross-period + cross-receipt + disjoint-invoice duplicate Idempotency-Key -> 1 succeeds, 1 throws 409 (ZERO 500 / ZERO double posting)
    public function test_pg_cm2_concurrent_cross_period_cross_receipt_disjoint_invoice_same_key_returns_409_not_500(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createFixtures('cm2');

        FiscalPeriod::create([
            'organization_id' => $f['org']->id,
            'code' => '2026-08',
            'name' => 'Agustus 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);

        $invA = $this->issueInvoice($f, '1000000.00', 'Modul Jul');
        $invB = $this->issueInvoice($f, '1000000.00', 'LKS Aug');

        $rJul = VerifiedBankReceiptHelper::registerVerifiedTransfer(app(PaymentReceiptService::class), $f['org']->id, $f['bank']->id, '1000000.00', '2026-07-15', $f['maker'], $f['school']->id);
        $rAug = VerifiedBankReceiptHelper::registerVerifiedTransfer(app(PaymentReceiptService::class), $f['org']->id, $f['bank']->id, '1000000.00', '2026-08-15', $f['maker'], $f['school']->id);

        $sharedKey = 'pg-cm2-disjoint-'.uniqid();
        $p1 = json_encode([
            'payment_receipt_id' => $rJul->id,
            'allocation_date' => '2026-07-15',
            'idempotency_key' => $sharedKey,
            'allocations' => [['receivable_id' => $invA->id, 'amount' => '1000000.00']],
        ], JSON_THROW_ON_ERROR);
        $p2 = json_encode([
            'payment_receipt_id' => $rAug->id,
            'allocation_date' => '2026-08-15',
            'idempotency_key' => $sharedKey,
            'allocations' => [['receivable_id' => $invB->id, 'amount' => '1000000.00']],
        ], JSON_THROW_ON_ERROR);

        $results = $this->runParallelPhpWorkers([
            ['code' => $this->workerAllocateMultiCode(), 'args' => [(string) $f['org']->id, (string) $f['checker']->id, $p1]],
            ['code' => $this->workerAllocateMultiCode(), 'args' => [(string) $f['org']->id, (string) $f['checker']->id, $p2]],
        ]);

        $succeeded = array_values(array_filter($results, fn ($r) => $r['ok'] === true));
        $failed = array_values(array_filter($results, fn ($r) => $r['ok'] === false));

        $this->assertCount(1, $succeeded, 'Exactly 1 worker must succeed: '.json_encode($results));
        $this->assertCount(1, $failed, 'Exactly 1 worker must fail with 409 conflict: '.json_encode($results));
        $this->assertSame(BatchIdempotencyConflictException::class, $failed[0]['exception']);

        $allocCount = ReceivableAllocation::withoutGlobalScopes()
            ->where('organization_id', $f['org']->id)
            ->count();
        $this->assertSame(1, $allocCount, 'Only 1 batch allocation may be committed.');

        $recon = app(SubledgerGlReconciliationService::class)->reconcile($f['org']->id);
        $this->assertSame('BALANCED', $recon['reconciliation_status']);
        $this->assertSame('1000000.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertSame('0.00', $recon['receivable_reconciliation']['discrepancy']);
    }

    private function workerAllocateMultiCode(): string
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
    $actor = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[4]);
    $payload = json_decode($argv[5], true, 512, JSON_THROW_ON_ERROR);
    $dto = App\Domain\Receivable\DTOs\AllocateMultiPaymentDTO::fromArray($payload);
    $res = app(App\Domain\Receivable\Services\PaymentAllocationEngine::class)->allocateMulti($dto, $actor);
    echo json_encode(['ok' => true, 'replayed' => $res['replayed'], 'allocated_count' => $res['allocated_count']]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
}
PHP;
    }

    private function workerLinkBankTxCode(): string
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
    $actor = App\Models\User::withoutGlobalScopes()->findOrFail((int) $argv[4]);
    $linked = app(App\Domain\Receivable\Services\PaymentReceiptService::class)->linkBankTransaction((int) $argv[5], (int) $argv[6], $actor);
    echo json_encode(['ok' => true, 'receipt_id' => $linked->id, 'status' => $linked->status->value]);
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
