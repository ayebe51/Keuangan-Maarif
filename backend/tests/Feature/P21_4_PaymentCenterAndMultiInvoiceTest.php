<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Counterparty\Models\CounterpartyAlias;
use App\Domain\Fund\Enums\AllocationModel;
use App\Domain\Fund\Models\AllocationEntitlement;
use App\Domain\Fund\Models\AllocationPolicyRule;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Services\AllocationCalculationService;
use App\Domain\Fund\Services\AllocationPolicyService;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\CreditBalanceStatus;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentMethod;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

/**
 * Comprehensive P21.4 Feature & Acceptance Test Suite (SQLite).
 *
 * Covers:
 * - P0-04: GET /api/v1/receivables?open_only=true (issued + partially_paid), counterparty search, unlinked bank picker
 * - DEC-P214-02: Hard backend block on unverified bank transfers, linkBankTransaction(), Cash 1110 enforcement
 * - DEC-P214-03: Atomic PaymentAllocationEngine::allocateMulti() across heterogeneous BillingTypes, rollback,
 *                same-madrasah invariant, batch idempotency (200 replay / 409 conflict), remaining_action exclusivity,
 *                Maker-Checker DEC-002 (zero SuperAdmin bypass), RBAC, Period Lock, P21.3 Full-Settlement Gate tie-in.
 */
class P21_4_PaymentCenterAndMultiInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $operator;

    private User $approver;

    private User $approver2;

    private User $superAdmin;

    private User $viewer;

    private Account $acc1110;

    private Account $acc1130;

    private Account $acc1210;

    private Account $acc2110;

    private Account $acc2200;

    private Account $acc3100;

    private Account $acc4110;

    private BankAccount $bankGiro;

    private BankAccount $cashAccount;

    private Counterparty $schoolA;

    private Counterparty $schoolB;

    private BillingType $btModulMi;

    private BillingType $btLks;

    private BillingType $btSkGuru;

    private FiscalPeriod $periodJul;

    private InvoiceService $invoiceService;

    private PaymentReceiptService $receiptService;

    private SubledgerGlReconciliationService $reconciliationService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed([
            RbacSeeder::class,
            OrganizationSeeder::class,
            CoaSeeder::class,
        ]);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::create([
            'name' => 'Org B Isolation P214',
            'code' => 'ORG-B-P214',
            'is_active' => true,
        ]);
        (new CoaSeeder)->seedCoaForOrganization($this->orgB);

        $this->operator = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->operator->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));

        $this->approver = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->approver->assignRole(Role::findByName(Role::APPROVER, 'sanctum'));

        $this->approver2 = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->approver2->assignRole(Role::findByName(Role::APPROVER, 'sanctum'));

        $this->superAdmin = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->superAdmin->assignRole(Role::findByName(Role::SUPER_ADMIN, 'sanctum'));

        $this->viewer = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->viewer->assignRole(Role::findByName(Role::REPORT_VIEWER, 'sanctum'));

        $this->acc1110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1110')->firstOrFail();
        $this->acc1130 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1130')->firstOrFail();
        $this->acc1210 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2110')->firstOrFail();
        $this->acc2200 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '2200')->firstOrFail();
        $this->acc3100 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '3100')->firstOrFail();
        $this->acc4110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4110')->firstOrFail();

        $this->bankGiro = BankAccount::withoutGlobalScopes()->updateOrCreate(
            ['organization_id' => $this->orgA->id, 'account_number' => '010601002332304'],
            [
                'bank_name' => 'BRI',
                'account_name' => 'BRI Giro 304 Operasional',
                'type' => BankAccount::TYPE_GIRO,
                'account_id' => $this->acc1130->id,
                'is_active' => true,
            ]
        );

        $this->cashAccount = BankAccount::withoutGlobalScopes()->updateOrCreate(
            ['organization_id' => $this->orgA->id, 'account_number' => 'KAS-1110-P214'],
            [
                'bank_name' => 'Kas Tunai',
                'account_name' => 'Kas Tunai Kantor PCNU',
                'type' => BankAccount::TYPE_CASH,
                'account_id' => $this->acc1110->id,
                'is_active' => true,
            ]
        );

        $this->schoolA = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'MI-KRY-01',
            'name' => 'MI Ma\'arif 01 Kroya',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);
        CounterpartyAlias::create([
            'organization_id' => $this->orgA->id,
            'counterparty_id' => $this->schoolA->id,
            'alias_name' => 'MI MAARIF KROYA TIMUR',
            'source' => 'manual',
        ]);
        SchoolProfile::create([
            'organization_id' => $this->orgA->id,
            'counterparty_id' => $this->schoolA->id,
            'school_level' => 'MI',
            'district_name' => 'Kecamatan Kroya',
            'affiliation_status' => 'murni',
            'briva_number' => '168100469100101',
            'is_active' => true,
        ]);

        $this->schoolB = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'MTS-SDR-02',
            'name' => 'MTs Ma\'arif 02 Sidareja',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->periodJul = FiscalPeriod::withoutGlobalScopes()->updateOrCreate(
            ['organization_id' => $this->orgA->id, 'code' => '2026-07'],
            [
                'name' => 'Juli 2026',
                'period_type' => 'monthly',
                'start_date' => '2026-07-01',
                'end_date' => '2026-07-31',
                'status' => FiscalPeriod::STATUS_OPEN,
            ]
        );

        $this->btModulMi = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'MODUL_MI',
            'name' => 'Modul MI Semester 1',
            'category' => BillingCategory::INCIDENTAL->value,
            'billing_cycle' => BillingCycle::SEMESTER->value,
            'target_account_id' => $this->acc4110->id,
            'receivable_account_id' => $this->acc1210->id,
            'is_active' => true,
            'created_by' => $this->operator->id,
        ]);

        $this->btLks = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'LKS_MI',
            'name' => 'LKS Madrasah',
            'category' => BillingCategory::INCIDENTAL->value,
            'billing_cycle' => BillingCycle::SEMESTER->value,
            'target_account_id' => $this->acc4110->id,
            'receivable_account_id' => $this->acc1210->id,
            'is_active' => true,
            'created_by' => $this->operator->id,
        ]);

        $this->btSkGuru = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'SK_GURU',
            'name' => 'SK Pengangkatan Guru',
            'category' => BillingCategory::MANDATORY_CONTRIBUTION->value,
            'billing_cycle' => BillingCycle::ANNUAL->value,
            'target_account_id' => $this->acc4110->id,
            'receivable_account_id' => $this->acc1210->id,
            'is_active' => true,
            'created_by' => $this->operator->id,
        ]);

        $this->invoiceService = app(InvoiceService::class);
        $this->receiptService = app(PaymentReceiptService::class);
        $this->reconciliationService = app(SubledgerGlReconciliationService::class);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function createIssuedInvoice(Counterparty $school, BillingType $bt, string $amount, string $itemName, string $dueDate = '2026-07-31'): Receivable
    {
        $draft = $this->invoiceService->createDraft(new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $school->id,
            receivableType: ReceivableType::INCIDENTAL->value,
            issueDate: '2026-07-02',
            dueDate: $dueDate,
            billingPeriod: '2026-07',
            items: [new InvoiceItemDTO($bt->id, null, $itemName, 1, $amount)],
            bankAccountId: $this->bankGiro->id
        ), $this->operator);

        $approved = $this->invoiceService->approve($this->invoiceService->submitForApproval($draft, $this->operator), $this->approver);

        return $this->invoiceService->issue($approved, $this->approver);
    }

    // =========================================================================
    // 1. P0-04: open_only=true, Counterparty Search, & Unlinked Cash-In Picker
    // =========================================================================

    public function test_open_only_filter_includes_issued_and_partially_paid_and_excludes_non_open(): void
    {
        $invIssued = $this->createIssuedInvoice($this->schoolA, $this->btModulMi, '2000000.00', 'Modul MI');
        $invPartial = $this->createIssuedInvoice($this->schoolA, $this->btLks, '2500000.00', 'LKS');
        $invPaid = $this->createIssuedInvoice($this->schoolA, $this->btSkGuru, '1000000.00', 'SK Guru');
        $invDraft = $this->invoiceService->createDraft(new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->schoolA->id,
            receivableType: ReceivableType::INCIDENTAL->value,
            issueDate: '2026-07-02',
            dueDate: '2026-07-31',
            billingPeriod: '2026-07',
            items: [new InvoiceItemDTO($this->btModulMi->id, null, 'Draft Invoice', 1, '500000.00')],
            bankAccountId: $this->bankGiro->id
        ), $this->operator);

        // Settle invPaid fully and invPartial partially via verified transfer
        $rcp = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiro->id,
            '2000000.00',
            '2026-07-10',
            $this->operator,
            $this->schoolA->id
        );

        Sanctum::actingAs($this->approver);
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $rcp->id,
            'allocations' => [
                ['receivable_id' => $invPaid->id, 'amount' => '1000000.00'],
                ['receivable_id' => $invPartial->id, 'amount' => '1000000.00'],
            ],
            'allocation_date' => '2026-07-10',
        ])->assertStatus(201);

        // open_only=true returns issued + partially_paid, excludes paid & draft
        $openRes = $this->getJson("/api/v1/receivables?open_only=true&counterparty_id={$this->schoolA->id}");
        $openRes->assertStatus(200);
        $ids = collect($openRes->json('data'))->pluck('id')->all();
        $this->assertContains($invIssued->id, $ids);
        $this->assertContains($invPartial->id, $ids);
        $this->assertNotContains($invPaid->id, $ids);
        $this->assertNotContains($invDraft->id, $ids);

        // Backward-compatible legacy status filter still works
        $issuedOnlyRes = $this->getJson("/api/v1/receivables?status=issued&counterparty_id={$this->schoolA->id}");
        $issuedOnlyRes->assertStatus(200);
        $this->assertSame([$invIssued->id], collect($issuedOnlyRes->json('data'))->pluck('id')->all());

        // Counterparty search matches code, alias, district, and BRIVA number
        foreach (['MI-KRY-01', 'KROYA TIMUR', 'Kecamatan Kroya', '168100469100101'] as $query) {
            $cpRes = $this->getJson('/api/v1/counterparties?role=school&q='.urlencode($query));
            $cpRes->assertStatus(200);
            $cpIds = collect($cpRes->json('data'))->pluck('id')->all();
            $this->assertContains($this->schoolA->id, $cpIds, "Counterparty search failed for query '{$query}'");
        }

        // Unlinked Cash-In BankTransaction picker excludes linked & OUT transactions and allows operator
        $unlinkedIn = VerifiedBankReceiptHelper::createVerifiedBankTx($this->orgA->id, $this->bankGiro->id, '750000.00', '2026-07-12', $this->schoolA->id);
        $cashOut = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankGiro->id,
            'transaction_date' => '2026-07-12',
            'direction' => BankTransactionDirection::OUT,
            'amount' => '300000.00',
            'fingerprint' => 'p214-out-1',
            'status' => BankTransactionStatus::UNMATCHED,
            'description' => 'Biaya cetak keluar',
        ]);

        Sanctum::actingAs($this->operator);
        $btRes = $this->getJson('/api/v1/bank-transactions?direction=IN&unlinked_receipt=true');
        $btRes->assertStatus(200);
        $btIds = collect($btRes->json('data'))->pluck('id')->all();
        $this->assertContains($unlinkedIn->id, $btIds);
        $this->assertNotContains($rcp->bank_transaction_id, $btIds);
        $this->assertNotContains($cashOut->id, $btIds);
    }

    // =========================================================================
    // 2. OPERATIONAL UAT: Rp 5.000.000 Multi-Invoice (Modul + LKS + SK Guru)
    //    + P21.3 Full-Settlement Gate + Follow-up Settlement of partially_paid
    // =========================================================================

    public function test_operational_uat_5m_multi_invoice_across_three_billing_types_with_full_settlement_gate(): void
    {
        // Setup Allocation Policy + Fund Allocation to prove P21.3 Full-Settlement Gate integration
        $posting = app(JournalPostingService::class);
        $ob = $posting->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-07-01',
            'entry_type' => JournalEntry::TYPE_OPENING_BALANCE,
            'reference' => 'OB-P214-UAT',
            'description' => 'Saldo Awal Giro 304',
            'lines' => [
                ['account_id' => $this->acc1130->id, 'debit' => '20000000.00', 'credit' => '0.00', 'bank_account_id' => $this->bankGiro->id],
                ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => '20000000.00'],
            ],
        ], $this->operator);
        $posting->post($ob, $this->approver);

        $fund = Fund::create([
            'organization_id' => $this->orgA->id,
            'code' => 'FND-P214-MOD',
            'name' => 'Dana Modul P214',
            'fund_type' => 'restricted',
            'account_id' => $this->acc2110->id,
            'is_active' => true,
        ]);
        $fundAllocSvc = app(FundAllocationService::class);
        $fa = $fundAllocSvc->createDraft([
            'organization_id' => $this->orgA->id,
            'fund_id' => $fund->id,
            'allocation_date' => '2026-07-01',
            'source_type' => 'opening_balance',
            'source_account_id' => $this->acc3100->id,
            'allocated_amount' => '10000000.00',
            'description' => 'Dana P214',
        ], $this->operator);
        $fundAllocSvc->submit($fa->id, $this->operator);
        $fundAlloc = $fundAllocSvc->approveAndPost($fa->id, $this->approver);

        $invModul = $this->createIssuedInvoice($this->schoolA, $this->btModulMi, '2000000.00', 'Modul MI Sem 1');
        $invLks = $this->createIssuedInvoice($this->schoolA, $this->btLks, '2500000.00', 'LKS MI Sem 1');
        $invSk = $this->createIssuedInvoice($this->schoolA, $this->btSkGuru, '2000000.00', 'SK Guru 2026');

        // Accrue gated internal entitlements on Modul MI & SK Guru
        $policySvc = app(AllocationPolicyService::class);
        $policy = $policySvc->createDraft([
            'organization_id' => $this->orgA->id,
            'policy_code' => 'POL-P214-GATE',
            'name' => 'Policy Gate P214',
            'academic_year' => '2026/2027',
            'effective_from' => '2026-07-01',
            'source_type' => 'MODUL_MI',
            'allocation_model' => AllocationModel::GROSS_REVENUE_PERCENT->value,
            'requires_full_settlement' => true,
            'allow_supplier_advance' => false,
            'rules' => [[
                'layer_level' => 1,
                'recipient_code' => 'KAMAD',
                'recipient_name' => 'Kepala Madrasah',
                'is_supplier_advance_eligible' => false,
                'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE,
                'rate_value' => '10.0000',
                'target_fund_id' => $fund->id,
                'target_account_id' => $this->acc2110->id,
            ]],
        ], $this->operator);
        $policySvc->submit($policy->id, $this->operator);
        $policySvc->approve($policy->id, $this->approver);

        $calcSvc = app(AllocationCalculationService::class);
        $approvedPolicy = $policy->fresh();
        $entModul = $calcSvc->accrueEntitlements($approvedPolicy, ['gross_revenue' => '2000000.00'], $invModul->id, $fundAlloc->id, $this->schoolA->id, 'p214-ent-modul')[0];
        $entSk = $calcSvc->accrueEntitlements($approvedPolicy, ['gross_revenue' => '2000000.00'], $invSk->id, $fundAlloc->id, $this->schoolA->id, 'p214-ent-sk')[0];
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $entModul->settlement_gate_status);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $entSk->settlement_gate_status);

        // Verified BankTransaction Cash-In Rp 5.000.000 -> PaymentReceipt via API
        $bankTx = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgA->id,
            $this->bankGiro->id,
            '5000000.00',
            '2026-07-15',
            $this->schoolA->id,
            'TRF MI MAARIF 01 KROYA MODUL LKS SK',
            'MI Ma\'arif 01 Kroya',
            'BRI-20260715-001'
        );

        Sanctum::actingAs($this->operator);
        $rcpRes = $this->postJson('/api/v1/payment-receipts', [
            'bank_transaction_id' => $bankTx->id,
            'counterparty_id' => $this->schoolA->id,
        ])->assertStatus(201);
        $receiptId = (int) $rcpRes->json('data.id');

        // Checker posts atomic multi-invoice allocation: 2M + 2.5M + 500k = 5M
        Sanctum::actingAs($this->approver);
        $multiRes = $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $receiptId,
            'allocation_date' => '2026-07-15',
            'remaining_action' => 'keep_unallocated',
            'notes' => 'Alokasi operasional Rp 5 juta',
            'allocations' => [
                ['receivable_id' => $invModul->id, 'amount' => '2000000.00'],
                ['receivable_id' => $invLks->id, 'amount' => '2500000.00'],
                ['receivable_id' => $invSk->id, 'amount' => '500000.00'],
            ],
        ], ['Idempotency-Key' => 'uat-5m-batch-01']);

        $multiRes->assertStatus(201)
            ->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.allocated_count', 3)
            ->assertJsonPath('data.total_allocated_amount', '5000000.00')
            ->assertJsonPath('data.remaining_unallocated_amount', '0.00')
            ->assertJsonPath('data.parked_credit_amount', '0.00');

        // Verify exact invoice states
        $invModul->refresh();
        $invLks->refresh();
        $invSk->refresh();
        $this->assertSame(InvoiceStatus::PAID, $invModul->status);
        $this->assertSame('0.00', (string) $invModul->outstanding_amount);
        $this->assertSame(InvoiceStatus::PAID, $invLks->status);
        $this->assertSame('0.00', (string) $invLks->outstanding_amount);
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID, $invSk->status);
        $this->assertSame('500000.00', (string) $invSk->paid_amount);
        $this->assertSame('1500000.00', (string) $invSk->outstanding_amount);

        // Verify P21.3 Full-Settlement Gate: Modul MI unlocked (ELIGIBLE), SK Guru STILL locked (WAITING_SETTLEMENT)!
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $entModul->fresh()->settlement_gate_status);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $entSk->fresh()->settlement_gate_status);

        // Verify journal_entry_sources linkage & GL 1210 exact 0.00 tie-out
        $allocIds = collect($multiRes->json('data.allocations'))->pluck('id')->all();
        $this->assertCount(3, $allocIds);
        $sourceCount = JournalEntrySource::withoutGlobalScopes()
            ->where('organization_id', $this->orgA->id)
            ->where('source_type', 'receivable_allocation')
            ->whereIn('source_id', $allocIds)
            ->count();
        $this->assertSame(3, $sourceCount);

        $recon = $this->reconciliationService->reconcile($this->orgA->id);
        $this->assertSame('BALANCED', $recon['reconciliation_status']);
        $this->assertSame('1500000.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertSame('1500000.00', $recon['receivable_reconciliation']['subledger_outstanding_total']);
        $this->assertSame('0.00', $recon['receivable_reconciliation']['discrepancy']);

        // Follow-up settlement on partially_paid SK Guru (Rp 1.500.000) -> PAID & gate unlocks!
        $rcp2 = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiro->id,
            '1500000.00',
            '2026-07-18',
            $this->operator,
            $this->schoolA->id
        );
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $rcp2->id,
            'allocation_date' => '2026-07-18',
            'allocations' => [
                ['receivable_id' => $invSk->id, 'amount' => '1500000.00'],
            ],
        ], ['Idempotency-Key' => 'uat-sk-final-02'])->assertStatus(201);

        $this->assertSame(InvoiceStatus::PAID, $invSk->fresh()->status);
        $this->assertSame('0.00', (string) $invSk->fresh()->outstanding_amount);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $entSk->fresh()->settlement_gate_status);
    }

    // =========================================================================
    // 3. ATOMIC ALL-OR-NOTHING ROLLBACK, SAME-MADRASAH & BATCH IDEMPOTENCY
    // =========================================================================

    public function test_allocate_multi_rolls_back_atomically_on_any_invalid_line_and_blocks_cross_madrasah(): void
    {
        $inv1 = $this->createIssuedInvoice($this->schoolA, $this->btModulMi, '1000000.00', 'Modul 1');
        $inv2 = $this->createIssuedInvoice($this->schoolA, $this->btLks, '1000000.00', 'LKS 2');
        $invOtherSchool = $this->createIssuedInvoice($this->schoolB, $this->btModulMi, '1000000.00', 'Modul B');

        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiro->id,
            '2500000.00',
            '2026-07-15',
            $this->operator,
            $this->schoolA->id
        );

        $journalCountBefore = JournalEntry::count();
        Sanctum::actingAs($this->approver);

        // Case A: Line 2 exceeds invoice outstanding (1.5M > 1M) -> full rollback, 422
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $receipt->id,
            'allocations' => [
                ['receivable_id' => $inv1->id, 'amount' => '1000000.00'],
                ['receivable_id' => $inv2->id, 'amount' => '1500000.00'],
            ],
        ])->assertStatus(422);

        $this->assertSame(0, ReceivableAllocation::count());
        $this->assertSame($journalCountBefore, JournalEntry::count());
        $this->assertSame('1000000.00', (string) $inv1->fresh()->outstanding_amount);
        $this->assertSame('2500000.00', (string) $receipt->fresh()->unallocated_amount);

        // Case B: Cross-madrasah mixing (School A receipt + School B invoice) -> 422 (RSK-06)
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $receipt->id,
            'allocations' => [
                ['receivable_id' => $inv1->id, 'amount' => '1000000.00'],
                ['receivable_id' => $invOtherSchool->id, 'amount' => '1000000.00'],
            ],
        ])->assertStatus(422);

        $this->assertSame(0, ReceivableAllocation::count());
        $this->assertSame('2500000.00', (string) $receipt->fresh()->unallocated_amount);

        // Case C: Duplicate receivable_id inside same batch -> 422
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $receipt->id,
            'allocations' => [
                ['receivable_id' => $inv1->id, 'amount' => '500000.00'],
                ['receivable_id' => $inv1->id, 'amount' => '500000.00'],
            ],
        ])->assertStatus(422);

        // Case D: Total allocation exceeds receipt available balance -> 422
        $invBig = $this->createIssuedInvoice($this->schoolA, $this->btSkGuru, '3000000.00', 'Big Invoice');
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $receipt->id,
            'allocations' => [
                ['receivable_id' => $invBig->id, 'amount' => '2600000.00'],
            ],
        ])->assertStatus(422);

        $this->assertSame(0, ReceivableAllocation::count());
    }

    public function test_batch_idempotency_replays_200_on_identical_payload_and_returns_409_on_conflict(): void
    {
        $inv1 = $this->createIssuedInvoice($this->schoolA, $this->btModulMi, '1000000.00', 'Modul 1');
        $inv2 = $this->createIssuedInvoice($this->schoolA, $this->btLks, '1000000.00', 'LKS 2');

        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiro->id,
            '2000000.00',
            '2026-07-15',
            $this->operator,
            $this->schoolA->id
        );

        Sanctum::actingAs($this->approver);

        $payload = [
            'payment_receipt_id' => $receipt->id,
            'allocation_date' => '2026-07-15',
            'remaining_action' => 'keep_unallocated',
            'allocations' => [
                ['receivable_id' => $inv1->id, 'amount' => '1000000.00'],
                ['receivable_id' => $inv2->id, 'amount' => '500000.00'],
            ],
        ];

        $first = $this->postJson('/api/v1/receivable-allocations/multi', $payload, [
            'Idempotency-Key' => 'batch-idem-001',
        ])->assertStatus(201);

        $firstAllocIds = collect($first->json('data.allocations'))->pluck('id')->all();
        $journalCountAfterFirst = JournalEntry::count();

        // Identical replay (even with allocations reversed in JSON order) -> 200 replay, ZERO new journals!
        $replayPayload = $payload;
        $replayPayload['allocations'] = array_reverse($payload['allocations']);

        $replay = $this->postJson('/api/v1/receivable-allocations/multi', $replayPayload, [
            'Idempotency-Key' => 'batch-idem-001',
        ])->assertStatus(200)
            ->assertJsonPath('data.replayed', true);

        $this->assertSame($firstAllocIds, collect($replay->json('data.allocations'))->pluck('id')->all());
        $this->assertSame($journalCountAfterFirst, JournalEntry::count());

        // Same key with DIFFERENT amount -> 409 IDEMPOTENCY_CONFLICT!
        $conflictPayload = $payload;
        $conflictPayload['allocations'][1]['amount'] = '750000.00';

        $this->postJson('/api/v1/receivable-allocations/multi', $conflictPayload, [
            'Idempotency-Key' => 'batch-idem-001',
        ])->assertStatus(409)
            ->assertJsonPath('error', 'IDEMPOTENCY_CONFLICT');

        // Same key with DIFFERENT receipt -> 409 IDEMPOTENCY_CONFLICT!
        $receipt2 = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiro->id,
            '500000.00',
            '2026-07-16',
            $this->operator,
            $this->schoolA->id
        );
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $receipt2->id,
            'allocation_date' => '2026-07-16',
            'allocations' => [
                ['receivable_id' => $inv2->id, 'amount' => '500000.00'],
            ],
        ], ['Idempotency-Key' => 'batch-idem-001'])->assertStatus(409)
            ->assertJsonPath('error', 'IDEMPOTENCY_CONFLICT');
    }

    // =========================================================================
    // 4. REMAINING AMOUNT EXCLUSIVITY: keep_unallocated vs park_as_credit
    // =========================================================================

    public function test_remaining_action_exclusivity_keep_unallocated_vs_park_as_credit(): void
    {
        $inv1 = $this->createIssuedInvoice($this->schoolA, $this->btModulMi, '2800000.00', 'Modul A');
        $inv2 = $this->createIssuedInvoice($this->schoolA, $this->btLks, '2000000.00', 'LKS A');
        $inv3 = $this->createIssuedInvoice($this->schoolA, $this->btSkGuru, '1000000.00', 'SK Guru A');

        // Mode A: keep_unallocated (Rp 5.000.000 -> allocate Rp 4.800.000 -> Rp 200.000 stays on receipt, 0 credit)
        $rKeep = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiro->id,
            '5000000.00',
            '2026-07-15',
            $this->operator,
            $this->schoolA->id
        );

        Sanctum::actingAs($this->approver);
        $keepRes = $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $rKeep->id,
            'allocation_date' => '2026-07-15',
            'remaining_action' => 'keep_unallocated',
            'allocations' => [
                ['receivable_id' => $inv1->id, 'amount' => '2800000.00'],
                ['receivable_id' => $inv2->id, 'amount' => '2000000.00'],
            ],
        ], ['Idempotency-Key' => 'rem-keep-01'])->assertStatus(201);

        $keepRes->assertJsonPath('data.total_allocated_amount', '4800000.00')
            ->assertJsonPath('data.remaining_unallocated_amount', '200000.00')
            ->assertJsonPath('data.parked_credit_amount', '0.00');

        $rKeep->refresh();
        $this->assertSame(PaymentReceiptStatus::PARTIALLY_ALLOCATED, $rKeep->status);
        $this->assertSame('200000.00', (string) $rKeep->unallocated_amount);
        $this->assertSame(0, CounterpartyCreditBalance::count());

        // Mode B: park_as_credit (Rp 1.200.000 -> allocate Rp 1.000.000 -> Rp 200.000 parked into Account 2200, receipt unallocated = 0.00!)
        $rPark = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiro->id,
            '1200000.00',
            '2026-07-16',
            $this->operator,
            $this->schoolA->id
        );

        $parkRes = $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $rPark->id,
            'allocation_date' => '2026-07-16',
            'remaining_action' => 'park_as_credit',
            'allocations' => [
                ['receivable_id' => $inv3->id, 'amount' => '1000000.00'],
            ],
        ], ['Idempotency-Key' => 'rem-park-02'])->assertStatus(201);

        $parkRes->assertJsonPath('data.total_allocated_amount', '1000000.00')
            ->assertJsonPath('data.parked_credit_amount', '200000.00')
            ->assertJsonPath('data.remaining_unallocated_amount', '0.00');

        $rPark->refresh();
        $this->assertSame(PaymentReceiptStatus::ALLOCATED, $rPark->status);
        $this->assertSame('0.00', (string) $rPark->unallocated_amount);

        $credit = CounterpartyCreditBalance::firstOrFail();
        $this->assertSame('200000.00', (string) $credit->available_amount);
        $this->assertSame(CreditBalanceStatus::AVAILABLE, $credit->status);
        $this->assertNull($credit->approved_by, 'Credit parked by approver requires distinct Checker approval (DEC-002)');

        // GL 1210 & 2200 tie-out remains BALANCED
        $recon = $this->reconciliationService->reconcile($this->orgA->id);
        $this->assertSame('BALANCED', $recon['reconciliation_status']);
        $this->assertSame('200000.00', $recon['liability_2200_attribution']['general_ledger_2200_balance']);
    }

    // =========================================================================
    // 5. DEC-P214-02: UNVERIFIED TRANSFER BLOCK + linkBankTransaction + CASH 1110
    // =========================================================================

    public function test_unverified_bank_transfer_claim_blocked_until_linked_to_verified_cash_in_and_cash_1110_works(): void
    {
        $inv = $this->createIssuedInvoice($this->schoolA, $this->btModulMi, '1500000.00', 'Modul MI');

        // 1. Register unverified bank_transfer claim (no bank_transaction_id) -> REQUIRES_REVIEW
        Sanctum::actingAs($this->operator);
        $claimRes = $this->postJson('/api/v1/payment-receipts', [
            'bank_account_id' => $this->bankGiro->id,
            'receipt_date' => '2026-07-15',
            'amount' => '1500000.00',
            'counterparty_id' => $this->schoolA->id,
            'payment_method' => 'bank_transfer',
            'reference_number' => 'KLAIM-WA-001',
            'description' => 'Foto bukti transfer via WA (belum cocok mutasi bank)',
        ])->assertStatus(201)
            ->assertJsonPath('data.status', PaymentReceiptStatus::REQUIRES_REVIEW->value);
        $claimId = (int) $claimRes->json('data.id');

        // 2. Attempting allocate / allocateMulti / park_as_credit on unverified claim MUST FAIL 422!
        Sanctum::actingAs($this->approver);
        $this->postJson('/api/v1/receivable-allocations', [
            'payment_receipt_id' => $claimId,
            'invoice_id' => $inv->id,
            'allocation_date' => '2026-07-15',
        ])->assertStatus(422);

        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $claimId,
            'allocation_date' => '2026-07-15',
            'allocations' => [['receivable_id' => $inv->id, 'amount' => '1500000.00']],
        ])->assertStatus(422);

        $this->postJson("/api/v1/payment-receipts/{$claimId}/resolve-unapplied", [
            'counterparty_id' => $this->schoolA->id,
            'park_as_credit' => true,
            'resolution_date' => '2026-07-15',
        ])->assertStatus(422);

        $this->assertSame(0, ReceivableAllocation::count());
        $this->assertSame(0, CounterpartyCreditBalance::count());
        $this->assertSame(InvoiceStatus::ISSUED, $inv->fresh()->status);

        // 3. Linking a Cash-OUT BankTransaction is rejected 422
        $outTx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankGiro->id,
            'transaction_date' => '2026-07-15',
            'direction' => BankTransactionDirection::OUT,
            'amount' => '1500000.00',
            'fingerprint' => 'p214-link-out',
            'status' => BankTransactionStatus::UNMATCHED,
        ]);
        Sanctum::actingAs($this->operator);
        $this->postJson("/api/v1/payment-receipts/{$claimId}/link-bank-transaction", [
            'bank_transaction_id' => $outTx->id,
        ])->assertStatus(422);

        // 4. Linking an already-used Cash-In BankTransaction is rejected 409
        $usedReceipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiro->id,
            '500000.00',
            '2026-07-14',
            $this->operator,
            $this->schoolA->id
        );
        $this->postJson("/api/v1/payment-receipts/{$claimId}/link-bank-transaction", [
            'bank_transaction_id' => $usedReceipt->bank_transaction_id,
        ])->assertStatus(409);

        // 5. Linking a valid unlinked Cash-In BankTransaction syncs authoritative amount (e.g. 1,500,000.00) & unlocks!
        $validInTx = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgA->id,
            $this->bankGiro->id,
            '1500000.00',
            '2026-07-16',
            $this->schoolA->id,
            'BRI TRANSFER MI KROYA',
            'MI Ma\'arif 01 Kroya',
            'BRI-AUTH-999'
        );
        $this->postJson("/api/v1/payment-receipts/{$claimId}/link-bank-transaction", [
            'bank_transaction_id' => $validInTx->id,
        ])->assertStatus(200)
            ->assertJsonPath('data.bank_transaction_id', $validInTx->id)
            ->assertJsonPath('data.status', PaymentReceiptStatus::IDENTIFIED->value)
            ->assertJsonPath('data.reference_number', 'BRI-AUTH-999');

        // Now Checker allocates cleanly!
        Sanctum::actingAs($this->approver);
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $claimId,
            'allocation_date' => '2026-07-16',
            'allocations' => [['receivable_id' => $inv->id, 'amount' => '1500000.00']],
        ])->assertStatus(201);
        $this->assertSame(InvoiceStatus::PAID, $inv->fresh()->status);

        // 6. Cash payment rejected on Giro account (422), accepted on TYPE_CASH Kas Tunai 1110 & posts Dr 1110 / Cr 1210
        $invCash = $this->createIssuedInvoice($this->schoolA, $this->btLks, '600000.00', 'LKS Tunai');

        Sanctum::actingAs($this->operator);
        $this->postJson('/api/v1/payment-receipts', [
            'bank_account_id' => $this->bankGiro->id,
            'receipt_date' => '2026-07-17',
            'amount' => '600000.00',
            'counterparty_id' => $this->schoolA->id,
            'payment_method' => PaymentMethod::CASH->value,
        ])->assertStatus(422);

        $cashRcpRes = $this->postJson('/api/v1/payment-receipts', [
            'bank_account_id' => $this->cashAccount->id,
            'receipt_date' => '2026-07-17',
            'amount' => '600000.00',
            'counterparty_id' => $this->schoolA->id,
            'payment_method' => PaymentMethod::CASH->value,
            'reference_number' => 'KWT-KAS-017',
        ])->assertStatus(201)
            ->assertJsonPath('data.status', PaymentReceiptStatus::IDENTIFIED->value);

        Sanctum::actingAs($this->approver);
        $cashAllocRes = $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => (int) $cashRcpRes->json('data.id'),
            'allocation_date' => '2026-07-17',
            'allocations' => [['receivable_id' => $invCash->id, 'amount' => '600000.00']],
        ])->assertStatus(201);

        $cashAllocId = (int) $cashAllocRes->json('data.allocations.0.id');
        $cashAlloc = ReceivableAllocation::with('journalEntry.lines.account')->findOrFail($cashAllocId);
        $debitLine = $cashAlloc->journalEntry->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $creditLine = $cashAlloc->journalEntry->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);
        $this->assertSame('1110', $debitLine->account->code);
        $this->assertSame('1210', $creditLine->account->code);
    }

    // =========================================================================
    // 6. MAKER-CHECKER DEC-002 (ZERO SUPERADMIN BYPASS), RBAC & PERIOD LOCK
    // =========================================================================

    public function test_allocate_multi_enforces_maker_checker_without_superadmin_bypass_rbac_and_period_lock(): void
    {
        $inv = $this->createIssuedInvoice($this->schoolA, $this->btModulMi, '1000000.00', 'Modul SoD');

        // SuperAdmin registers receipt -> SuperAdmin CANNOT self-allocate (403, DEC-002!)
        $rcpBySa = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiro->id,
            '1000000.00',
            '2026-07-15',
            $this->superAdmin,
            $this->schoolA->id
        );

        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $rcpBySa->id,
            'allocation_date' => '2026-07-15',
            'allocations' => [['receivable_id' => $inv->id, 'amount' => '1000000.00']],
        ])->assertStatus(403);

        // REPORT_VIEWER cannot call allocateMulti or linkBankTransaction (403)
        Sanctum::actingAs($this->viewer);
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $rcpBySa->id,
            'allocation_date' => '2026-07-15',
            'allocations' => [['receivable_id' => $inv->id, 'amount' => '1000000.00']],
        ])->assertStatus(403);

        $this->postJson("/api/v1/payment-receipts/{$rcpBySa->id}/link-bank-transaction", [
            'bank_transaction_id' => $rcpBySa->bank_transaction_id,
        ])->assertStatus(403);

        // Closed period returns 409 Conflict
        app(FiscalPeriodService::class)->closePeriod($this->periodJul, $this->approver);
        Sanctum::actingAs($this->approver);
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $rcpBySa->id,
            'allocation_date' => '2026-07-15',
            'allocations' => [['receivable_id' => $inv->id, 'amount' => '1000000.00']],
        ])->assertStatus(409);
    }
}
