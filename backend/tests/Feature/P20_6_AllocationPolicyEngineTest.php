<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\AllocationModel;
use App\Domain\Fund\Exceptions\AllocationFullSettlementRequiredException;
use App\Domain\Fund\Models\AllocationEntitlement;
use App\Domain\Fund\Models\AllocationPolicyRule;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Services\AllocationCalculationService;
use App\Domain\Fund\Services\AllocationPolicyService;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundRealizationService;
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
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class P20_6_AllocationPolicyEngineTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private Account $acc1130;

    private Account $acc2110;

    private Account $acc2140;

    private Account $acc2150;

    private Account $acc3100;

    private Account $acc4110;

    private BankAccount $giro304;

    private Fund $fund2216;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed([
            RbacSeeder::class,
            OrganizationSeeder::class,
            CoaSeeder::class,
            GoldenJuli2026BaselineSeeder::class,
        ]);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->approver = User::where('email', 'approver@maarif-cilacap.org')->firstOrFail();
        $this->operator->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));

        $this->acc1130 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1130')->firstOrFail();
        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2110')->firstOrFail();
        $this->acc2140 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2140')->firstOrFail();
        $this->acc2150 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2150')->firstOrFail();
        $this->acc3100 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '3100')->firstOrFail();
        $this->acc4110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '4110')->firstOrFail();

        $this->giro304 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('account_number', '010601002332304')
            ->firstOrFail();
        $this->fund2216 = Fund::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', 'FND-2216-MOD2-25')
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_all_five_allocation_models_and_period_isolation_compute_deterministically(): void
    {
        TenantContext::setTenantId($this->org->id);
        $policySvc = app(AllocationPolicyService::class);
        $calcSvc = app(AllocationCalculationService::class);

        // Model A: Variable tariff per academic year (2025/2026 vs 2026/2027 must NEVER mix!)
        $pol2526 = $policySvc->createDraft([
            'organization_id' => $this->org->id,
            'policy_code' => 'MODUL-MI-2526',
            'name' => 'Tarif Modul MI S2 2025/2026',
            'academic_year' => '2025/2026',
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-06-30',
            'source_type' => 'MODUL_MI',
            'allocation_model' => AllocationModel::PER_UNIT_TARIFF->value,
            'calculation_basis' => 'UNIT_QUANTITY',
            'rules' => [
                ['layer_level' => 1, 'grade_band' => 'I-III', 'recipient_code' => 'KAMAD', 'recipient_name' => 'Kamad MI', 'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT, 'rate_value' => '5000.0000', 'target_fund_id' => $this->fund2216->id, 'target_account_id' => $this->acc2110->id],
                ['layer_level' => 2, 'grade_band' => 'I-III', 'recipient_code' => 'SUPPLIER_CETAK', 'recipient_name' => 'Percetakan Duta Aksara', 'is_supplier_advance_eligible' => true, 'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT, 'rate_value' => '10000.0000', 'target_fund_id' => $this->fund2216->id, 'target_account_id' => $this->acc2110->id],
            ],
        ], $this->operator);
        $policySvc->submit($pol2526->id, $this->operator);
        $policySvc->approve($pol2526->id, $this->approver);

        $pol2627 = $policySvc->createDraft([
            'organization_id' => $this->org->id,
            'policy_code' => 'MODUL-MI-2627',
            'name' => 'Tarif Modul MI S1 2026/2027 (Kamad naik Rp 6.000)',
            'academic_year' => '2026/2027',
            'effective_from' => '2026-07-01',
            'effective_to' => '2026-12-31',
            'source_type' => 'MODUL_MI',
            'allocation_model' => AllocationModel::PER_UNIT_TARIFF->value,
            'calculation_basis' => 'UNIT_QUANTITY',
            'rules' => [
                ['layer_level' => 1, 'grade_band' => 'I-III', 'recipient_code' => 'KAMAD', 'recipient_name' => 'Kamad MI', 'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT, 'rate_value' => '6000.0000', 'target_fund_id' => $this->fund2216->id, 'target_account_id' => $this->acc2110->id],
            ],
        ], $this->operator);
        $policySvc->submit($pol2627->id, $this->operator);
        $policySvc->approve($pol2627->id, $this->approver);

        $resolvedMay = $policySvc->resolveEffectivePolicy($this->org->id, 'MODUL_MI', '2026-05-15');
        $resolvedJul = $policySvc->resolveEffectivePolicy($this->org->id, 'MODUL_MI', '2026-07-15');
        $this->assertSame('MODUL-MI-2526', $resolvedMay?->policy_code);
        $this->assertSame('MODUL-MI-2627', $resolvedJul?->policy_code);

        $calcA = $calcSvc->calculate($resolvedMay, ['units_count' => 100, 'grade_band' => 'I-III']);
        $this->assertSame('1500000.00', $calcA['total_allocated']); // 500k Kamad (Layer 1) + 1M Supplier (Layer 2)

        // Model B: Gross Revenue % (SK Guru 50/10/10/15/15%)
        $polB = $policySvc->createDraft([
            'organization_id' => $this->org->id,
            'policy_code' => 'SK-2026-MODEL-B',
            'name' => 'Kebijakan SK Guru 2026',
            'academic_year' => '2026/2027',
            'effective_from' => '2026-07-01',
            'source_type' => 'SK',
            'allocation_model' => AllocationModel::GROSS_REVENUE_PERCENT->value,
            'calculation_basis' => 'GROSS_REVENUE',
            'rules' => [
                ['recipient_code' => 'MAARIF', 'recipient_name' => 'Kas Ma\'arif 50%', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '50.0000', 'target_account_id' => $this->acc4110->id],
                ['recipient_code' => 'KKM', 'recipient_name' => 'MWC / KKM 10%', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '10.0000', 'target_account_id' => $this->acc2150->id],
                ['recipient_code' => 'KAMAD', 'recipient_name' => 'Kamad 15%', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '15.0000', 'target_account_id' => $this->acc2150->id],
                ['recipient_code' => 'SEKRETARIAT', 'recipient_name' => 'Sekr 10%', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '10.0000', 'target_account_id' => $this->acc2150->id],
                ['recipient_code' => 'PELAKSANA', 'recipient_name' => 'Pengurus 15%', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '15.0000', 'target_account_id' => $this->acc2150->id],
            ],
        ], $this->operator);
        $policySvc->submit($polB->id, $this->operator);
        $polB = $policySvc->approve($polB->id, $this->approver);
        $calcB = $calcSvc->calculate($polB, ['gross_revenue' => '45100000.00']);
        $this->assertSame('45100000.00', $calcB['total_allocated']);
        $this->assertSame('22550000.00', $calcB['lines'][0]['computed_amount']);

        // Model C: Sub-Allocation Internal (Bidmi 75% Pelaksana / 25% Sekr)
        $polC = $policySvc->createDraft([
            'organization_id' => $this->org->id,
            'policy_code' => 'BIDMI-75-25',
            'name' => 'Sub-Alokasi Bidang MI',
            'academic_year' => '2025/2026',
            'effective_from' => '2026-01-01',
            'source_type' => 'BIDMI_INTERNAL',
            'allocation_model' => AllocationModel::SUB_ALLOCATION_INTERNAL->value,
            'calculation_basis' => 'BASE_POOL',
            'rules' => [
                ['layer_level' => 2, 'recipient_code' => 'PELAKSANA', 'recipient_name' => 'Tim Pelaksana Bidmi', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '75.0000', 'target_account_id' => $this->acc2150->id],
                ['layer_level' => 2, 'recipient_code' => 'SEKRETARIAT', 'recipient_name' => 'Sekretariat + Cadangan', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '25.0000', 'target_account_id' => $this->acc2150->id],
            ],
        ], $this->operator);
        $policySvc->submit($polC->id, $this->operator);
        $polC = $policySvc->approve($polC->id, $this->approver);
        $calcC = $calcSvc->calculate($polC, ['pool_amount' => '16864000.00']);
        $this->assertSame('12648000.00', $calcC['lines'][0]['computed_amount']);
        $this->assertSame('4216000.00', $calcC['lines'][1]['computed_amount']);

        // Model D: Supplier Discount Cashback (30% Naskah)
        $polD = $policySvc->createDraft([
            'organization_id' => $this->org->id,
            'policy_code' => 'DISKON-NASKAH-30',
            'name' => 'Cashback Diskon Cetak 30%',
            'academic_year' => '2025/2026',
            'effective_from' => '2026-01-01',
            'source_type' => 'SUPPLIER_DISCOUNT',
            'allocation_model' => AllocationModel::SUPPLIER_DISCOUNT_CASHBACK->value,
            'calculation_basis' => 'BASE_POOL',
            'rules' => [
                ['recipient_code' => 'MAARIF', 'recipient_name' => 'Fee Lembaga', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '30.0000', 'target_account_id' => $this->acc2140->id],
            ],
        ], $this->operator);
        $policySvc->submit($polD->id, $this->operator);
        $polD = $policySvc->approve($polD->id, $this->approver);
        $calcD = $calcSvc->calculate($polD, ['pool_amount' => '10000000.00']);
        $this->assertSame('3000000.00', $calcD['lines'][0]['computed_amount']);

        // Model E: Commercial Margin (Gross - COGS - Direct Costs)
        $polE = $policySvc->createDraft([
            'organization_id' => $this->org->id,
            'policy_code' => 'BATIK-MARGIN',
            'name' => 'Bagi Hasil Margin Komersial Batik',
            'academic_year' => '2026/2027',
            'effective_from' => '2026-07-01',
            'source_type' => 'COMMERCIAL',
            'allocation_model' => AllocationModel::COMMERCIAL_MARGIN->value,
            'calculation_basis' => 'NET_PROFIT',
            'rules' => [
                ['recipient_code' => 'MAARIF', 'recipient_name' => 'Kas Ma\'arif 70% Margin', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '70.0000', 'target_account_id' => $this->acc4110->id],
                ['recipient_code' => 'PELAKSANA', 'recipient_name' => 'Pengelola 30% Margin', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '30.0000', 'target_account_id' => $this->acc2150->id],
            ],
        ], $this->operator);
        $policySvc->submit($polE->id, $this->operator);
        $polE = $policySvc->approve($polE->id, $this->approver);
        $calcE = $calcSvc->calculate($polE, [
            'gross_revenue' => '50000000.00',
            'cost_of_goods' => '35000000.00',
            'direct_costs' => '5000000.00',
        ]);
        $this->assertSame('10000000.00', $calcE['calculation_basis_amount']);
        $this->assertSame('7000000.00', $calcE['lines'][0]['computed_amount']);
        $this->assertSame('3000000.00', $calcE['lines'][1]['computed_amount']);
    }

    public function test_supplier_advance_allowed_before_lunas_while_internal_recipient_is_gated_until_receivable_paid(): void
    {
        TenantContext::setTenantId($this->org->id);

        // Seed opening cash on Giro 304 and opening allocation on FND-2216-MOD2-25
        $posting = app(JournalPostingService::class);
        $ob = $posting->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => '2026-07-01',
            'entry_type' => JournalEntry::TYPE_OPENING_BALANCE,
            'reference' => 'OB-P206',
            'description' => 'Saldo Awal Giro 304 P20.6',
            'lines' => [
                ['account_id' => $this->acc1130->id, 'debit' => '50000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
                ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => '50000000.00'],
            ],
        ], $this->operator);
        $posting->post($ob, $this->approver);

        $allocSvc = app(FundAllocationService::class);
        $fundAlloc = $allocSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $this->fund2216->id,
            'allocation_date' => '2026-07-01',
            'source_type' => 'opening_balance',
            'source_account_id' => $this->acc3100->id,
            'allocated_amount' => '10000000.00',
            'description' => 'Alokasi Modul P20.6',
        ], $this->operator);
        $allocSvc->submit($fundAlloc->id, $this->operator);
        $allocSvc->approveAndPost($fundAlloc->id, $this->approver);

        $school = Counterparty::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', 'MI-PADANGSARI-ELB')->firstOrFail();
        $bt = BillingType::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', 'AR_1314_MODUL2_2526')->firstOrFail();

        $invSvc = app(InvoiceService::class);
        $invDraft = $invSvc->createDraft(new CreateInvoiceDTO(
            organizationId: $this->org->id,
            counterpartyId: $school->id,
            bankAccountId: null,
            receivableType: ReceivableType::OPENING_BALANCE->value,
            billingPeriod: 'OP-ELB',
            issueDate: '2026-07-01',
            dueDate: '2026-07-31',
            description: 'Tagihan Modul MI PP El Bayan',
            items: [new InvoiceItemDTO(
                billingTypeId: $bt->id,
                itemName: 'Modul MI',
                quantity: 100,
                unitPrice: '56500.00',
                tariffVersionId: null,
                notes: null,
            )],
        ), $this->operator);
        $invoice = $invSvc->issue($invSvc->approve($invDraft, $this->approver), $this->approver);

        $policySvc = app(AllocationPolicyService::class);
        $policy = $policySvc->createDraft([
            'organization_id' => $this->org->id,
            'policy_code' => 'P206-GATE-POL',
            'name' => 'Gate Test Policy',
            'academic_year' => '2025/2026',
            'effective_from' => '2026-07-01',
            'source_type' => 'MODUL_MI',
            'allocation_model' => AllocationModel::PER_UNIT_TARIFF->value,
            'requires_full_settlement' => true,
            'allow_supplier_advance' => true,
            'rules' => [
                ['layer_level' => 1, 'recipient_code' => 'KAMAD', 'recipient_name' => 'Kamad', 'is_supplier_advance_eligible' => false, 'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT, 'rate_value' => '5000.0000', 'target_fund_id' => $this->fund2216->id, 'target_account_id' => $this->acc2110->id],
                ['layer_level' => 2, 'recipient_code' => 'SUPPLIER_CETAK', 'recipient_name' => 'CV. Duta Aksara', 'is_supplier_advance_eligible' => true, 'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT, 'rate_value' => '10000.0000', 'target_fund_id' => $this->fund2216->id, 'target_account_id' => $this->acc2110->id],
            ],
        ], $this->operator);
        $policySvc->submit($policy->id, $this->operator);
        $policy = $policySvc->approve($policy->id, $this->approver);

        $entitlements = app(AllocationCalculationService::class)->accrueEntitlements(
            policy: $policy,
            input: ['units_count' => 100],
            receivableId: $invoice->id,
            fundAllocationId: $fundAlloc->id,
            counterpartyId: $school->id,
            batchKey: 'BATCH-ELB-1'
        );

        $kamadEnt = collect($entitlements)->firstWhere('recipient_code', 'KAMAD');
        $supplierEnt = collect($entitlements)->firstWhere('recipient_code', 'SUPPLIER_CETAK');

        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $kamadEnt->settlement_gate_status);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $supplierEnt->settlement_gate_status);

        $realSvc = app(FundRealizationService::class);

        // 1. Supplier Advance succeeds BEFORE invoice is PAID
        $supReal = $realSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $fundAlloc->id,
            'allocation_entitlement_id' => $supplierEnt->id,
            'bank_account_id' => $this->giro304->id,
            'realization_date' => '2026-07-13',
            'amount' => '1000000.00',
            'description' => 'Pembayaran Cetak Duta Aksara (Advance)',
        ], $this->operator);
        $realSvc->submit($supReal->id, $this->operator);
        $realSvc->approveAndPost($supReal->id, $this->approver);
        $this->assertSame(AllocationEntitlement::GATE_ADVANCE_PAID, $supplierEnt->fresh()->settlement_gate_status);

        // 2. Internal recipient KAMAD is BLOCKED while invoice is unpaid/partial
        $gateBlocked = false;
        try {
            $realSvc->createDraft([
                'organization_id' => $this->org->id,
                'fund_allocation_id' => $fundAlloc->id,
                'allocation_entitlement_id' => $kamadEnt->id,
                'bank_account_id' => $this->giro304->id,
                'realization_date' => '2026-07-14',
                'amount' => '500000.00',
                'description' => 'Pencairan Kamad sebelum Lunas',
            ], $this->operator);
        } catch (AllocationFullSettlementRequiredException $e) {
            $gateBlocked = true;
        }
        $this->assertTrue($gateBlocked);

        // 3. Once school settles full invoice (PAID), KAMAD entitlement unlocks automatically and disburses cleanly
        $receipt = app(PaymentReceiptService::class)->registerManual(new RegisterPaymentReceiptDTO(
            organizationId: $this->org->id,
            bankAccountId: $this->giro304->id,
            receiptDate: '2026-07-20',
            amount: '5650000.00',
            counterpartyId: $school->id,
            paymentMethod: 'bank_transfer',
            payerName: $school->name,
        ), $this->operator);

        app(PaymentAllocationEngine::class)->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $invoice->id,
            allocationDate: '2026-07-20'
        ), $this->approver);

        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $kamadEnt->fresh()->settlement_gate_status);

        $kamadReal = $realSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $fundAlloc->id,
            'allocation_entitlement_id' => $kamadEnt->id,
            'bank_account_id' => $this->giro304->id,
            'realization_date' => '2026-07-25',
            'amount' => '500000.00',
            'description' => 'Pencairan Kamad setelah Madrasah LUNAS',
        ], $this->operator);
        $realSvc->submit($kamadReal->id, $this->operator);
        $realSvc->approveAndPost($kamadReal->id, $this->approver);

        $this->assertSame(AllocationEntitlement::GATE_DISBURSED, $kamadEnt->fresh()->settlement_gate_status);
        $this->assertSame('500000.00', $kamadEnt->fresh()->disbursed_amount);
    }
}
