<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\AutoPostExecutionCoordinator;
use App\Domain\Accounting\Services\BankTransferPostingCoordinator;
use App\Domain\Accounting\Services\BusinessTransactionPostingCoordinator;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalDraftGenerator;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\Services\OpeningBalanceService;
use App\Domain\Accounting\Services\UnappliedCashHandler;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundCommitmentService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Fund\Services\FundReturnService;
use App\Domain\Fund\Services\FundService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\Enums\CreditBalanceStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Services\CreditBalanceService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\ReceivableWaiverService;
use App\Domain\Reconciliation\Enums\ReconciliationItemType;
use App\Domain\Reconciliation\Services\ReconciliationExceptionService;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P143PeriodLockEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private FiscalPeriod $period;

    private User $admin;

    private User $operator;

    private User $approver;

    private User $reconciler;

    private Account $cashAccount;

    private Account $bankAccountGl;

    private Account $bankAccountGl2;

    private Account $receivableGl;

    private Account $fundControlGl;

    private Account $revenueAccount;

    private Account $expenseAccount;

    private BankAccount $bank1;

    private BankAccount $bank2;

    private Counterparty $school;

    private string $txDate;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->admin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->approver = User::where('email', 'approver@maarif-cilacap.org')->firstOrFail();
        $this->reconciler = User::where('email', 'reconciler@maarif-cilacap.org')->firstOrFail();

        TenantContext::setTenantId($this->org->id);

        $this->period = FiscalPeriod::where('organization_id', $this->org->id)->firstOrFail();
        $this->txDate = $this->period->start_date->copy()->addDays(9)->format('Y-m-d');

        $this->cashAccount = Account::where('organization_id', $this->org->id)->where('code', '1110')->firstOrFail();
        $this->bankAccountGl = Account::where('organization_id', $this->org->id)->where('code', '1130')->firstOrFail();
        $this->bankAccountGl2 = Account::where('organization_id', $this->org->id)->where('code', '1120')->firstOrFail();
        $this->receivableGl = Account::where('organization_id', $this->org->id)->where('code', '1210')->firstOrFail();
        $this->fundControlGl = Account::where('organization_id', $this->org->id)->where('code', '2110')->firstOrFail();
        $this->revenueAccount = Account::where('organization_id', $this->org->id)->where('code', '4100')->firstOrFail();
        $this->expenseAccount = Account::where('organization_id', $this->org->id)->where('code', '5100')->firstOrFail();

        $banks = BankAccount::where('organization_id', $this->org->id)->orderBy('id')->get();
        $this->bank1 = $banks->first() ?? BankAccount::create([
            'organization_id' => $this->org->id,
            'bank_name' => 'BRI 1',
            'account_number' => 'P143-BRI-001',
            'account_name' => 'BRI Operasional 1',
            'branch' => 'Cilacap',
            'type' => 'giro',
            'account_id' => $this->bankAccountGl->id,
            'is_active' => true,
        ]);
        $this->bank2 = $banks->count() > 1 ? $banks->get(1) : BankAccount::create([
            'organization_id' => $this->org->id,
            'bank_name' => 'BRI 2',
            'account_number' => 'P143-BRI-002',
            'account_name' => 'BRI Operasional 2',
            'branch' => 'Cilacap',
            'type' => 'simpedes',
            'account_id' => $this->bankAccountGl2->id,
            'is_active' => true,
        ]);

        $this->school = Counterparty::where('organization_id', $this->org->id)
            ->where('role', Counterparty::ROLE_SCHOOL)
            ->first() ?? Counterparty::create([
                'organization_id' => $this->org->id,
                'code' => 'SCH-P143-01',
                'name' => 'MI Ma\'arif P143',
                'role' => Counterparty::ROLE_SCHOOL,
                'is_active' => true,
            ]);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function assertThrowsClosedPeriod(callable $fn, string $label): void
    {
        try {
            $fn();
            $this->fail("Expected ClosedFiscalPeriodException for [{$label}], but operation succeeded.");
        } catch (ClosedFiscalPeriodException $e) {
            $this->assertNotEmpty($e->getMessage(), "Empty exception message for [{$label}].");
        }
    }

    public function test_sec_p14_10_period_lock_blocks_all_posting_and_mutation_paths_on_soft_close_and_closed(): void
    {
        $periodService = app(FiscalPeriodService::class);
        $postingService = app(JournalPostingService::class);
        $draftGenerator = app(JournalDraftGenerator::class);
        $btCoordinator = app(BusinessTransactionPostingCoordinator::class);
        $autoPostCoordinator = app(AutoPostExecutionCoordinator::class);
        $transferCoordinator = app(BankTransferPostingCoordinator::class);
        $unappliedHandler = app(UnappliedCashHandler::class);
        $openingService = app(OpeningBalanceService::class);
        $invoiceService = app(InvoiceService::class);
        $allocationEngine = app(PaymentAllocationEngine::class);
        $creditService = app(CreditBalanceService::class);
        $waiverService = app(ReceivableWaiverService::class);
        $fundService = app(FundService::class);
        $fundAllocService = app(FundAllocationService::class);
        $fundCommitService = app(FundCommitmentService::class);
        $fundRealizeService = app(FundRealizationService::class);
        $fundReturnService = app(FundReturnService::class);
        $reconSessionService = app(ReconciliationSessionService::class);
        $reconExceptionService = app(ReconciliationExceptionService::class);

        // =====================================================================
        // STEP 1: Prepare realistic open-period fixtures across all 9 engines
        // =====================================================================

        // 1A. Manual draft journal & posted journal (for reversal test)
        $draftJournal = $postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->txDate,
            'description' => 'Draft manual P14.3',
            'lines' => [
                ['account_id' => $this->cashAccount->id, 'debit' => '100000.00', 'credit' => '0.00'],
                ['account_id' => $this->revenueAccount->id, 'debit' => '0.00', 'credit' => '100000.00'],
            ],
        ], $this->operator);

        $postedJournal = $postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->txDate,
            'description' => 'Posted manual P14.3',
            'lines' => [
                ['account_id' => $this->cashAccount->id, 'debit' => '150000.00', 'credit' => '0.00'],
                ['account_id' => $this->revenueAccount->id, 'debit' => '0.00', 'credit' => '150000.00'],
            ],
        ], $this->operator);
        $postedJournal = $postingService->post($postedJournal, $this->approver);

        // 1B. BusinessTransaction with draft journal (for BT Coordinator)
        $bankTx1 = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bank1->id,
            'transaction_date' => $this->txDate,
            'direction' => BankTransactionDirection::IN->value,
            'amount' => '200000.00',
            'description' => 'Setoran Iuran P14.3',
            'fingerprint' => hash('sha256', 'p143-bt-1'),
            'status' => BankTransactionStatus::UNMATCHED->value,
        ]);
        $btManual = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'bank_transaction_id' => $bankTx1->id,
            'transaction_number' => 'BT-P143-001',
            'transaction_date' => $this->txDate,
            'direction' => 'IN',
            'amount' => '200000.00',
            'transaction_type' => 'DIRECT_INCOME',
            'target_account_id' => $this->revenueAccount->id,
            'classification_status' => ClassificationStatus::REVIEWED,
            'status' => 'classified',
            'description' => 'Setoran Iuran P14.3',
        ]);
        $draftGenerator->generate($btManual, $this->operator, ['bank_account' => $this->bank1]);

        // 1C. Auto-Post eligible BusinessTransaction + approved rule
        $rule = ClassificationRule::create([
            'organization_id' => $this->org->id,
            'name' => 'AutoPost Rule P14.3',
            'priority' => 10,
            'rule_type' => 'keyword',
            'direction' => 'IN',
            'pattern' => 'AUTOPOST-P143',
            'pattern_type' => 'contains',
            'transaction_type' => 'DIRECT_INCOME',
            'target_account_id' => $this->revenueAccount->id,
            'confidence' => 0.98,
            'auto_post' => true,
            'max_auto_post_amount' => '500000.00',
            'is_active' => true,
            'version' => 1,
            'created_by' => $this->operator->id,
            'approved_by' => $this->approver->id,
            'approved_at' => now(),
        ]);
        $bankTxAuto = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bank1->id,
            'transaction_date' => $this->txDate,
            'direction' => BankTransactionDirection::IN->value,
            'amount' => '120000.00',
            'description' => 'AUTOPOST-P143 Direct Income',
            'fingerprint' => hash('sha256', 'p143-bt-auto'),
            'status' => BankTransactionStatus::UNMATCHED->value,
        ]);
        $btAutoPost = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'bank_transaction_id' => $bankTxAuto->id,
            'transaction_number' => 'BT-P143-AUTO',
            'transaction_date' => $this->txDate,
            'direction' => 'IN',
            'amount' => '120000.00',
            'transaction_type' => 'DIRECT_INCOME',
            'target_account_id' => $this->revenueAccount->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'status' => 'classified',
            'description' => 'AUTOPOST-P143 Direct Income',
            'rule_snapshot' => [
                'rule_id' => $rule->id,
                'version' => $rule->version,
            ],
        ]);
        $draftGenerator->generate($btAutoPost, $this->operator, ['bank_account' => $this->bank1]);

        // 1D. Paired Bank Transfer (OUT + IN)
        $btOutBank = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bank1->id,
            'transaction_date' => $this->txDate,
            'direction' => BankTransactionDirection::OUT->value,
            'amount' => '300000.00',
            'description' => 'Transfer keluar P14.3',
            'fingerprint' => hash('sha256', 'p143-trf-out'),
            'status' => BankTransactionStatus::UNMATCHED->value,
        ]);
        $btInBank = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bank2->id,
            'transaction_date' => $this->txDate,
            'direction' => BankTransactionDirection::IN->value,
            'amount' => '300000.00',
            'description' => 'Transfer masuk P14.3',
            'fingerprint' => hash('sha256', 'p143-trf-in'),
            'status' => BankTransactionStatus::UNMATCHED->value,
        ]);
        $trfOut = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'bank_transaction_id' => $btOutBank->id,
            'transaction_number' => 'BT-P143-TRF-OUT',
            'transaction_date' => $this->txDate,
            'direction' => 'OUT',
            'amount' => '300000.00',
            'transaction_type' => 'BANK_TRANSFER',
            'transfer_pairing_status' => 'PAIRED',
            'classification_status' => ClassificationStatus::REVIEWED,
            'status' => 'classified',
            'description' => 'Transfer keluar P14.3',
        ]);
        $trfIn = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'bank_transaction_id' => $btInBank->id,
            'transaction_number' => 'BT-P143-TRF-IN',
            'transaction_date' => $this->txDate,
            'direction' => 'IN',
            'amount' => '300000.00',
            'transaction_type' => 'BANK_TRANSFER',
            'transfer_pairing_status' => 'PAIRED',
            'paired_business_transaction_id' => $trfOut->id,
            'classification_status' => ClassificationStatus::REVIEWED,
            'status' => 'classified',
            'description' => 'Transfer masuk P14.3',
        ]);
        $trfOut->update(['paired_business_transaction_id' => $trfIn->id]);

        // 1E. Unapplied Cash BT
        $unappliedBankTx = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bank1->id,
            'transaction_date' => $this->txDate,
            'direction' => BankTransactionDirection::IN->value,
            'amount' => '75000.00',
            'description' => 'Titipan belum jelas P14.3',
            'fingerprint' => hash('sha256', 'p143-unapplied'),
            'status' => BankTransactionStatus::UNMATCHED->value,
        ]);
        $btUnapplied = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'bank_transaction_id' => $unappliedBankTx->id,
            'transaction_number' => 'BT-P143-UNAPPLIED',
            'transaction_date' => $this->txDate,
            'direction' => 'IN',
            'amount' => '75000.00',
            'transaction_type' => 'UNAPPLIED_CASH',
            'classification_status' => ClassificationStatus::REVIEWED,
            'status' => 'classified',
            'description' => 'Titipan belum jelas P14.3',
        ]);

        // 1F. Pending Opening Balance Source
        $openingSource = $openingService->recordSource([
            'organization_id' => $this->org->id,
            'effective_date' => $this->period->start_date->format('Y-m-d'),
            'amount' => '500000.00',
            'direction' => 'debit',
            'description' => 'Opening P14.3',
        ], $this->operator);

        // 1G. AR Fixtures: BillingType, approved invoice (for issue), issued invoice + receipt + credit + waiver
        $billingType = BillingType::create([
            'organization_id' => $this->org->id,
            'code' => 'BT-P143',
            'name' => 'Iuran P14.3',
            'category' => 'routine',
            'billing_cycle' => 'monthly',
            'target_account_id' => $this->revenueAccount->id,
            'receivable_account_id' => $this->receivableGl->id,
            'revenue_recognition_mode' => 'full_accrual',
            'is_active' => true,
        ]);

        $approvedInvoice = $invoiceService->createDraft(CreateInvoiceDTO::fromArray([
            'counterparty_id' => $this->school->id,
            'receivable_type' => 'school_fee',
            'issue_date' => $this->txDate,
            'due_date' => $this->period->end_date->format('Y-m-d'),
            'description' => 'Invoice approved P14.3',
            'items' => [[
                'billing_type_id' => $billingType->id,
                'description' => 'Iuran Bulanan',
                'quantity' => 1,
                'unit_price' => '250000.00',
            ]],
        ], $this->org->id), $this->operator);
        $approvedInvoice = $invoiceService->submitForApproval($approvedInvoice, $this->operator);
        $approvedInvoice = $invoiceService->approve($approvedInvoice, $this->approver);

        $issuedInvoice = $invoiceService->createDraft(CreateInvoiceDTO::fromArray([
            'counterparty_id' => $this->school->id,
            'receivable_type' => 'school_fee',
            'issue_date' => $this->txDate,
            'due_date' => $this->period->end_date->format('Y-m-d'),
            'description' => 'Invoice issued P14.3',
            'items' => [[
                'billing_type_id' => $billingType->id,
                'description' => 'Iuran Bulanan 2',
                'quantity' => 1,
                'unit_price' => '400000.00',
            ]],
        ], $this->org->id), $this->operator);
        $issuedInvoice = $invoiceService->submitForApproval($issuedInvoice, $this->operator);
        $issuedInvoice = $invoiceService->approve($issuedInvoice, $this->approver);
        $issuedInvoice = $invoiceService->issue($issuedInvoice, $this->approver);

        $receiptBankTx = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bank1->id,
            'transaction_date' => $this->txDate,
            'direction' => BankTransactionDirection::IN->value,
            'amount' => '400000.00',
            'description' => 'Bayar Invoice P14.3',
            'fingerprint' => hash('sha256', 'p143-receipt'),
            'status' => BankTransactionStatus::UNMATCHED->value,
        ]);
        $receipt = PaymentReceipt::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bank1->id,
            'bank_transaction_id' => $receiptBankTx->id,
            'counterparty_id' => $this->school->id,
            'receipt_number' => 'RCP-P143-001',
            'receipt_date' => $this->txDate,
            'amount' => '400000.00',
            'allocated_amount' => '0.00',
            'unallocated_amount' => '400000.00',
            'status' => 'received',
            'created_by' => $this->operator->id,
        ]);

        // Unapplied receipt -> approved credit balance
        $creditReceiptBankTx = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bank1->id,
            'transaction_date' => $this->txDate,
            'direction' => BankTransactionDirection::IN->value,
            'amount' => '100000.00',
            'description' => 'Kelebihan bayar P14.3',
            'fingerprint' => hash('sha256', 'p143-credit-receipt'),
            'status' => BankTransactionStatus::UNMATCHED->value,
        ]);
        $creditReceipt = PaymentReceipt::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bank1->id,
            'bank_transaction_id' => $creditReceiptBankTx->id,
            'counterparty_id' => $this->school->id,
            'receipt_number' => 'RCP-P143-CRD',
            'receipt_date' => $this->txDate,
            'amount' => '100000.00',
            'allocated_amount' => '0.00',
            'unallocated_amount' => '100000.00',
            'status' => 'received',
            'created_by' => $this->admin->id,
        ]);
        $creditBalance = $creditService->recordFromUnappliedReceipt(
            paymentReceiptId: $creditReceipt->id,
            counterpartyId: $this->school->id,
            amount: '100000.00',
            actor: $this->operator,
            creditDate: $this->txDate,
            notes: 'Credit P14.3'
        );
        $creditBalance = $creditService->approve($creditBalance->id, $this->approver);
        $this->assertSame(CreditBalanceStatus::AVAILABLE, $creditBalance->status);

        $waiver = $waiverService->propose(
            receivableId: $issuedInvoice->id,
            waiverAmount: '50000.00',
            waiverReason: 'Keringanan P14.3',
            legalBasisDocument: 'SK-P143-001',
            proposer: $this->operator,
            waiverDate: $this->txDate
        );

        // 1H. Fund Fixtures: active allocation + pending allocation + pending commitment + pending realization + posted realization & pending return
        $fund = $fundService->createFund([
            'organization_id' => $this->org->id,
            'code' => 'FND-P143',
            'name' => 'Dana P14.3',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->fundControlGl->id,
        ], $this->admin);

        $activeAlloc = $fundAllocService->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $fund->id,
            'allocation_date' => $this->txDate,
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->bank1->id,
            'allocated_amount' => '1000000.00',
            'description' => 'Active Alloc P14.3',
        ], $this->operator);
        $fundAllocService->submit($activeAlloc->id, $this->operator);
        $activeAlloc = $fundAllocService->approveAndPost($activeAlloc->id, $this->approver);

        $pendingAlloc = $fundAllocService->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $fund->id,
            'allocation_date' => $this->txDate,
            'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
            'bank_account_id' => $this->bank1->id,
            'allocated_amount' => '250000.00',
            'description' => 'Pending Alloc P14.3',
        ], $this->operator);
        $fundAllocService->submit($pendingAlloc->id, $this->operator);

        $pendingCommitment = $fundCommitService->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $activeAlloc->id,
            'commitment_date' => $this->txDate,
            'committed_amount' => '150000.00',
            'description' => 'Pending Commit P14.3',
        ], $this->operator);

        $pendingRealization = $fundRealizeService->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $activeAlloc->id,
            'from_committed' => false,
            'realization_date' => $this->txDate,
            'bank_account_id' => $this->bank1->id,
            'amount' => '200000.00',
            'description' => 'Pending Realize P14.3',
        ], $this->operator);
        $fundRealizeService->submit($pendingRealization->id, $this->operator);

        $postedRealization = $fundRealizeService->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $activeAlloc->id,
            'from_committed' => false,
            'realization_date' => $this->txDate,
            'bank_account_id' => $this->bank1->id,
            'amount' => '300000.00',
            'description' => 'Posted Realize P14.3',
        ], $this->operator);
        $fundRealizeService->submit($postedRealization->id, $this->operator);
        $postedRealization = $fundRealizeService->approveAndPost($postedRealization->id, $this->approver);

        $pendingReturn = $fundReturnService->createDraft([
            'organization_id' => $this->org->id,
            'fund_realization_id' => $postedRealization->id,
            'return_date' => $this->txDate,
            'bank_account_id' => $this->bank1->id,
            'amount' => '50000.00',
            'reason' => 'LPJ Sisa Dana P14.3',
        ], $this->operator);
        $fundReturnService->submit($pendingReturn->id, $this->operator);

        // 1I. Bank Reconciliation with approved adjustment exception
        $feeBankTx = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bank1->id,
            'transaction_date' => $this->txDate,
            'direction' => BankTransactionDirection::OUT->value,
            'amount' => '15000.00',
            'description' => 'Biaya admin bank P14.3',
            'fingerprint' => hash('sha256', 'p143-bank-fee'),
            'status' => BankTransactionStatus::UNMATCHED->value,
        ]);

        $recon = $reconSessionService->create([
            'bank_account_id' => $this->bank1->id,
            'fiscal_period_id' => $this->period->id,
            'reconciliation_date' => $this->period->end_date->format('Y-m-d'),
            'statement_opening_balance' => '0.00',
            'bank_balance' => '0.00',
        ], $this->reconciler);

        $reconException = $reconExceptionService->addException($recon->id, [
            'item_type' => ReconciliationItemType::BANK_FEE_UNRECORDED->value,
            'bank_transaction_id' => $feeBankTx->id,
            'evidence' => 'Bukti mutasi biaya admin bank rekening koran P14.3',
            'notes' => 'Biaya admin bank P14.3',
        ], $this->reconciler);
        $reconException = $reconExceptionService->approveException($recon->id, $reconException->id, $this->approver);

        $journalCountBeforeLock = JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count();

        // =====================================================================
        // STEP 2: Verify ALL 9 posting/mutation paths blocked in SOFT_CLOSE
        // =====================================================================
        $periodService->softClosePeriod($this->period, $this->approver);
        $this->period->refresh();
        $this->assertSame(FiscalPeriod::STATUS_SOFT_CLOSE, $this->period->status);

        $runAllLockAssertions = function (string $phaseLabel) use (
            $draftJournal,
            $postedJournal,
            $btManual,
            $btAutoPost,
            $trfOut,
            $btUnapplied,
            $openingSource,
            $approvedInvoice,
            $issuedInvoice,
            $receipt,
            $creditBalance,
            $waiver,
            $fund,
            $activeAlloc,
            $pendingAlloc,
            $pendingCommitment,
            $pendingRealization,
            $postedRealization,
            $pendingReturn,
            $recon,
            $reconException,
            $postingService,
            $btCoordinator,
            $autoPostCoordinator,
            $transferCoordinator,
            $unappliedHandler,
            $openingService,
            $invoiceService,
            $allocationEngine,
            $creditService,
            $waiverService,
            $fundAllocService,
            $fundCommitService,
            $fundRealizeService,
            $fundReturnService,
            $reconExceptionService
        ): void {
            // 1. Manual Journal via HTTP API (createDraft, post, reverse)
            Sanctum::actingAs($this->operator);
            $this->postJson('/api/v1/journal-entries', [
                'entry_date' => $this->txDate,
                'description' => "Blocked draft {$phaseLabel}",
                'lines' => [
                    ['account_id' => $this->cashAccount->id, 'debit' => '10000.00', 'credit' => '0.00'],
                    ['account_id' => $this->revenueAccount->id, 'debit' => '0.00', 'credit' => '10000.00'],
                ],
            ])->assertStatus(422)->assertJsonPath('error', 'CLOSED_FISCAL_PERIOD');

            Sanctum::actingAs($this->approver);
            $this->postJson('/api/v1/journal-entries/'.$draftJournal->id.'/post')
                ->assertStatus(422)
                ->assertJsonPath('error', 'CLOSED_FISCAL_PERIOD');

            $this->assertThrowsClosedPeriod(
                fn () => $postingService->reverse($postedJournal, $this->approver, $this->txDate, 'Reversal blocked'),
                "{$phaseLabel}: JournalPostingService::reverse"
            );

            // 2. BusinessTransaction Approve & Post
            $this->assertThrowsClosedPeriod(
                fn () => $btCoordinator->approveAndPost($btManual->id, $this->approver),
                "{$phaseLabel}: BusinessTransactionPostingCoordinator::approveAndPost"
            );

            // 3. Auto-Post Batch Execution
            $autoResult = $autoPostCoordinator->execute($btAutoPost->id);
            $this->assertFalse($autoResult['success'], "AutoPost MUST be blocked in {$phaseLabel}.");

            // 4. Bank Transfer Posting
            $this->assertThrowsClosedPeriod(
                fn () => $transferCoordinator->createTransferJournalDraft($trfOut, $this->operator),
                "{$phaseLabel}: BankTransferPostingCoordinator::createTransferJournalDraft"
            );

            // 5. Unapplied Cash (createDraft & resolve)
            $this->assertThrowsClosedPeriod(
                fn () => $unappliedHandler->createDraft($btUnapplied, $this->operator),
                "{$phaseLabel}: UnappliedCashHandler::createDraft"
            );
            $this->assertThrowsClosedPeriod(
                fn () => $unappliedHandler->resolve($btUnapplied, ['target_account_id' => $this->revenueAccount->id], $this->approver),
                "{$phaseLabel}: UnappliedCashHandler::resolve"
            );

            // 6. Opening Balance (HTTP create & service process)
            Sanctum::actingAs($this->operator);
            $this->postJson('/api/v1/opening-balances', [
                'effective_date' => $this->period->start_date->format('Y-m-d'),
                'amount' => '100000.00',
                'direction' => 'debit',
                'description' => "Blocked opening {$phaseLabel}",
            ])->assertStatus(422)->assertJsonPath('error', 'CLOSED_FISCAL_PERIOD');

            $this->assertThrowsClosedPeriod(
                fn () => $openingService->processToJournal($openingSource, $this->operator, $this->approver, $this->cashAccount->id),
                "{$phaseLabel}: OpeningBalanceService::processToJournal"
            );

            // 7. Receivable Subledger (Issue, Payment Allocation, Credit Balance Apply, Waiver Approve)
            $this->assertThrowsClosedPeriod(
                fn () => $invoiceService->issue($approvedInvoice->fresh(), $this->approver),
                "{$phaseLabel}: InvoiceService::issue"
            );
            $this->assertThrowsClosedPeriod(
                fn () => $allocationEngine->allocate(new AllocatePaymentDTO(
                    paymentReceiptId: $receipt->id,
                    invoiceId: $issuedInvoice->id,
                    allocationDate: $this->txDate,
                    allocationAmount: '100000.00',
                    allowPartial: true
                ), $this->approver),
                "{$phaseLabel}: PaymentAllocationEngine::allocate"
            );
            $this->assertThrowsClosedPeriod(
                fn () => $creditService->applyToInvoice(new ApplyCreditBalanceDTO(
                    creditBalanceId: $creditBalance->id,
                    invoiceId: $issuedInvoice->id,
                    amount: '50000.00',
                    applicationDate: $this->txDate
                ), $this->approver),
                "{$phaseLabel}: CreditBalanceService::applyToInvoice"
            );
            $this->assertThrowsClosedPeriod(
                fn () => $waiverService->approve($waiver->id, $this->approver, $this->txDate),
                "{$phaseLabel}: ReceivableWaiverService::approve"
            );

            // 8. Fund Subledger (Allocation, Commitment, Realization, Return)
            $this->assertThrowsClosedPeriod(
                fn () => $fundAllocService->createDraft([
                    'organization_id' => $this->org->id,
                    'fund_id' => $fund->id,
                    'allocation_date' => $this->txDate,
                    'source_type' => FundAllocation::SOURCE_CASH_RECEIPT,
                    'bank_account_id' => $this->bank1->id,
                    'allocated_amount' => '50000.00',
                    'description' => 'Blocked alloc',
                ], $this->operator),
                "{$phaseLabel}: FundAllocationService::createDraft"
            );
            $this->assertThrowsClosedPeriod(
                fn () => $fundAllocService->approveAndPost($pendingAlloc->id, $this->approver),
                "{$phaseLabel}: FundAllocationService::approveAndPost"
            );
            $this->assertThrowsClosedPeriod(
                fn () => $fundCommitService->approve($pendingCommitment->id, $this->approver),
                "{$phaseLabel}: FundCommitmentService::approve"
            );
            $this->assertThrowsClosedPeriod(
                fn () => $fundRealizeService->approveAndPost($pendingRealization->id, $this->approver),
                "{$phaseLabel}: FundRealizationService::approveAndPost"
            );
            $this->assertThrowsClosedPeriod(
                fn () => $fundReturnService->approveAndPost($pendingReturn->id, $this->approver),
                "{$phaseLabel}: FundReturnService::approveAndPost"
            );
            $this->assertThrowsClosedPeriod(
                fn () => $fundReturnService->createDraft([
                    'organization_id' => $this->org->id,
                    'fund_realization_id' => $postedRealization->id,
                    'return_date' => $this->txDate,
                    'bank_account_id' => $this->bank1->id,
                    'amount' => '10000.00',
                    'reason' => 'Blocked LPJ return draft',
                ], $this->operator),
                "{$phaseLabel}: FundReturnService::createDraft"
            );

            // 9. Reconciliation Adjustment Journal Posting
            if ($recon->fresh()->status !== 'cancelled') {
                $this->assertThrowsClosedPeriod(
                    fn () => $reconExceptionService->postAdjustmentJournal($recon->id, $reconException->id, $this->approver, [
                        'entry_date' => $this->txDate,
                        'counter_account_id' => $this->expenseAccount->id,
                    ]),
                    "{$phaseLabel}: ReconciliationExceptionService::postAdjustmentJournal"
                );
            }

            // Extra check: Fund commitment draft creation also blocked
            $this->assertThrowsClosedPeriod(
                fn () => $fundCommitService->createDraft([
                    'organization_id' => $this->org->id,
                    'fund_allocation_id' => $activeAlloc->id,
                    'commitment_date' => $this->txDate,
                    'committed_amount' => '10000.00',
                    'description' => 'Blocked commit draft',
                ], $this->operator),
                "{$phaseLabel}: FundCommitmentService::createDraft"
            );
        };

        $runAllLockAssertions('SOFT_CLOSE');
        $this->assertSame(
            $journalCountBeforeLock,
            JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count(),
            'Zero new journals may be created while period is SOFT_CLOSE.'
        );

        // =====================================================================
        // STEP 3: Close period cleanly -> Verify ALL paths blocked in CLOSED
        // =====================================================================
        $reconSessionService->cancel($recon->id, $this->approver, 'Cancel draft recon before clean close');
        $periodService->closePeriod($this->period, $this->approver);
        $this->period->refresh();
        $this->assertSame(FiscalPeriod::STATUS_CLOSED, $this->period->status);
        $this->assertTrue((bool) $btManual->fresh()->is_period_locked);

        $runAllLockAssertions('CLOSED');

        // Also verify creating a new bank reconciliation session on CLOSED period is blocked
        $this->assertThrowsClosedPeriod(
            fn () => $reconSessionService->create([
                'bank_account_id' => $this->bank2->id,
                'fiscal_period_id' => $this->period->id,
                'reconciliation_date' => $this->period->end_date->format('Y-m-d'),
                'statement_opening_balance' => '0.00',
                'bank_balance' => '0.00',
            ], $this->reconciler),
            'CLOSED: ReconciliationSessionService::create'
        );

        $this->assertSame(
            $journalCountBeforeLock,
            JournalEntry::withoutGlobalScopes()->where('organization_id', $this->org->id)->count(),
            'Zero new journals may be created while period is CLOSED.'
        );
    }

    public function test_sec_p14_11_period_close_gates_and_reopen_audit_lifecycle(): void
    {
        $postingService = app(JournalPostingService::class);
        $reconSessionService = app(ReconciliationSessionService::class);

        // Create a BT in the period so we can verify is_period_locked propagation on close & reopen
        $bt = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'transaction_number' => 'BT-P143-LOCK-TEST',
            'transaction_date' => $this->txDate,
            'direction' => 'IN',
            'amount' => '100000.00',
            'transaction_type' => 'DIRECT_INCOME',
            'target_account_id' => $this->revenueAccount->id,
            'classification_status' => ClassificationStatus::REVIEWED,
            'status' => 'classified',
            'description' => 'Lock propagation test',
        ]);

        // -----------------------------------------------------------------
        // Gate 1: Receivable (1210) Subledger-to-GL Discrepancy blocks close
        // -----------------------------------------------------------------
        $arImbalanceDraft = $postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->txDate,
            'description' => 'Unbacked GL 1210 debit',
            'lines' => [
                ['account_id' => $this->receivableGl->id, 'debit' => '50000.00', 'credit' => '0.00'],
                ['account_id' => $this->revenueAccount->id, 'debit' => '0.00', 'credit' => '50000.00'],
            ],
        ], $this->operator);
        $arImbalancePosted = $postingService->post($arImbalanceDraft, $this->approver);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/fiscal-periods/'.$this->period->id.'/close')
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'SUBLEDGER_GL_DISCREPANCY');

        $this->assertSame(FiscalPeriod::STATUS_OPEN, $this->period->fresh()->status);
        $this->assertTrue(
            AuditLog::where('organization_id', $this->org->id)
                ->where('action', 'PERIOD_CLOSE_BLOCKED_SUBLEDGER_DISCREPANCY')
                ->exists()
        );

        // Reverse AR imbalance to restore 1210 tie-out
        $postingService->reverse($arImbalancePosted, $this->approver, $this->txDate, 'Restore 1210 tie-out');

        // -----------------------------------------------------------------
        // Gate 3: Incomplete Bank Reconciliation blocks close
        // -----------------------------------------------------------------
        $recon = $reconSessionService->create([
            'bank_account_id' => $this->bank1->id,
            'fiscal_period_id' => $this->period->id,
            'reconciliation_date' => $this->period->end_date->format('Y-m-d'),
            'statement_opening_balance' => '0.00',
            'bank_balance' => '0.00',
        ], $this->reconciler);

        $this->postJson('/api/v1/fiscal-periods/'.$this->period->id.'/close')
            ->assertStatus(422)
            ->assertJsonPath('error', 'BANK_RECONCILIATION_PERIOD_CLOSE_BLOCKED');

        $this->assertSame(FiscalPeriod::STATUS_OPEN, $this->period->fresh()->status);
        $this->assertTrue(
            AuditLog::where('organization_id', $this->org->id)
                ->where('action', 'PERIOD_CLOSE_BLOCKED_BANK_RECONCILIATION')
                ->exists()
        );

        // Finalize Bank Reconciliation (Maker -> Checker, difference = 0.00)
        $reconSessionService->submit($recon->id, $this->reconciler);
        $reconSessionService->approveAndFinalize($recon->id, $this->approver);

        // -----------------------------------------------------------------
        // Gate Clear -> Period Close Succeeds & Locks BusinessTransactions
        // -----------------------------------------------------------------
        $this->postJson('/api/v1/fiscal-periods/'.$this->period->id.'/close')
            ->assertStatus(200)
            ->assertJsonPath('data.status', FiscalPeriod::STATUS_CLOSED);

        $this->assertTrue((bool) $bt->fresh()->is_period_locked);
        $this->assertTrue(
            AuditLog::where('organization_id', $this->org->id)
                ->where('action', 'PERIOD_CLOSED')
                ->where('model_id', $this->period->id)
                ->exists()
        );

        // -----------------------------------------------------------------
        // Reopen RBAC, Audit Reason Validation, & Re-Enable Posting
        // -----------------------------------------------------------------
        Sanctum::actingAs($this->operator);
        $this->postJson('/api/v1/fiscal-periods/'.$this->period->id.'/reopen', [
            'reason' => 'Operator tidak berwenang membuka periode',
        ])->assertStatus(403);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/fiscal-periods/'.$this->period->id.'/reopen', [
            'reason' => 'ok',
        ])->assertStatus(422);

        $auditReason = 'Pembukaan kembali untuk jurnal penyesuaian hasil audit internal.';
        $this->postJson('/api/v1/fiscal-periods/'.$this->period->id.'/reopen', [
            'reason' => $auditReason,
        ])->assertStatus(200)->assertJsonPath('data.status', FiscalPeriod::STATUS_OPEN);

        $reopenedPeriod = $this->period->fresh();
        $this->assertNull($reopenedPeriod->closed_at);
        $this->assertNull($reopenedPeriod->closed_by);
        $this->assertFalse((bool) $bt->fresh()->is_period_locked);

        $reopenAudit = DB::table('audit_logs')
            ->where('organization_id', $this->org->id)
            ->where('action', 'PERIOD_REOPENED')
            ->where('model_id', $this->period->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($reopenAudit);
        $this->assertSame($auditReason, $reopenAudit->notes);

        // Posting succeeds again after reopen
        Sanctum::actingAs($this->operator);
        $created = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $this->txDate,
            'description' => 'Jurnal pasca reopen P14.3',
            'lines' => [
                ['account_id' => $this->cashAccount->id, 'debit' => '25000.00', 'credit' => '0.00'],
                ['account_id' => $this->revenueAccount->id, 'debit' => '0.00', 'credit' => '25000.00'],
            ],
        ])->assertStatus(201);

        $newJournalId = (int) $created->json('data.id');
        Sanctum::actingAs($this->approver);
        $this->postJson('/api/v1/journal-entries/'.$newJournalId.'/post')
            ->assertStatus(200)
            ->assertJsonPath('data.status', JournalEntry::STATUS_POSTED);
    }

    public function test_sec_p14_11b_fund_subledger_discrepancy_blocks_period_close(): void
    {
        $postingService = app(JournalPostingService::class);
        $fundService = app(FundService::class);

        $gateFund = $fundService->createFund([
            'organization_id' => $this->org->id,
            'code' => 'FND-GATE-P143',
            'name' => 'Fund Close Gate Test',
            'fund_type' => Fund::TYPE_RESTRICTED,
            'account_id' => $this->fundControlGl->id,
        ], $this->admin);

        // Unbacked GL posting hitting 2110 without Fund Subledger entry
        $fundImbalanceDraft = $postingService->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => $this->txDate,
            'description' => 'Unbacked GL 2110 credit',
            'lines' => [
                ['account_id' => $this->cashAccount->id, 'debit' => '75000.00', 'credit' => '0.00'],
                ['account_id' => $this->fundControlGl->id, 'debit' => '0.00', 'credit' => '75000.00', 'fund_id' => $gateFund->id],
            ],
        ], $this->operator);
        $postingService->post($fundImbalanceDraft, $this->approver);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/fiscal-periods/'.$this->period->id.'/close')
            ->assertStatus(422)
            ->assertJsonPath('error', 'FUND_GL_DISCREPANCY');

        $this->assertSame(FiscalPeriod::STATUS_OPEN, $this->period->fresh()->status);
        $this->assertTrue(
            AuditLog::where('organization_id', $this->org->id)
                ->where('action', 'PERIOD_CLOSE_BLOCKED_FUND_DISCREPANCY')
                ->exists()
        );
    }
}
