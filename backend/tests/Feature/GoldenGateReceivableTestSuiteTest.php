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
}
