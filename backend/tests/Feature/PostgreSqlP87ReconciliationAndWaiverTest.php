<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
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
use App\Domain\Receivable\Exceptions\SubledgerGlDiscrepancyException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\ReceivableAgingService;
use App\Domain\Receivable\Services\ReceivableWaiverService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Integration & Constraint Verification Suite for P8.7:
 * - PostgreSQL CHECK constraints on receivable_waivers & receivables.waived_amount
 * - High-precision DECIMAL(18,2) BCMath GL reconciliation beyond IEEE 754 float64 precision
 * - End-to-end Invoice -> Partial Payment -> Waiver -> GL Reconciliation -> Period Close Gate
 */
class PostgreSqlP87ReconciliationAndWaiverTest extends TestCase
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
            'name' => "Org P87 {$suffix}",
            'code' => "P87-{$suffix}",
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
            'account_number' => '8700'.random_int(100000, 999999),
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
            'code' => 'IURAN_PG87',
            'name' => 'Iuran Rutin PG87',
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
            items: [new InvoiceItemDTO($f['bt']->id, null, 'Iuran PG87', 1, $amount)],
            bankAccountId: $f['bankAccount']->id
        ), $f['maker']);

        $submitted = $svc->submitForApproval($draft, $f['maker']);
        $approved = $svc->approve($submitted, $f['checker']);

        return $svc->issue($approved, $f['checker']);
    }

    public function test_postgresql_check_constraints_enforce_waiver_integrity_and_balance_formula(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('chk');
        TenantContext::setTenantId($f['org']->id);

        $invoice = $this->issueInvoice($f, '1000000.00');

        // 1. chk_rw_amount_positive rejects waiver_amount <= 0
        try {
            DB::connection('pgsql')->table('receivable_waivers')->insert([
                'organization_id' => $f['org']->id,
                'receivable_id' => $invoice->id,
                'waiver_number' => 'WVR-ZERO-'.uniqid(),
                'waiver_date' => '2026-03-10',
                'waiver_amount' => '0.00',
                'waiver_reason' => 'Zero test',
                'legal_basis_document' => 'SK-0',
                'status' => 'pending',
                'proposed_by' => $f['maker']->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('PostgreSQL chk_rw_amount_positive MUST reject 0.00 waiver.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_rw_amount_positive', $e->getMessage());
        }

        // 2. chk_rw_maker_checker rejects proposed_by == approved_by directly at DB level
        try {
            DB::connection('pgsql')->table('receivable_waivers')->insert([
                'organization_id' => $f['org']->id,
                'receivable_id' => $invoice->id,
                'waiver_number' => 'WVR-SELF-'.uniqid(),
                'waiver_date' => '2026-03-10',
                'waiver_amount' => '100000.00',
                'waiver_reason' => 'Self approval bypass test',
                'legal_basis_document' => 'SK-SELF',
                'status' => 'approved',
                'proposed_by' => $f['maker']->id,
                'approved_by' => $f['maker']->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('PostgreSQL chk_rw_maker_checker MUST reject proposed_by == approved_by.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_rw_maker_checker', $e->getMessage());
        }

        // 3. chk_receivables_balance_formula rejects inconsistent waived_amount without reducing outstanding
        try {
            DB::connection('pgsql')->table('receivables')
                ->where('id', $invoice->id)
                ->update(['waived_amount' => '200000.00']);
            $this->fail('PostgreSQL chk_receivables_balance_formula MUST reject original != outstanding + paid + waived.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('chk_receivables_balance_formula', $e->getMessage());
        }
    }

    public function test_postgresql_bcmath_reconciliation_preserves_exact_numeric_beyond_float64_precision(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('prec');
        TenantContext::setTenantId($f['org']->id);

        $posting = app(JournalPostingService::class);
        $d1 = $posting->createDraft([
            'organization_id' => $f['org']->id,
            'entry_date' => '2026-03-05',
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'PG Numeric precision line 1 (> 2^53/100)',
            'lines' => [
                ['account_id' => $f['acc1210']->id, 'debit' => '90071992547409.91', 'credit' => '0.00'],
                ['account_id' => $f['acc4100']->id, 'debit' => '0.00', 'credit' => '90071992547409.91'],
            ],
        ], $f['maker']);
        $posting->post($d1, $f['checker']);

        $d2 = $posting->createDraft([
            'organization_id' => $f['org']->id,
            'entry_date' => '2026-03-06',
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => 'PG Numeric precision line 2',
            'lines' => [
                ['account_id' => $f['acc1210']->id, 'debit' => '10000000000000.03', 'credit' => '0.00'],
                ['account_id' => $f['acc4100']->id, 'debit' => '0.00', 'credit' => '10000000000000.03'],
            ],
        ], $f['maker']);
        $posting->post($d2, $f['checker']);

        $recon = app(SubledgerGlReconciliationService::class)->reconcile($f['org']->id);
        $this->assertEquals('100071992547409.94', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
    }

    public function test_postgresql_end_to_end_payment_waiver_reconciliation_and_period_close_gate(): void
    {
        $this->skipIfNotPostgreSql();
        $f = $this->createIsolatedOrgFixtures('e2e');
        TenantContext::setTenantId($f['org']->id);

        $invoice = $this->issueInvoice($f, '3000000.00');

        // Partial payment Rp 1.000.000
        $receipt = app(PaymentReceiptService::class)->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bankAccount']->id,
            'receipt_date' => '2026-03-10',
            'amount' => '1000000.00',
            'counterparty_id' => $f['school']->id,
        ]), $f['maker']);
        app(PaymentAllocationEngine::class)->allocatePartial(
            new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-10'),
            $f['checker']
        );

        // Authorized waiver Rp 500.000 -> paid=1M, waived=500k, outstanding=1.5M
        $waiverService = app(ReceivableWaiverService::class);
        $waiver = $waiverService->propose(
            receivableId: $invoice->id,
            waiverAmount: '500000.00',
            waiverReason: 'Bantuan sosial bencana alam',
            legalBasisDocument: 'SK-PG87-001',
            proposer: $f['maker'],
            waiverDate: '2026-03-15'
        );
        $waiverService->approve($waiver->id, $f['checker']);

        $invoice->refresh();
        $this->assertEquals('1000000.00', (string) $invoice->paid_amount);
        $this->assertEquals('500000.00', (string) $invoice->waived_amount);
        $this->assertEquals('1500000.00', (string) $invoice->outstanding_amount);
        $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $invoice->status);

        // GL 1210 == Subledger == Aging == 1.5M on live PostgreSQL
        $recon = app(SubledgerGlReconciliationService::class)->reconcile($f['org']->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('1500000.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertEquals('1500000.00', $recon['receivable_reconciliation']['subledger_outstanding_total']);

        $aging = app(ReceivableAgingService::class)->getAgingSummary($f['org']->id, '2026-03-31');
        $this->assertEquals('1500000.00', $aging['summary']['total_outstanding']);

        // Inject rogue unlinked 1210 entry -> FiscalPeriod close MUST be blocked
        $posting = app(JournalPostingService::class);
        $rogue = $posting->post(
            $posting->createDraft([
                'organization_id' => $f['org']->id,
                'entry_date' => '2026-03-22',
                'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
                'description' => 'PG rogue 1210 entry',
                'lines' => [
                    ['account_id' => $f['acc1210']->id, 'debit' => '10000.00', 'credit' => '0.00'],
                    ['account_id' => $f['acc4100']->id, 'debit' => '0.00', 'credit' => '10000.00'],
                ],
            ], $f['maker']),
            $f['checker']
        );

        $periodService = app(FiscalPeriodService::class);
        try {
            $periodService->closePeriod($f['periodMar'], $f['checker']);
            $this->fail('Period close MUST be blocked on PostgreSQL when 1210 discrepancy exists.');
        } catch (SubledgerGlDiscrepancyException $e) {
            $this->assertEquals('10000.00', $e->reconciliationReport['receivable_reconciliation']['discrepancy']);
        }

        $f['periodMar']->refresh();
        $this->assertEquals(FiscalPeriod::STATUS_OPEN, $f['periodMar']->status);
        $this->assertTrue(
            AuditLog::where('organization_id', $f['org']->id)
                ->where('action', 'PERIOD_CLOSE_BLOCKED_SUBLEDGER_DISCREPANCY')
                ->exists()
        );

        // Reverse rogue entry -> Period close succeeds on live PostgreSQL
        $posting->reverse($rogue, $f['checker'], '2026-03-23', 'Koreksi PG rogue 1210');
        $closed = $periodService->closePeriod($f['periodMar'], $f['checker']);
        $this->assertEquals(FiscalPeriod::STATUS_CLOSED, $closed->status);
    }
}
