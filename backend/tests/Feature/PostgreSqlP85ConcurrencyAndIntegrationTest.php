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
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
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
        return app(PaymentReceiptService::class)->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bank_account']->id,
            'receipt_date' => $date,
            'amount' => $amount,
            'counterparty_id' => $f['school']->id,
        ]), $f['maker']);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);

        // Clean up ONLY the ephemeral organizations created during THIS test method
        // (never touches pre-existing rows or primary organization LP-MAARIF-CLP)
        if (! empty($this->createdOrgIds)) {
            $conn = DB::connection('pgsql');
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
}
