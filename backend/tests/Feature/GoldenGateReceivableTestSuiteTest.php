<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\AutoPostDecisionOutcome;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankImportStatus;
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
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\DTOs\ResolveUnappliedPaymentDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableLedgerEntryType;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Enums\WaiverStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use App\Domain\Receivable\Services\CreditBalanceService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\ReceivableAgingService;
use App\Domain\Receivable\Services\ReceivableBankMatchingService;
use App\Domain\Receivable\Services\ReceivableWaiverService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Domain\Receivable\Services\UnappliedPaymentResolutionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 8 Golden Gate End-to-End Test Suite (Subphase P8.8).
 *
 * Verifies 1:1 traceability against ALL 10 Official Accounting Scenarios in
 * docs/phase_8/PHASE_8_ACCOUNTING_DESIGN.md, plus P8.6 Auto-Post and P8.7
 * AR Aging & Subledger-to-GL Exact 0.00 Reconciliation.
 */
class GoldenGateReceivableTestSuiteTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $maker;

    private User $checker;

    private User $approver2;

    private Account $accBank1120;

    private Account $accAr1210;

    private Account $accUnapplied2200;

    private Account $accRev4100;

    private Account $accExp5100;

    private BankAccount $bankBri308;

    private Counterparty $schoolDarwata;

    private Counterparty $schoolMts;

    private Counterparty $schoolSmk;

    private Counterparty $schoolKesugihan;

    private Counterparty $schoolPrasejahtera;

    private BillingType $btIuran;

    private FiscalPeriod $periodMar;

    private FiscalPeriod $periodApr;

    private InvoiceService $invoiceService;

    private PaymentReceiptService $receiptService;

    private PaymentAllocationEngine $allocationEngine;

    private CreditBalanceService $creditService;

    private ReceivableBankMatchingService $bankMatchingService;

    private ReceivableWaiverService $waiverService;

    private ReceivableAgingService $agingService;

    private SubledgerGlReconciliationService $reconciliationService;

    private JournalPostingService $postingService;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::setTenantId(null);

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->org = Organization::firstOrFail();
        $this->seed(CoaSeeder::class);

        $this->maker = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
        $this->maker->assignRole(Role::ACCOUNTING_OPERATOR);
        $this->checker = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
        $this->checker->assignRole(Role::ACCOUNTING_ADMIN);
        $this->approver2 = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
        $this->approver2->assignRole(Role::APPROVER);

        $this->accBank1120 = Account::where('organization_id', $this->org->id)->where('code', '1120')->firstOrFail();
        $this->accAr1210 = Account::where('organization_id', $this->org->id)->where('code', '1210')->firstOrFail();
        $this->accUnapplied2200 = Account::where('organization_id', $this->org->id)->where('code', '2200')->firstOrFail();
        $this->accRev4100 = Account::where('organization_id', $this->org->id)->where('code', '4100')->firstOrFail();
        $this->accExp5100 = Account::where('organization_id', $this->org->id)->where('code', '5100')->firstOrFail();

        $this->bankBri308 = BankAccount::create([
            'organization_id' => $this->org->id,
            'account_number' => '3080001234',
            'bank_name' => 'Bank BRI',
            'account_name' => 'Bank BRI Giro 308 LP Ma\'arif',
            'account_id' => $this->accBank1120->id,
            'is_active' => true,
        ]);

        $this->schoolDarwata = $this->createSchool('MI-DARWATA-01', 'MI Darwata Sindangbarang');
        $this->schoolMts = $this->createSchool('MTS-CLP-01', 'MTs Ma\'arif 01 Cilacap');
        $this->schoolSmk = $this->createSchool('SMK-KRY-01', 'SMK Ma\'arif 1 Kroya');
        $this->schoolKesugihan = $this->createSchool('MI-KSG-01', 'MI Ma\'arif 01 Kesugihan');
        $this->schoolPrasejahtera = $this->createSchool('MI-PRA-01', 'MI Prasejahtera');

        $this->periodMar = FiscalPeriod::firstOrCreate(
            ['organization_id' => $this->org->id, 'code' => '2026-03'],
            ['name' => 'Maret 2026', 'period_type' => 'monthly', 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'status' => 'open']
        );
        $this->periodApr = FiscalPeriod::firstOrCreate(
            ['organization_id' => $this->org->id, 'code' => '2026-04'],
            ['name' => 'April 2026', 'period_type' => 'monthly', 'start_date' => '2026-04-01', 'end_date' => '2026-04-30', 'status' => 'open']
        );

        $this->btIuran = BillingType::create([
            'organization_id' => $this->org->id,
            'code' => 'IURAN_GG8',
            'name' => 'Iuran Rutin Madrasah',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $this->accRev4100->id,
            'receivable_account_id' => $this->accAr1210->id,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);

        $this->invoiceService = app(InvoiceService::class);
        $this->receiptService = app(PaymentReceiptService::class);
        $this->allocationEngine = app(PaymentAllocationEngine::class);
        $this->creditService = app(CreditBalanceService::class);
        $this->bankMatchingService = app(ReceivableBankMatchingService::class);
        $this->waiverService = app(ReceivableWaiverService::class);
        $this->agingService = app(ReceivableAgingService::class);
        $this->reconciliationService = app(SubledgerGlReconciliationService::class);
        $this->postingService = app(JournalPostingService::class);

        TenantContext::setTenantId($this->org->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function createSchool(string $code, string $name): Counterparty
    {
        return Counterparty::create([
            'organization_id' => $this->org->id,
            'code' => $code,
            'name' => $name,
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);
    }

    private function issueInvoice(Counterparty $school, string $amount, string $issueDate = '2026-03-01', string $dueDate = '2026-03-20'): Receivable
    {
        $draft = $this->invoiceService->createDraft(new CreateInvoiceDTO(
            organizationId: $this->org->id,
            counterpartyId: $school->id,
            receivableType: 'school_fee',
            issueDate: $issueDate,
            dueDate: $dueDate,
            billingPeriod: substr($issueDate, 0, 7),
            items: [new InvoiceItemDTO($this->btIuran->id, null, 'Iuran Rutin', 1, $amount)],
            bankAccountId: $this->bankBri308->id
        ), $this->maker);

        $submitted = $this->invoiceService->submitForApproval($draft, $this->maker);
        $approved = $this->invoiceService->approve($submitted, $this->checker);

        return $this->invoiceService->issue($approved, $this->checker);
    }

    private function getAccountBalance(int $accountId, string $normalBalance): string
    {
        $lines = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.organization_id', $this->org->id)
            ->where('journal_lines.account_id', $accountId)
            ->whereIn('journal_entries.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->select(['journal_lines.debit', 'journal_lines.credit'])
            ->get();

        $dr = '0.00';
        $cr = '0.00';
        foreach ($lines as $l) {
            $dr = bcadd($dr, (string) $l->debit, 2);
            $cr = bcadd($cr, (string) $l->credit, 2);
        }

        return $normalBalance === 'debit' ? bcsub($dr, $cr, 2) : bcsub($cr, $dr, 2);
    }

    /**
     * Skenario 1: Penerbitan Tagihan Iuran Bulanan Madrasah (Accrual Basis) — Rp 852.000,00.
     * Dr 1210 (852.000) / Cr 4100 (852.000) + INVOICE_ISSUED subledger entry.
     */
    public function test_scenario_01_accrual_invoice_issuance_posts_dr_1210_cr_4100_and_subledger(): void
    {
        $invoice = $this->issueInvoice($this->schoolDarwata, '852000.00', '2026-03-01', '2026-03-15');

        $this->assertEquals(InvoiceStatus::ISSUED, $invoice->status);
        $this->assertEquals('852000.00', (string) $invoice->outstanding_amount);
        $this->assertEquals('852000.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));
        $this->assertEquals('852000.00', $this->getAccountBalance($this->accRev4100->id, 'credit'));

        $rle = ReceivableLedgerEntry::where('receivable_id', $invoice->id)->firstOrFail();
        $this->assertEquals(ReceivableLedgerEntryType::INVOICE_ISSUED, $rle->entry_type);
        $this->assertEquals('852000.00', (string) $rle->debit_amount);
        $this->assertEquals('852000.00', (string) $rle->running_balance);

        $recon = $this->reconciliationService->reconcile($this->org->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('0.00', $recon['receivable_reconciliation']['discrepancy']);
    }

    /**
     * Skenario 2: Pelunasan Pas 100% via Transfer Bank BRI Giro (Exact Match 1:1 — Manual & P8.6 Auto-Post).
     * Dr 1120 (852.000) / Cr 1210 (852.000) — Rule R06 P&L Neutrality!
     */
    public function test_scenario_02_exact_1_to_1_bank_settlement_manual_and_autopost_are_pnl_neutral(): void
    {
        // Part A: Manual exact 1:1 settlement
        $invManual = $this->issueInvoice($this->schoolDarwata, '852000.00', '2026-03-01', '2026-03-15');
        $revBefore = $this->getAccountBalance($this->accRev4100->id, 'credit');

        $receipt = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bankBri308->id,
            'receipt_date' => '2026-03-10',
            'amount' => '852000.00',
            'counterparty_id' => $this->schoolDarwata->id,
            'description' => "Pelunasan {$invManual->receivable_number}",
        ]), $this->maker);

        $this->allocationEngine->allocate(new AllocatePaymentDTO($receipt->id, $invManual->id, '2026-03-10'), $this->checker);

        $invManual->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invManual->status);
        $this->assertEquals('0.00', (string) $invManual->outstanding_amount);
        $this->assertEquals('852000.00', $this->getAccountBalance($this->accBank1120->id, 'debit'));
        $this->assertEquals('0.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));
        $this->assertEquals($revBefore, $this->getAccountBalance($this->accRev4100->id, 'credit')); // Rule R06 P&L neutral

        // Part B: Automated P8.6 deterministic bank matching + Auto-Post (posted_by = NULL, posted_by_rule_id = rule->id)
        $invAuto = $this->issueInvoice($this->schoolDarwata, '852000.00', '2026-03-02', '2026-03-20');
        $revAfterSecondIssue = $this->getAccountBalance($this->accRev4100->id, 'credit');

        $rule = ClassificationRule::create([
            'organization_id' => $this->org->id,
            'name' => 'Auto-Post Iuran Darwata',
            'priority' => 1,
            'version' => 1,
            'rule_type' => 'deterministic',
            'direction' => 'IN',
            'bank_account_id' => $this->bankBri308->id,
            'pattern' => 'INV/LPM/',
            'pattern_type' => 'contains',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'target_account_id' => $this->accAr1210->id,
            'auto_post' => true,
            'max_auto_post_amount' => '5000000.00',
            'confidence' => 1.00,
            'is_active' => true,
            'created_by' => $this->checker->id,
            'approved_by' => $this->approver2->id,
            'approved_at' => now(),
            'effective_from' => '2026-03-01',
            'effective_to' => '2026-12-31',
        ]);

        $import = BankImport::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bankBri308->id,
            'filename' => 'bri_mar2026.xlsx',
            'format' => 'xlsx',
            'file_hash' => hash('sha256', 'gg8-s2-import'),
            'status' => BankImportStatus::DONE,
            'imported_by' => $this->maker->id,
        ]);

        $bankTx = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_import_id' => $import->id,
            'bank_account_id' => $this->bankBri308->id,
            'transaction_date' => '2026-03-11',
            'value_date' => '2026-03-11',
            'direction' => BankTransactionDirection::IN,
            'amount' => '852000.00',
            'description' => "TRF {$invAuto->receivable_number} MI DARWATA SINDANGBARANG",
            'reference_number' => 'BRI-GG8-S2-001',
            'raw_counterparty_name' => 'MI Darwata Sindangbarang',
            'fingerprint' => hash('sha256', 'gg8-s2-tx'),
            'status' => BankTransactionStatus::UNMATCHED,
        ]);

        $bt = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'bank_transaction_id' => $bankTx->id,
            'fiscal_period_id' => $this->periodMar->id,
            'transaction_number' => 'BT-GG8-S2-001',
            'transaction_date' => '2026-03-11',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'direction' => 'IN',
            'amount' => '852000.00',
            'counterparty_id' => $this->schoolDarwata->id,
            'target_account_id' => $this->accAr1210->id,
            'description' => "TRF {$invAuto->receivable_number} MI DARWATA SINDANGBARANG",
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'classification_method' => 'rule',
            'classification_confidence' => 1.0,
            'auto_post_eligible' => true,
            'status' => 'draft',
            'rule_snapshot' => [
                'rule_id' => $rule->id,
                'rule_name' => $rule->name,
                'approved_by' => $this->approver2->id,
                'approved_at' => now()->toIso8601String(),
                'auto_post_eligible' => true,
                'confidence' => 1.0,
            ],
        ]);

        $autoRes = $this->bankMatchingService->matchAndAutoPost($bt);
        $this->assertEquals(ReceivableMatchStatus::EXACT_MATCH->value, $autoRes['match_status']);
        $this->assertTrue($autoRes['auto_posted']);
        $this->assertEquals(AutoPostDecisionOutcome::ELIGIBLE->value, $autoRes['auto_post_outcome']);

        $invAuto->refresh();
        $bt->refresh();
        $autoJournal = JournalEntry::findOrFail($bt->posted_journal_entry_id);
        $this->assertNull($autoJournal->posted_by);
        $this->assertEquals($rule->id, $autoJournal->posted_by_rule_id);
        $this->assertEquals(InvoiceStatus::PAID, $invAuto->status);
        $this->assertEquals('0.00', (string) $invAuto->outstanding_amount);
        $this->assertEquals($revAfterSecondIssue, $this->getAccountBalance($this->accRev4100->id, 'credit'));

        $recon = $this->reconciliationService->reconcile($this->org->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('0.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
    }

    /**
     * Skenario 3: Pembayaran Parsial / Cicilan (Partial Payment 1:1) — Rp 2.000.000 bayar Rp 750.000 -> sisa Rp 1.250.000.
     */
    public function test_scenario_03_partial_payment_1_to_1_reduces_outstanding_deterministically(): void
    {
        $invoice = $this->issueInvoice($this->schoolMts, '2000000.00', '2026-03-01', '2026-03-20');

        $receipt = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bankBri308->id,
            'receipt_date' => '2026-03-15',
            'amount' => '750000.00',
            'counterparty_id' => $this->schoolMts->id,
        ]), $this->maker);

        $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($receipt->id, $invoice->id, '2026-03-15'), $this->checker);

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $invoice->status);
        $this->assertEquals('750000.00', (string) $invoice->paid_amount);
        $this->assertEquals('1250000.00', (string) $invoice->outstanding_amount);
        $this->assertEquals('750000.00', $this->getAccountBalance($this->accBank1120->id, 'debit'));
        $this->assertEquals('1250000.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));

        $recon = $this->reconciliationService->reconcile($this->org->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('1250000.00', $recon['receivable_reconciliation']['subledger_outstanding_total']);
    }

    /**
     * Skenario 4 & 5: Overpayment Compound Entry (Rp 1.300.000 untuk Rp 1.000.000 -> Rp 300.000 ke Akun 2200)
     * dilanjutkan Reklasifikasi Saldo Titipan 2200 ke Tagihan April Rp 500.000 tanpa debit Bank!
     */
    public function test_scenarios_04_and_05_overpayment_to_2200_and_reclassification_to_new_invoice(): void
    {
        // Skenario 4: Tagihan Maret Rp 1.000.000 dibayar Rp 1.300.000
        $invMar = $this->issueInvoice($this->schoolSmk, '1000000.00', '2026-03-01', '2026-03-20');
        $receipt = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bankBri308->id,
            'receipt_date' => '2026-03-20',
            'amount' => '1300000.00',
            'counterparty_id' => $this->schoolSmk->id,
        ]), $this->maker);

        $alloc = $this->allocationEngine->allocateWithOverpayment(
            new AllocatePaymentDTO($receipt->id, $invMar->id, '2026-03-20', null, null, false, true),
            $this->checker
        );

        $invMar->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invMar->status);
        $this->assertEquals('0.00', (string) $invMar->outstanding_amount);
        $this->assertEquals('1300000.00', $this->getAccountBalance($this->accBank1120->id, 'debit'));
        $this->assertEquals('0.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));
        $this->assertEquals('300000.00', $this->getAccountBalance($this->accUnapplied2200->id, 'credit'));

        $credit = $alloc->generatedOverpaymentCredit;
        $this->assertNotNull($credit);
        $this->assertEquals('300000.00', (string) $credit->available_amount);

        // Skenario 5: Tagihan April Rp 500.000 dipotong kredit 2200 Rp 300.000 (TANPA debit Bank!)
        $invApr = $this->issueInvoice($this->schoolSmk, '500000.00', '2026-04-01', '2026-04-20');
        $this->creditService->approve($credit->id, $this->approver2);
        $this->creditService->applyToInvoice(
            new ApplyCreditBalanceDTO($credit->id, $invApr->id, '300000.00', '2026-04-05'),
            $this->approver2
        );

        $invApr->refresh();
        $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $invApr->status);
        $this->assertEquals('200000.00', (string) $invApr->outstanding_amount);
        $this->assertEquals('1300000.00', $this->getAccountBalance($this->accBank1120->id, 'debit')); // ZERO second bank debit
        $this->assertEquals('0.00', $this->getAccountBalance($this->accUnapplied2200->id, 'credit'));
        $this->assertEquals('200000.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));

        $recon = $this->reconciliationService->reconcile($this->org->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('200000.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
    }

    /**
     * Skenario 6: Penerimaan Belum Teridentifikasi Masuk Titipan 2200 (Rp 1.500.000),
     * Disusul Identifikasi & Resolusi Tagihan (Dr 2200 / Cr 1210, ZERO second Bank debit).
     */
    public function test_scenario_06_unidentified_cash_to_2200_followed_by_verified_invoice_resolution(): void
    {
        $invoice = $this->issueInvoice($this->schoolKesugihan, '1500000.00', '2026-03-01', '2026-03-20');

        // Tahap 6A: Dr 1120 (1.5M) / Cr 2200 (1.5M)
        $unappliedJournal = $this->postingService->post(
            $this->postingService->createDraft([
                'organization_id' => $this->org->id,
                'entry_date' => '2026-03-09',
                'entry_type' => JournalEntry::TYPE_RECEIPT,
                'description' => 'Transfer masuk HAMBA ALLAH / NN',
                'lines' => [
                    ['account_id' => $this->accBank1120->id, 'debit' => '1500000.00', 'credit' => '0.00'],
                    ['account_id' => $this->accUnapplied2200->id, 'debit' => '0.00', 'credit' => '1500000.00'],
                ],
            ], $this->maker),
            $this->checker
        );

        $bt = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->periodMar->id,
            'transaction_number' => 'BT-GG8-S6-001',
            'transaction_date' => '2026-03-09',
            'transaction_type' => 'UNAPPLIED_CASH',
            'direction' => 'IN',
            'amount' => '1500000.00',
            'description' => 'HAMBA ALLAH / NN',
            'status' => 'posted',
            'posted_journal_entry_id' => $unappliedJournal->id,
        ]);

        $receipt = PaymentReceipt::create([
            'organization_id' => $this->org->id,
            'receipt_number' => 'RCP-GG8-S6-001',
            'business_transaction_id' => $bt->id,
            'gl_journal_entry_id' => $unappliedJournal->id,
            'bank_account_id' => $this->bankBri308->id,
            'receipt_date' => '2026-03-09',
            'amount' => '1500000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '1500000.00',
            'status' => PaymentReceiptStatus::REQUIRES_REVIEW,
            'review_reason' => 'UNKNOWN_PAYER',
            'created_by' => $this->maker->id,
        ]);

        // Historical reconciliation as of 2026-03-10 attributes 1.5M unapplied receipt to GL 2200
        $reconBefore = $this->reconciliationService->reconcile($this->org->id, '2026-03-10');
        $this->assertEquals('BALANCED', $reconBefore['reconciliation_status']);
        $this->assertEquals('1500000.00', $reconBefore['liability_2200_attribution']['attributed_unapplied_receipts_in_gl']);

        // Tahap 6B: Resolve to verified invoice -> Dr 2200 (1.5M) / Cr 1210 (1.5M)
        app(UnappliedPaymentResolutionService::class)->resolve(
            new ResolveUnappliedPaymentDTO(
                paymentReceiptId: $receipt->id,
                counterpartyId: $this->schoolKesugihan->id,
                invoiceId: $invoice->id,
                resolutionDate: '2026-03-12',
                notes: 'Diverifikasi dari bukti transfer fisik MI Kesugihan'
            ),
            $this->checker
        );

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
        $this->assertEquals('1500000.00', $this->getAccountBalance($this->accBank1120->id, 'debit')); // STILL 1.5M, no double debit
        $this->assertEquals('0.00', $this->getAccountBalance($this->accUnapplied2200->id, 'credit'));
        $this->assertEquals('0.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));

        $reconAfter = $this->reconciliationService->reconcile($this->org->id);
        $this->assertEquals('BALANCED', $reconAfter['reconciliation_status']);
    }

    /**
     * Skenario 7: Satu Pembayaran Rp 3.000.000 untuk 3 Tagihan @ Rp 1.000.000 (1:N Allocation).
     */
    public function test_scenario_07_single_payment_split_across_multiple_invoices_1_to_n(): void
    {
        $inv1 = $this->issueInvoice($this->schoolDarwata, '1000000.00', '2026-03-01', '2026-03-10');
        $inv2 = $this->issueInvoice($this->schoolDarwata, '1000000.00', '2026-03-02', '2026-03-15');
        $inv3 = $this->issueInvoice($this->schoolDarwata, '1000000.00', '2026-03-03', '2026-03-20');

        $receipt = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bankBri308->id,
            'receipt_date' => '2026-03-18',
            'amount' => '3000000.00',
            'counterparty_id' => $this->schoolDarwata->id,
        ]), $this->maker);

        $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($receipt->id, $inv1->id, '2026-03-18', null, '1000000.00'), $this->checker);
        $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($receipt->id, $inv2->id, '2026-03-18', null, '1000000.00'), $this->checker);
        $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($receipt->id, $inv3->id, '2026-03-18', null, '1000000.00'), $this->checker);

        foreach ([$inv1, $inv2, $inv3] as $inv) {
            $inv->refresh();
            $this->assertEquals(InvoiceStatus::PAID, $inv->status);
            $this->assertEquals('0.00', (string) $inv->outstanding_amount);
        }

        $receipt->refresh();
        $this->assertEquals(PaymentReceiptStatus::ALLOCATED, $receipt->status);
        $this->assertEquals('0.00', (string) $receipt->unallocated_amount);
        $this->assertEquals('3000000.00', $this->getAccountBalance($this->accBank1120->id, 'debit'));
        $this->assertEquals('0.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));

        $recon = $this->reconciliationService->reconcile($this->org->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
    }

    /**
     * Skenario 8: Banyak Pembayaran (3 x Rp 2.000.000) untuk Satu Tagihan Rp 6.000.000 (N:1 Allocation).
     */
    public function test_scenario_08_multiple_payments_for_single_invoice_n_to_1(): void
    {
        $invoice = $this->issueInvoice($this->schoolMts, '6000000.00', '2026-03-01', '2026-03-30');

        foreach (['2026-03-10', '2026-03-18', '2026-03-25'] as $payDate) {
            $r = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
                'organization_id' => $this->org->id,
                'bank_account_id' => $this->bankBri308->id,
                'receipt_date' => $payDate,
                'amount' => '2000000.00',
                'counterparty_id' => $this->schoolMts->id,
            ]), $this->maker);

            $this->allocationEngine->allocatePartial(new AllocatePaymentDTO($r->id, $invoice->id, $payDate), $this->checker);
        }

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);
        $this->assertEquals('6000000.00', (string) $invoice->paid_amount);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);

        $paymentLedgerCount = ReceivableLedgerEntry::where('receivable_id', $invoice->id)
            ->where('entry_type', ReceivableLedgerEntryType::PAYMENT_ALLOCATED->value)
            ->count();
        $this->assertEquals(3, $paymentLedgerCount);
        $this->assertEquals('6000000.00', $this->getAccountBalance($this->accBank1120->id, 'debit'));
        $this->assertEquals('0.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));

        $recon = $this->reconciliationService->reconcile($this->org->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
    }

    /**
     * Skenario 9: Pembebasan / Penghapusan Piutang Resmi (Authorized Debt Waiver) — SK No. 042/SK/LPM/III/2026.
     * Dr 5100 (500.000) / Cr 1210 (500.000) + WAIVER subledger entry + GL 1210 == Subledger == Aging.
     */
    public function test_scenario_09_authorized_debt_waiver_posts_dr_5100_cr_1210_and_balances_gl(): void
    {
        $invoice = $this->issueInvoice($this->schoolPrasejahtera, '500000.00', '2026-03-01', '2026-03-20');

        $waiver = $this->waiverService->propose(
            receivableId: $invoice->id,
            waiverAmount: '500000.00',
            waiverReason: 'Terdampak bencana banjir bandang',
            legalBasisDocument: '042/SK/LPM/III/2026',
            proposer: $this->maker,
            waiverDate: '2026-03-28'
        );

        $approved = $this->waiverService->approve($waiver->id, $this->checker);
        $this->assertEquals(WaiverStatus::APPROVED, $approved->status);

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::REVERSED, $invoice->status);
        $this->assertEquals('500000.00', (string) $invoice->waived_amount);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
        $this->assertEquals('500000.00', $this->getAccountBalance($this->accExp5100->id, 'debit'));
        $this->assertEquals('0.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));

        $recon = $this->reconciliationService->reconcile($this->org->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $aging = $this->agingService->getAgingSummary($this->org->id, '2026-03-31');
        $this->assertEquals('0.00', $aging['summary']['total_outstanding']);
    }

    /**
     * Skenario 10: Pembatalan Tagihan yang Salah Diterbitkan (Invoice Cancellation & Reversal) — Rp 600.000,00.
     * Dr 4100 (600.000) / Cr 1210 (600.000) -> Revenue = 0.00, AR = 0.00, Subledger balanced.
     */
    public function test_scenario_10_issued_invoice_cancellation_posts_reversal_dr_4100_cr_1210(): void
    {
        $invoice = $this->issueInvoice($this->schoolDarwata, '600000.00', '2026-03-05', '2026-03-25');
        $this->assertEquals('600000.00', $this->getAccountBalance($this->accRev4100->id, 'credit'));
        $this->assertEquals('600000.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));

        $cancelled = $this->invoiceService->cancel($invoice, 'Kesalahan input data rombel', $this->checker, '2026-03-29');

        $this->assertTrue(in_array($cancelled->status, [InvoiceStatus::CANCELLED, InvoiceStatus::REVERSED], true));
        $this->assertEquals('0.00', $this->getAccountBalance($this->accRev4100->id, 'credit'));
        $this->assertEquals('0.00', $this->getAccountBalance($this->accAr1210->id, 'debit'));

        $recon = $this->reconciliationService->reconcile($this->org->id);
        $this->assertEquals('BALANCED', $recon['reconciliation_status']);
        $this->assertEquals('0.00', $recon['receivable_reconciliation']['subledger_outstanding_total']);
    }
}
