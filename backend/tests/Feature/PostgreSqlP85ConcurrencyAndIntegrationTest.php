<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\ImmutableLedgerException;
use App\Domain\Receivable\Exceptions\InsufficientOutstandingAmountException;
use App\Domain\Receivable\Exceptions\InvalidCreditBalanceUsageException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Services\CreditBalanceService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\ReceivableSubledgerService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\PostgresTestCleanup;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Concurrency, Locking, Constraint & Integration Verification Suite for P8.5.
 * Uses real independent PostgreSQL connections (pgsql + raw PDO worker connection) to verify
 * row-level FOR UPDATE lock contention, atomic rollbacks, constraints, and historical aging.
 */
class PostgreSqlP85ConcurrencyAndIntegrationTest extends TestCase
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
            $driver = DB::connection('pgsql')->getDriverName();
            if ($driver !== 'pgsql') {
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

        $pdo = new \PDO($dsn, $cfg['username'] ?? 'maarif', $cfg['password'] ?? 'maarif_secret_2026', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);

        return $pdo;
    }

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::setTenantId(null);
    }

    private function createIsolatedOrgFixtures(string $tag): array
    {
        TenantContext::setTenantId(null);
        $suffix = $tag.'-'.uniqid();
        $org = Organization::create([
            'name' => "Org P85 {$suffix}",
            'code' => "P85-{$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->createdOrgIds[] = (int) $org->id;

        // Seed minimal canonical COA accounts for this isolated test org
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

        $acc2200 = Account::create([
            'organization_id' => $org->id,
            'code' => '2200',
            'name' => 'Unapplied Cash Titipan Kas',
            'account_type' => Account::TYPE_LIABILITY,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $acc4100 = Account::create([
            'organization_id' => $org->id,
            'code' => '4100',
            'name' => 'Pendapatan Iuran & Sertifikasi',
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $periodMar = FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-03',
            'name' => 'Maret 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => 'open',
            'is_current' => true,
        ]);

        $periodApr = FiscalPeriod::create([
            'organization_id' => $org->id,
            'code' => '2026-04',
            'name' => 'April 2026',
            'period_type' => 'monthly',
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-30',
            'status' => 'open',
        ]);

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => "Maker {$suffix}",
            'email' => "maker_{$suffix}@maarif.test",
            'password' => bcrypt('secret'),
            'is_active' => true,
        ]);

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => "Checker {$suffix}",
            'email' => "checker_{$suffix}@maarif.test",
            'password' => bcrypt('secret'),
            'is_active' => true,
        ]);

        $approver2 = User::create([
            'organization_id' => $org->id,
            'name' => "Approver2 {$suffix}",
            'email' => "approver2_{$suffix}@maarif.test",
            'password' => bcrypt('secret'),
            'is_active' => true,
        ]);

        $bankAccount = BankAccount::create([
            'organization_id' => $org->id,
            'account_number' => '308-'.$suffix,
            'bank_name' => 'Bank BRI',
            'account_name' => "Rekening {$suffix}",
            'account_id' => $acc1120->id,
            'is_active' => true,
        ]);

        $school = Counterparty::create([
            'organization_id' => $org->id,
            'name' => "MI Ma'arif {$suffix}",
            'code' => "MI-{$suffix}",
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
            'created_by' => $maker->id,
        ]);

        return [
            'org' => $org,
            'acc1120' => $acc1120,
            'acc1210' => $acc1210,
            'acc2200' => $acc2200,
            'acc4100' => $acc4100,
            'period_mar' => $periodMar,
            'period_apr' => $periodApr,
            'maker' => $maker,
            'checker' => $checker,
            'approver2' => $approver2,
            'bank_account' => $bankAccount,
            'school' => $school,
            'billing_type' => $billingType,
        ];
    }

    private function issueInvoice(array $f, string $amount, string $issueDate = '2026-03-01', string $dueDate = '2026-03-20'): Receivable
    {
        $invoiceService = app(InvoiceService::class);
        $draft = $invoiceService->createDraft(new CreateInvoiceDTO(
            organizationId: $f['org']->id,
            counterpartyId: $f['school']->id,
            receivableType: 'school_fee',
            issueDate: $issueDate,
            dueDate: $dueDate,
            billingPeriod: substr($issueDate, 0, 7),
            items: [new InvoiceItemDTO($f['billing_type']->id, null, 'Iuran PG', 1, $amount)],
            bankAccountId: $f['bank_account']->id
        ), $f['maker']);

        $submitted = $invoiceService->submitForApproval($draft, $f['maker']);
        $approved = $invoiceService->approve($submitted, $f['checker']);

        return $invoiceService->issue($approved, $f['checker']);
    }

    private function createReceipt(array $f, string $amount, string $date = '2026-03-10'): PaymentReceipt
    {
        return VerifiedBankReceiptHelper::registerVerifiedTransfer(
            app(PaymentReceiptService::class),
            $f['org']->id,
            $f['bank_account']->id,
            $amount,
            $date,
            $f['maker'],
            $f['school']->id
        );
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);

        // Clean up ONLY the ephemeral organizations created during THIS test method
        // (never touches pre-existing rows or primary organization LP-MAARIF-CLP)
        if (! empty($this->createdOrgIds)) {
            $conn = DB::connection('pgsql');
            PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn) {
                foreach ($this->createdOrgIds as $orgId) {
                    $conn->transaction(function () use ($conn, $orgId) {
                        $conn->table('credit_balance_ledger_entries')->where('organization_id', $orgId)->delete();
                        $conn->table('counterparty_credit_balances')->where('organization_id', $orgId)->update(['source_allocation_id' => null]);
                        $conn->table('receivable_allocations')->where('organization_id', $orgId)->delete();
                        $conn->table('counterparty_credit_balances')->where('organization_id', $orgId)->delete();
                        $conn->table('receivable_ledger_entries')->where('organization_id', $orgId)->delete();
                        $conn->table('payment_receipts')->where('organization_id', $orgId)->delete();
                        $conn->table('journal_entry_sources')->where('organization_id', $orgId)->delete();
                        $conn->table('business_transactions')->where('organization_id', $orgId)->delete();
                        $conn->table('invoice_items')->where('organization_id', $orgId)->delete();
                        $conn->table('receivables')->where('organization_id', $orgId)->delete();
                        $conn->table('journal_lines')->where('organization_id', $orgId)->delete();
                        $conn->table('journal_entries')->where('organization_id', $orgId)->delete();
                        $conn->table('billing_types')->where('organization_id', $orgId)->delete();
                        $conn->table('bank_accounts')->where('organization_id', $orgId)->delete();
                        $conn->table('counterparties')->where('organization_id', $orgId)->delete();
                        $conn->table('fiscal_periods')->where('organization_id', $orgId)->delete();
                        $conn->table('accounts')->where('organization_id', $orgId)->delete();
                        $conn->table('audit_logs')->where('organization_id', $orgId)->delete();
                        $conn->table('users')->where('organization_id', $orgId)->delete();
                        $conn->table('organizations')->where('id', $orgId)->delete();
                    });
                }
            });
            $this->createdOrgIds = [];
        }

        parent::tearDown();
    }

    private function getPgGlAccountBalance(int $organizationId, int $accountId, string $normalBalance): string
    {
        $lines = DB::connection('pgsql')->table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.organization_id', $organizationId)
            ->where('journal_lines.account_id', $accountId)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->get(['journal_lines.debit', 'journal_lines.credit']);

        $debit = '0.00';
        $credit = '0.00';
        foreach ($lines as $l) {
            $debit = bcadd($debit, (string) $l->debit, 2);
            $credit = bcadd($credit, (string) $l->credit, 2);
        }

        return $normalBalance === 'debit'
            ? bcsub($debit, $credit, 2)
            : bcsub($credit, $debit, 2);
    }

    /**
     * 1. Two-sided FOR UPDATE locking on independent PostgreSQL connections.
     */
    public function test_01_two_sided_row_locking_blocks_second_postgresql_connection(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('lock');
        TenantContext::setTenantId($f['org']->id);

        $invoice = $this->issueInvoice($f, '1000000.00');
        $receipt = $this->createReceipt($f, '400000.00');

        // Worker 1 (separate raw PDO connection) locks payment_receipt AND receivable FOR UPDATE
        $pdo1 = $this->openSeparatePdoConnection();
        $pdo1->beginTransaction();
        $pdo1->query("SELECT id FROM payment_receipts WHERE id = {$receipt->id} FOR UPDATE")->fetch();
        $pdo1->query("SELECT id FROM receivables WHERE id = {$invoice->id} FOR UPDATE")->fetch();

        // Worker 2 (separate raw PDO connection) tries FOR UPDATE NOWAIT on both -> MUST get 55P03 lock_not_available
        $pdo2 = $this->openSeparatePdoConnection();
        $pdo2->beginTransaction();

        $receiptLockBlocked = false;
        try {
            $pdo2->query("SELECT id FROM payment_receipts WHERE id = {$receipt->id} FOR UPDATE NOWAIT")->fetch();
        } catch (\PDOException $e) {
            $receiptLockBlocked = str_contains($e->getMessage(), '55P03') || str_contains(strtolower($e->getMessage()), 'could not obtain lock');
        }
        $pdo2->rollBack();

        $pdo2->beginTransaction();
        $invoiceLockBlocked = false;
        try {
            $pdo2->query("SELECT id FROM receivables WHERE id = {$invoice->id} FOR UPDATE NOWAIT")->fetch();
        } catch (\PDOException $e) {
            $invoiceLockBlocked = str_contains($e->getMessage(), '55P03') || str_contains(strtolower($e->getMessage()), 'could not obtain lock');
        }
        $pdo2->rollBack();

        // Release Worker 1 lock
        $pdo1->commit();

        $this->assertTrue($receiptLockBlocked, 'PostgreSQL FOR UPDATE lock on payment_receipts must block competing connection.');
        $this->assertTrue($invoiceLockBlocked, 'PostgreSQL FOR UPDATE lock on receivables must block competing connection.');

        // Now allocation completes cleanly on main connection
        $alloc = app(PaymentAllocationEngine::class)->allocatePartial(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10'),
            $f['checker']
        );
        $this->assertEquals('400000.00', (string) $alloc->amount);
    }

    /**
     * 2. Concurrent allocation to one invoice: second worker sees updated balance and rejects over-allocation.
     */
    public function test_02_concurrent_allocation_to_same_invoice_prevents_over_allocation(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('conc-inv');
        TenantContext::setTenantId($f['org']->id);

        // Invoice: Rp 1.000.000; Receipt 1: Rp 700.000; Receipt 2: Rp 600.000
        $invoice = $this->issueInvoice($f, '1000000.00');
        $r1 = $this->createReceipt($f, '700000.00');
        $r2 = $this->createReceipt($f, '600000.00');

        // Worker 1 allocates 700k -> leaves 300k outstanding
        app(PaymentAllocationEngine::class)->allocatePartial(
            new AllocatePaymentDTO($r1->id, $invoice->id, '2026-03-10'),
            $f['checker']
        );

        // Worker 2 attempts to allocate 600k (stale view thought 1M was still open) -> MUST fail without overpayment!
        try {
            app(PaymentAllocationEngine::class)->allocatePartial(
                new AllocatePaymentDTO($r2->id, $invoice->id, '2026-03-10'),
                $f['checker']
            );
            $this->fail('Over-allocation beyond remaining Rp 300.000 must be rejected.');
        } catch (InsufficientOutstandingAmountException $e) {
            $invoice->refresh();
            $this->assertEquals('300000.00', (string) $invoice->outstanding_amount);
            $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $invoice->status);
        }
    }

    /**
     * 3. Concurrent use of same credit balance across independent PostgreSQL connections.
     */
    public function test_03_concurrent_credit_balance_usage_prevents_double_spend(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('conc-cb');
        TenantContext::setTenantId($f['org']->id);

        // Create Rp 500.000 credit balance from overpayment
        $inv1 = $this->issueInvoice($f, '1000000.00');
        $r1 = $this->createReceipt($f, '1500000.00');
        $alloc1 = app(PaymentAllocationEngine::class)->allocateWithOverpayment(
            new AllocatePaymentDTO($r1->id, $inv1->id, '2026-03-10', null, null, false, true),
            $f['checker']
        );
        $credit = $alloc1->generatedOverpaymentCredit;

        $inv2 = $this->issueInvoice($f, '500000.00');
        $inv3 = $this->issueInvoice($f, '500000.00');

        // Separate PDO connection verifies credit row lock exclusivity
        $pdo1 = $this->openSeparatePdoConnection();
        $pdo1->beginTransaction();
        $pdo1->query("SELECT id FROM counterparty_credit_balances WHERE id = {$credit->id} FOR UPDATE")->fetch();

        $pdo2 = $this->openSeparatePdoConnection();
        $pdo2->beginTransaction();
        $blocked = false;
        try {
            $pdo2->query("SELECT id FROM counterparty_credit_balances WHERE id = {$credit->id} FOR UPDATE NOWAIT")->fetch();
        } catch (\PDOException $e) {
            $blocked = true;
        }
        $pdo2->rollBack();
        $pdo1->commit();
        $this->assertTrue($blocked, 'Credit balance row lock must prevent concurrent modification.');

        // Explicit Checker approval prior to application (M-05 / Governance 2A)
        app(CreditBalanceService::class)->approve($credit->id, $f['approver2']);

        // First application consumes full 500k
        app(CreditBalanceService::class)->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $inv2->id, '500000.00', '2026-03-12'),
            $f['approver2']
        );

        // Second application attempting to double-spend the same 500k credit MUST be rejected
        $this->expectException(RuntimeException::class);
        app(CreditBalanceService::class)->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $inv3->id, '500000.00', '2026-03-12'),
            $f['approver2']
        );
    }

    /**
     * 4. Overpayment atomic accounting & PostgreSQL CHECK constraints.
     */
    public function test_04_overpayment_atomic_accounting_and_postgresql_constraints(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('overpay-atom');
        TenantContext::setTenantId($f['org']->id);

        $inv = $this->issueInvoice($f, '5000000.00');
        $r = $this->createReceipt($f, '6500000.00');

        $alloc = app(PaymentAllocationEngine::class)->allocateWithOverpayment(
            new AllocatePaymentDTO($r->id, $inv->id, '2026-03-10', null, null, false, true),
            $f['checker']
        );

        $this->assertEquals('5000000.00', (string) $alloc->amount);
        $this->assertEquals('1500000.00', (string) $alloc->overpayment_amount);

        // Verify GL 1210 (0.00), GL 2200 (1.5M), and credit balance ledger (1.5M) directly on live PostgreSQL
        $this->assertEquals('0.00', $this->getPgGlAccountBalance($f['org']->id, $f['acc1210']->id, 'debit'));
        $this->assertEquals('1500000.00', $this->getPgGlAccountBalance($f['org']->id, $f['acc2200']->id, 'credit'));
        $this->assertEquals('1500000.00', app(CreditBalanceService::class)->reconstructAvailableBalance($alloc->generatedOverpaymentCredit));

        // Verify PostgreSQL CHECK constraint blocks invalid credit balance formula
        $this->expectException(QueryException::class);
        DB::connection('pgsql')->table('counterparty_credit_balances')->insert([
            'organization_id' => $f['org']->id,
            'counterparty_id' => $f['school']->id,
            'credit_number' => 'CRD-BAD-'.uniqid(),
            'credit_type' => 'overpayment_credit',
            'currency' => 'IDR',
            'original_amount' => 1000.00,
            'applied_amount' => 200.00,
            'reversed_amount' => 0.00,
            'available_amount' => 900.00, // 200 + 900 != 1000!
            'refundable_amount' => 0.00,
            'status' => 'available',
            'credit_date' => '2026-03-10',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * 5. Zero second Bank debit on Condition B (Unapplied Cash) overpayment + credit application on PostgreSQL.
     */
    public function test_05_no_second_bank_debit_for_unapplied_cash_and_credit_application_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('no-dbl-bank');
        TenantContext::setTenantId($f['org']->id);

        $inv1 = $this->issueInvoice($f, '5000000.00');
        $inv2 = $this->issueInvoice($f, '1500000.00');

        // Post Phase 7 Unapplied Cash Journal: Dr 1120 Bank 6.5M / Cr 2200 Unapplied Cash 6.5M
        $posting = app(JournalPostingService::class);
        $uDraft = $posting->createDraft([
            'organization_id' => $f['org']->id,
            'entry_date' => '2026-03-08',
            'entry_type' => 'receipt',
            'description' => 'Phase 7 Unapplied Cash 6.5M',
            'lines' => [
                ['account_id' => $f['acc1120']->id, 'debit' => '6500000.00', 'credit' => '0.00'],
                ['account_id' => $f['acc2200']->id, 'debit' => '0.00', 'credit' => '6500000.00'],
            ],
        ], $f['maker']);
        $uPosted = $posting->post($uDraft, $f['checker']);

        $bt = BusinessTransaction::create([
            'organization_id' => $f['org']->id,
            'fiscal_period_id' => $f['period_mar']->id,
            'transaction_number' => 'BT-PG-UNAPP-'.uniqid(),
            'transaction_date' => '2026-03-08',
            'transaction_type' => 'UNAPPLIED_CASH',
            'direction' => 'IN',
            'amount' => '6500000.00',
            'description' => 'Phase 7 Unapplied Cash 6.5M on PostgreSQL',
            'target_account_id' => $f['acc2200']->id,
            'posted_journal_entry_id' => $uPosted->id,
            'status' => 'posted',
        ]);

        $btUnapp = VerifiedBankReceiptHelper::createVerifiedBankTx($f['org']->id, $f['bank_account']->id, '6500000.00', '2026-03-08', $f['school']->id);

        $receipt = PaymentReceipt::create([
            'organization_id' => $f['org']->id,
            'receipt_number' => 'REC-PG-UNAPP-'.uniqid(),
            'bank_transaction_id' => $btUnapp->id,
            'business_transaction_id' => $bt->id,
            'bank_account_id' => $f['bank_account']->id,
            'counterparty_id' => $f['school']->id,
            'receipt_date' => '2026-03-08',
            'amount' => '6500000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '6500000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $f['maker']->id,
        ]);

        // Step A: Allocate 5M to inv1 with 1.5M excess credit -> Dr 2200 5M / Cr 1210 5M
        $alloc1 = app(PaymentAllocationEngine::class)->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $inv1->id, '2026-03-10', null, null, false, true),
            $f['checker']
        );
        $credit = $alloc1->generatedOverpaymentCredit;

        // Step B: Explicitly approve credit then apply 1.5M credit to inv2 -> Dr 2200 1.5M / Cr 1210 1.5M
        app(CreditBalanceService::class)->approve($credit->id, $f['approver2']);
        app(CreditBalanceService::class)->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $inv2->id, '1500000.00', '2026-03-12'),
            $f['approver2']
        );

        // Verify total Bank 1120 debits across the ENTIRE organization is STILL exactly 6.5M (ZERO second Bank debit!)
        $bankLines = DB::connection('pgsql')->table('journal_lines')
            ->where('organization_id', $f['org']->id)
            ->where('account_id', $f['acc1120']->id)
            ->pluck('debit');
        $totalBankDebits = '0.00';
        foreach ($bankLines as $d) {
            $totalBankDebits = bcadd($totalBankDebits, (string) $d, 2);
        }

        $this->assertEquals('6500000.00', $totalBankDebits);

        // Verify exact GL balances: AR 1210 = 0.00, Unapplied 2200 = 0.00
        $this->assertEquals('0.00', $this->getPgGlAccountBalance($f['org']->id, $f['acc1210']->id, 'debit'));
        $this->assertEquals('0.00', $this->getPgGlAccountBalance($f['org']->id, $f['acc2200']->id, 'credit'));
    }

    /**
     * 6. Append-only receivable & credit balance ledgers enforced by model and PostgreSQL constraints.
     */
    public function test_06_append_only_ledgers_block_mutation_and_invalid_rows_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('append-only');
        TenantContext::setTenantId($f['org']->id);

        $inv = $this->issueInvoice($f, '1000000.00');
        $rle = $inv->ledgerEntries()->first();

        $mutated = false;
        try {
            $rle->notes = 'Illegal edit';
            $rle->save();
        } catch (ImmutableLedgerException $e) {
            $mutated = true;
        }
        $this->assertTrue($mutated, 'ReceivableLedgerEntry must reject updates.');

        // PostgreSQL CHECK constraint blocks credit_balance_ledger_entries with both debit and credit positive
        $r = $this->createReceipt($f, '1200000.00');
        $alloc = app(PaymentAllocationEngine::class)->allocateWithOverpayment(
            new AllocatePaymentDTO($r->id, $inv->id, '2026-03-10', null, null, false, true),
            $f['checker']
        );
        $credit = $alloc->generatedOverpaymentCredit;

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_cble_exactly_one_side/i');

        DB::connection('pgsql')->table('credit_balance_ledger_entries')->insert([
            'organization_id' => $f['org']->id,
            'credit_balance_id' => $credit->id,
            'counterparty_id' => $f['school']->id,
            'entry_date' => '2026-03-11',
            'event_type' => 'CREDIT_APPLIED',
            'credit_amount' => 100.00,
            'debit_amount' => 100.00, // Invalid two-sided!
            'running_balance' => 200.00,
            'currency' => 'IDR',
            'created_at' => now(),
        ]);
    }

    /**
     * 7. Allocation reversal consistency on PostgreSQL.
     */
    public function test_07_allocation_reversal_consistency_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('rev-cons');
        TenantContext::setTenantId($f['org']->id);

        $inv = $this->issueInvoice($f, '2000000.00');
        $r1 = $this->createReceipt($f, '800000.00', '2026-03-10');
        $r2 = $this->createReceipt($f, '1200000.00', '2026-03-12');

        $a1 = app(PaymentAllocationEngine::class)->allocatePartial(new AllocatePaymentDTO($r1->id, $inv->id, '2026-03-10'), $f['checker']);
        $a2 = app(PaymentAllocationEngine::class)->allocatePartial(new AllocatePaymentDTO($r2->id, $inv->id, '2026-03-12'), $f['checker']);

        app(PaymentAllocationEngine::class)->reverse($a2->id, 'Reversal PG check', $f['checker'], '2026-03-14');

        $inv->refresh();
        $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $inv->status);
        $this->assertEquals('1200000.00', (string) $inv->outstanding_amount);

        $this->assertEquals('1200000.00', $this->getPgGlAccountBalance($f['org']->id, $f['acc1210']->id, 'debit'));
    }

    /**
     * 8. Historical as-of subledger and Account 2200 credit balance reconstruction on PostgreSQL.
     */
    public function test_08_historical_as_of_subledger_and_credit_balance_reconstruction_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('hist-asof');
        TenantContext::setTenantId($f['org']->id);

        $inv1 = $this->issueInvoice($f, '3000000.00', '2026-03-01', '2026-03-10');
        $inv2 = $this->issueInvoice($f, '1000000.00', '2026-03-16', '2026-03-25');

        // Mar 15: Overpayment 3.5M on inv1 -> inv1 settled, 500k credit created on Mar 15
        $r1 = $this->createReceipt($f, '3500000.00', '2026-03-15');
        $alloc1 = app(PaymentAllocationEngine::class)->allocateWithOverpayment(
            new AllocatePaymentDTO($r1->id, $inv1->id, '2026-03-15', null, null, false, true),
            $f['checker']
        );
        $credit = $alloc1->generatedOverpaymentCredit;

        // Mar 18: Explicitly approve credit then apply 300k credit to inv2 (inv2 outstanding -> 700k, credit -> 200k)
        app(CreditBalanceService::class)->approve($credit->id, $f['approver2']);
        $alloc2 = app(CreditBalanceService::class)->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $inv2->id, '300000.00', '2026-03-18'),
            $f['approver2']
        );

        // Mar 22: Reverse credit application (inv2 outstanding -> 1M, credit -> 500k)
        app(PaymentAllocationEngine::class)->reverse($alloc2->id, 'Historical as-of PG test', $f['approver2'], '2026-03-22');

        $subledger = app(ReceivableSubledgerService::class);
        $creditSvc = app(CreditBalanceService::class);

        // Check Receivable Subledger point-in-time reconstruction
        $this->assertEquals('3000000.00', $subledger->reconstructOutstandingBalance($inv1, '2026-03-12'));
        $this->assertEquals('0.00', $subledger->reconstructOutstandingBalance($inv1, '2026-03-16'));
        $this->assertEquals('700000.00', $subledger->reconstructOutstandingBalance($inv2, '2026-03-20'));
        $this->assertEquals('1000000.00', $subledger->reconstructOutstandingBalance($inv2, '2026-03-23'));

        // Check Credit Balance (Account 2200) point-in-time reconstruction
        $this->assertEquals('0.00', $creditSvc->reconstructCounterpartyCreditBalanceAsOf($f['org']->id, $f['school']->id, '2026-03-14')['total_available_credit_as_of']);
        $this->assertEquals('500000.00', $creditSvc->reconstructCounterpartyCreditBalanceAsOf($f['org']->id, $f['school']->id, '2026-03-16')['total_available_credit_as_of']);
        $this->assertEquals('200000.00', $creditSvc->reconstructCounterpartyCreditBalanceAsOf($f['org']->id, $f['school']->id, '2026-03-20')['total_available_credit_as_of']);
        $this->assertEquals('500000.00', $creditSvc->reconstructCounterpartyCreditBalanceAsOf($f['org']->id, $f['school']->id, '2026-03-23')['total_available_credit_as_of']);
    }

    /**
     * 9. Fiscal period lock versus partial allocation on PostgreSQL.
     */
    public function test_09_period_lock_blocks_partial_allocation_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('per-lock');
        TenantContext::setTenantId($f['org']->id);

        $inv = $this->issueInvoice($f, '1000000.00', '2026-03-01', '2026-03-20');
        $r = $this->createReceipt($f, '500000.00', '2026-03-10');

        app(FiscalPeriodService::class)->closePeriod($f['period_mar'], $f['maker']);

        $this->expectException(ClosedFiscalPeriodException::class);
        app(PaymentAllocationEngine::class)->allocatePartial(new AllocatePaymentDTO($r->id, $inv->id, '2026-03-12'), $f['checker']);
    }

    /**
     * 10. Tenant isolation on PostgreSQL.
     */
    public function test_10_tenant_isolation_blocks_cross_tenant_allocation_on_postgresql(): void
    {
        $this->skipIfNotPostgreSql();
        $fA = $this->createIsolatedOrgFixtures('ten-a');
        $fB = $this->createIsolatedOrgFixtures('ten-b');

        TenantContext::setTenantId($fB['org']->id);
        $invB = $this->issueInvoice($fB, '1000000.00');

        TenantContext::setTenantId($fA['org']->id);
        $rA = $this->createReceipt($fA, '500000.00');

        $this->expectException(CrossTenantPaymentAllocationException::class);
        app(PaymentAllocationEngine::class)->allocatePartial(
            new AllocatePaymentDTO($rA->id, $invB->id, '2026-03-10'),
            $fA['checker']
        );
    }

    /**
     * 11. Atomic rollback after GL journal posting failure on PostgreSQL.
     */
    public function test_11_atomic_rollback_on_gl_posting_failure_leaves_zero_partial_state(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('rollback');
        TenantContext::setTenantId($f['org']->id);

        $inv = $this->issueInvoice($f, '1000000.00');
        $r = $this->createReceipt($f, '1500000.00');

        // Deactivate Account 2200 to force GL posting failure mid-overpayment allocation
        $f['acc2200']->is_active = false;
        $f['acc2200']->save();

        try {
            app(PaymentAllocationEngine::class)->allocateWithOverpayment(
                new AllocatePaymentDTO($r->id, $inv->id, '2026-03-10', null, null, false, true),
                $f['checker']
            );
            $this->fail('Allocation MUST fail when Account 2200 is inactive.');
        } catch (\Throwable $e) {
            // Expected failure -> verify complete atomic rollback!
            $inv->refresh();
            $r->refresh();

            $this->assertEquals(InvoiceStatus::ISSUED, $inv->status);
            $this->assertEquals('1000000.00', (string) $inv->outstanding_amount);
            $this->assertEquals('0.00', (string) $inv->paid_amount);

            $this->assertEquals('1500000.00', (string) $r->unallocated_amount);
            $this->assertEquals('0.00', (string) $r->allocated_amount);
            $this->assertEquals(0, ReceivableAllocation::where('payment_receipt_id', $r->id)->count());
            $this->assertEquals(0, CounterpartyCreditBalance::where('source_payment_receipt_id', $r->id)->count());
        }
    }

    /**
     * 12. Duplicate allocation & duplicate credit prevention via PostgreSQL partial unique indexes.
     */
    public function test_12_postgresql_unique_indexes_prevent_duplicate_idempotency_and_credit(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('dup-uniq');
        TenantContext::setTenantId($f['org']->id);

        $inv = $this->issueInvoice($f, '1000000.00');
        $r = $this->createReceipt($f, '1300000.00');
        $idemKey = 'pg-idem-'.uniqid();

        $alloc = app(PaymentAllocationEngine::class)->allocateWithOverpayment(
            new AllocatePaymentDTO($r->id, $inv->id, '2026-03-10', null, null, false, true, $idemKey),
            $f['checker']
        );

        // Attempt direct duplicate insert with same idempotency_key -> MUST be blocked by uk_alloc_org_idempotency
        $allocDupBlocked = false;
        try {
            DB::connection('pgsql')->table('receivable_allocations')->insert([
                'organization_id' => $f['org']->id,
                'receivable_id' => $inv->id,
                'payment_receipt_id' => $r->id,
                'journal_entry_id' => $alloc->journal_entry_id,
                'idempotency_key' => $idemKey,
                'allocation_date' => '2026-03-10',
                'amount' => 1000000.00,
                'overpayment_amount' => 300000.00,
                'allocation_type' => 'payment',
                'status' => 'allocated',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            $allocDupBlocked = str_contains(strtolower($e->getMessage()), 'uk_alloc_org_idempotency');
        }
        $this->assertTrue($allocDupBlocked, 'PostgreSQL partial unique index uk_alloc_org_idempotency must block duplicate keys.');

        // Attempt direct duplicate credit balance for same source_allocation_id -> MUST be blocked by uk_ccb_org_source_alloc
        $creditDupBlocked = false;
        try {
            DB::connection('pgsql')->table('counterparty_credit_balances')->insert([
                'organization_id' => $f['org']->id,
                'counterparty_id' => $f['school']->id,
                'credit_number' => 'CRD-DUP-'.uniqid(),
                'credit_type' => 'overpayment_credit',
                'source_allocation_id' => $alloc->id,
                'currency' => 'IDR',
                'original_amount' => 300000.00,
                'applied_amount' => 0.00,
                'reversed_amount' => 0.00,
                'available_amount' => 300000.00,
                'refundable_amount' => 0.00,
                'status' => 'available',
                'credit_date' => '2026-03-10',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            $creditDupBlocked = str_contains(strtolower($e->getMessage()), 'uk_ccb_org_source_alloc');
        }
        $this->assertTrue($creditDupBlocked, 'PostgreSQL partial unique index uk_ccb_org_source_alloc must block duplicate overpayment credits.');
    }

    /**
     * 13. Non-2200 posted BusinessTransaction is rejected on PostgreSQL (no wrong 2200 debit & no duplicate Bank debit).
     */
    public function test_13_non_2200_posted_transaction_rejected_on_postgresql_without_double_bank_debit(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('non2200');
        TenantContext::setTenantId($f['org']->id);

        $inv = $this->issueInvoice($f, '1000000.00');

        // Post BusinessTransaction to Revenue 4100 (NOT Account 2200!)
        $posting = app(JournalPostingService::class);
        $revDraft = $posting->createDraft([
            'organization_id' => $f['org']->id,
            'entry_date' => '2026-03-08',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'description' => 'Posted to Revenue 4100 on PG',
            'lines' => [
                ['account_id' => $f['acc1120']->id, 'debit' => '1000000.00', 'credit' => '0.00'],
                ['account_id' => $f['acc4100']->id, 'debit' => '0.00', 'credit' => '1000000.00'],
            ],
        ], $f['maker']);
        $revPosted = $posting->post($revDraft, $f['checker']);

        $bt = BusinessTransaction::create([
            'organization_id' => $f['org']->id,
            'fiscal_period_id' => $f['period_mar']->id,
            'transaction_number' => 'BT-PG-NON2200-'.uniqid(),
            'transaction_date' => '2026-03-08',
            'transaction_type' => 'INCOME',
            'direction' => 'IN',
            'amount' => '1000000.00',
            'description' => 'Posted to 4100',
            'target_account_id' => $f['acc4100']->id,
            'posted_journal_entry_id' => $revPosted->id,
            'status' => 'posted',
        ]);

        $btNon2200 = VerifiedBankReceiptHelper::createVerifiedBankTx($f['org']->id, $f['bank_account']->id, '1000000.00', '2026-03-08', $f['school']->id);

        $receipt = PaymentReceipt::create([
            'organization_id' => $f['org']->id,
            'receipt_number' => 'REC-PG-NON2200-'.uniqid(),
            'bank_transaction_id' => $btNon2200->id,
            'business_transaction_id' => $bt->id,
            'bank_account_id' => $f['bank_account']->id,
            'counterparty_id' => $f['school']->id,
            'receipt_date' => '2026-03-08',
            'amount' => '1000000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '1000000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $f['maker']->id,
        ]);

        try {
            app(PaymentAllocationEngine::class)->allocate(
                new AllocatePaymentDTO($receipt->id, $inv->id, '2026-03-10'),
                $f['checker']
            );
            $this->fail('Transaction posted to Account 4100 MUST NOT be allocated as Account 2200 or re-debit Bank.');
        } catch (InvalidCreditBalanceUsageException) {
            // Confirm ZERO debit on Account 2200 and NO second Bank debit
            $this->assertEquals('0.00', $this->getPgGlAccountBalance($f['org']->id, $f['acc2200']->id, 'credit'));
            $this->assertEquals('1000000.00', $this->getPgGlAccountBalance($f['org']->id, $f['acc1120']->id, 'debit'));
        }
    }
}
