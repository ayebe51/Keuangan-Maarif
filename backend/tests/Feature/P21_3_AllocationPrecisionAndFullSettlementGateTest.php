<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\AutoPostExecutionCoordinator;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\AllocationModel;
use App\Domain\Fund\Exceptions\AllocationFullSettlementRequiredException;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Models\AllocationEntitlement;
use App\Domain\Fund\Models\AllocationPolicyRule;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\AllocationCalculationService;
use App\Domain\Fund\Services\AllocationPolicyService;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\CreditBalanceService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentAllocationEngine;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\ReceivableWaiverService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\GoldenJuli2026BaselineSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

class P21_3_AllocationPrecisionAndFullSettlementGateTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private User $admin;

    private Account $acc1130;

    private Account $acc1210;

    private Account $acc2110;

    private Account $acc2150;

    private Account $acc3100;

    private Account $acc4110;

    private Account $acc5100;

    private BankAccount $giro304;

    private Fund $fund2216;

    private Counterparty $school;

    private BillingType $billingType;

    private FiscalPeriod $period;

    private FundAllocation $fundAlloc;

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
        $this->admin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();

        $this->operator->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));
        $this->approver->assignRole(Role::findByName(Role::APPROVER, 'sanctum'));
        $this->admin->assignRole(Role::findByName(Role::ACCOUNTING_ADMIN, 'sanctum'));

        TenantContext::setTenantId($this->org->id);

        $this->acc1130 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1130')->firstOrFail();
        $this->acc1210 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '1210')->firstOrFail();
        $this->acc2110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2110')->firstOrFail();
        $this->acc2150 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2150')->firstOrFail();
        $this->acc3100 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '3100')->firstOrFail();
        $this->acc4110 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '4110')->firstOrFail();
        $this->acc5100 = Account::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '5100')->firstOrFail();

        $this->giro304 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('account_number', '010601002332304')
            ->firstOrFail();

        $this->fund2216 = Fund::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', 'FND-2216-MOD2-25')
            ->firstOrFail();

        $this->school = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', 'MI-PADANGSARI-ELB')
            ->firstOrFail();

        $this->billingType = BillingType::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('code', 'AR_1314_MODUL2_2526')
            ->firstOrFail();

        $this->period = FiscalPeriod::withoutGlobalScopes()->updateOrCreate(
            ['organization_id' => $this->org->id, 'code' => '2026-07'],
            ['name' => 'Juli 2026', 'period_type' => 'monthly', 'start_date' => '2026-07-01', 'end_date' => '2026-07-31', 'status' => FiscalPeriod::STATUS_OPEN]
        );

        // Opening bank balance + fund allocation for realization tests
        $posting = app(JournalPostingService::class);
        $ob = $posting->createDraft([
            'organization_id' => $this->org->id,
            'entry_date' => '2026-07-01',
            'entry_type' => JournalEntry::TYPE_OPENING_BALANCE,
            'reference' => 'OB-P213',
            'description' => 'Saldo Awal Giro 304 P21.3',
            'lines' => [
                ['account_id' => $this->acc1130->id, 'debit' => '50000000.00', 'credit' => '0.00', 'bank_account_id' => $this->giro304->id],
                ['account_id' => $this->acc3100->id, 'debit' => '0.00', 'credit' => '50000000.00'],
            ],
        ], $this->operator);
        $posting->post($ob, $this->approver);

        $allocSvc = app(FundAllocationService::class);
        $alloc = $allocSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_id' => $this->fund2216->id,
            'allocation_date' => '2026-07-01',
            'source_type' => 'opening_balance',
            'source_account_id' => $this->acc3100->id,
            'allocated_amount' => '15000000.00',
            'description' => 'Alokasi Fund P21.3',
        ], $this->operator);
        $allocSvc->submit($alloc->id, $this->operator);
        $this->fundAlloc = $allocSvc->approveAndPost($alloc->id, $this->approver);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function createIssuedInvoice(string $unitPrice = '10000.00', int $qty = 100, string $period = 'P213-INV'): Receivable
    {
        $invSvc = app(InvoiceService::class);
        $draft = $invSvc->createDraft(new CreateInvoiceDTO(
            organizationId: $this->org->id,
            counterpartyId: $this->school->id,
            bankAccountId: null,
            receivableType: ReceivableType::INCIDENTAL->value,
            billingPeriod: $period,
            issueDate: '2026-07-02',
            dueDate: '2026-07-31',
            description: "Tagihan Uji {$period}",
            items: [new InvoiceItemDTO(
                billingTypeId: $this->billingType->id,
                itemName: 'Modul MI P21.3',
                quantity: $qty,
                unitPrice: $unitPrice,
                tariffVersionId: null,
                notes: null,
            )],
        ), $this->operator);

        return $invSvc->issue($invSvc->approve($draft, $this->approver), $this->approver);
    }

    /**
     * @return array{kamad: AllocationEntitlement, supplier: AllocationEntitlement}
     */
    private function createPolicyAndEntitlements(Receivable $invoice, string $codeSuffix): array
    {
        $policySvc = app(AllocationPolicyService::class);
        $policy = $policySvc->createDraft([
            'organization_id' => $this->org->id,
            'policy_code' => "POL-P213-{$codeSuffix}",
            'name' => "Kebijakan Uji P21.3 {$codeSuffix}",
            'academic_year' => '2026/2027',
            'effective_from' => '2026-07-01',
            'source_type' => 'MODUL_MI',
            'allocation_model' => AllocationModel::PER_UNIT_TARIFF->value,
            'requires_full_settlement' => true,
            'allow_supplier_advance' => true,
            'rules' => [
                [
                    'layer_level' => 1,
                    'recipient_code' => 'KAMAD',
                    'recipient_name' => 'Kamad Internal',
                    'is_supplier_advance_eligible' => false,
                    'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT,
                    'rate_value' => '5000.0000',
                    'target_fund_id' => $this->fund2216->id,
                    'target_account_id' => $this->acc2110->id,
                ],
                [
                    'layer_level' => 2,
                    'recipient_code' => 'SUPPLIER_CETAK',
                    'recipient_name' => 'Percetakan Duta Aksara',
                    'is_supplier_advance_eligible' => true,
                    'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT,
                    'rate_value' => '2000.0000',
                    'target_fund_id' => $this->fund2216->id,
                    'target_account_id' => $this->acc2110->id,
                ],
            ],
        ], $this->operator);
        $policySvc->submit($policy->id, $this->operator);
        $policy = $policySvc->approve($policy->id, $this->approver);

        $entitlements = app(AllocationCalculationService::class)->accrueEntitlements(
            policy: $policy,
            input: ['units_count' => 100],
            receivableId: $invoice->id,
            fundAllocationId: $this->fundAlloc->id,
            counterpartyId: $this->school->id,
            batchKey: "BATCH-P213-{$codeSuffix}"
        );

        return [
            'kamad' => collect($entitlements)->firstWhere('recipient_code', 'KAMAD'),
            'supplier' => collect($entitlements)->firstWhere('recipient_code', 'SUPPLIER_CETAK'),
        ];
    }

    // =========================================================================
    // P0-05A: FOUR-DECIMAL ALLOCATION POLICY PRECISION
    // =========================================================================

    public function test_four_decimal_rate_0_0025_and_legacy_two_decimal_rates_preserve_exact_bcmath_precision(): void
    {
        $policySvc = app(AllocationPolicyService::class);
        $calcSvc = app(AllocationCalculationService::class);

        // 1. Percentage rates including 0.0025, 0.0001, 12.3456, and legacy 2-decimal 50.00 / integer 10
        $polPct = $policySvc->createDraft([
            'organization_id' => $this->org->id,
            'policy_code' => 'P213-FOUR-DEC-PCT',
            'name' => 'Uji Presisi 4 Desimal Persentase',
            'academic_year' => '2026/2027',
            'effective_from' => '2026-07-01',
            'source_type' => 'SK',
            'allocation_model' => AllocationModel::GROSS_REVENUE_PERCENT->value,
            'calculation_basis' => 'GROSS_REVENUE',
            'rules' => [
                ['recipient_code' => 'MICRO_25', 'recipient_name' => 'Micro 0.0025%', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '0.0025', 'target_account_id' => $this->acc2150->id],
                ['recipient_code' => 'MICRO_01', 'recipient_name' => 'Micro 0.0001%', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '0.0001', 'target_account_id' => $this->acc2150->id],
                ['recipient_code' => 'FRAC_12', 'recipient_name' => 'Fraksi 12.3456%', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '12.3456', 'target_account_id' => $this->acc2150->id],
                ['recipient_code' => 'LEGACY_50', 'recipient_name' => 'Legacy 50.00%', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => '50.00', 'target_account_id' => $this->acc4110->id],
                ['recipient_code' => 'INT_10', 'recipient_name' => 'Integer 10%', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => 10, 'target_account_id' => $this->acc4110->id],
            ],
        ], $this->operator);

        $policySvc->submit($polPct->id, $this->operator);
        $polPct = $policySvc->approve($polPct->id, $this->approver)->fresh(['rules']);

        // Verify stored 4-decimal precision directly from database
        $rulesByCode = $polPct->rules->keyBy('recipient_code');
        $this->assertSame('0.0025', (string) $rulesByCode['MICRO_25']->rate_value);
        $this->assertSame('0.0001', (string) $rulesByCode['MICRO_01']->rate_value);
        $this->assertSame('12.3456', (string) $rulesByCode['FRAC_12']->rate_value);
        $this->assertSame('50.0000', (string) $rulesByCode['LEGACY_50']->rate_value);
        $this->assertSame('10.0000', (string) $rulesByCode['INT_10']->rate_value);

        // Calculate on Rp 100,000,000.00:
        // 0.0025% = 2,500.00 | 0.0001% = 100.00 | 12.3456% = 12,345,600.00 | 50% = 50,000,000.00 | 10% = 10,000,000.00
        $calc = $calcSvc->calculate($polPct, ['gross_revenue' => '100000000.00']);
        $linesByCode = collect($calc['lines'])->keyBy('recipient_code');
        $this->assertSame('2500.00', $linesByCode['MICRO_25']['computed_amount']);
        $this->assertSame('100.00', $linesByCode['MICRO_01']['computed_amount']);
        $this->assertSame('12345600.00', $linesByCode['FRAC_12']['computed_amount']);
        $this->assertSame('50000000.00', $linesByCode['LEGACY_50']['computed_amount']);
        $this->assertSame('10000000.00', $linesByCode['INT_10']['computed_amount']);
        $this->assertSame('72348200.00', $calc['total_allocated']);

        // Calculate on Rp 100,000.00 -> 0.0025% = Rp 2.50 (strict 2-decimal currency)
        $calcSmall = $calcSvc->calculate($polPct, ['gross_revenue' => '100000.00']);
        $smallByCode = collect($calcSmall['lines'])->keyBy('recipient_code');
        $this->assertSame('2.50', $smallByCode['MICRO_25']['computed_amount']);
        $this->assertSame('0.10', $smallByCode['MICRO_01']['computed_amount']);
        $this->assertSame('12345.60', $smallByCode['FRAC_12']['computed_amount']);

        // 2. FIXED_PER_UNIT with 0.0025 + HALF-UP rounding check (2 * 0.0025 = 0.0050 -> 0.01; 1 * 0.0025 = 0.0025 -> 0.00)
        $polUnit = $policySvc->createDraft([
            'organization_id' => $this->org->id,
            'policy_code' => 'P213-FOUR-DEC-UNIT',
            'name' => 'Uji Presisi 4 Desimal Per Unit',
            'academic_year' => '2026/2027',
            'effective_from' => '2026-07-01',
            'source_type' => 'MODUL_MI',
            'allocation_model' => AllocationModel::PER_UNIT_TARIFF->value,
            'rules' => [
                ['recipient_code' => 'UNIT_25', 'recipient_name' => 'Unit 0.0025', 'rate_mode' => AllocationPolicyRule::RATE_FIXED_PER_UNIT, 'rate_value' => '0.0025', 'target_account_id' => $this->acc2110->id],
            ],
        ], $this->operator);
        $policySvc->submit($polUnit->id, $this->operator);
        $polUnit = $policySvc->approve($polUnit->id, $this->approver);

        $this->assertSame('2.50', $calcSvc->calculate($polUnit, ['units_count' => 1000])['total_allocated']);
        $this->assertSame('0.01', $calcSvc->calculate($polUnit, ['units_count' => 2])['total_allocated']);
        $this->assertSame('0.00', $calcSvc->calculate($polUnit, ['units_count' => 1])['total_allocated']);

        // 3. API persistence check with 0.0025
        Sanctum::actingAs($this->operator);
        $apiRes = $this->postJson('/api/v1/allocation-policies', [
            'policy_code' => 'P213-API-0025',
            'name' => 'Kebijakan API 0.0025',
            'academic_year' => '2026/2027',
            'effective_from' => '2026-07-01',
            'source_type' => 'SK',
            'allocation_model' => AllocationModel::GROSS_REVENUE_PERCENT->value,
            'rules' => [
                [
                    'recipient_code' => 'REC_API',
                    'recipient_name' => 'Penerima API 0.0025%',
                    'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE,
                    'rate_value' => '0.0025',
                    'target_account_id' => $this->acc2150->id,
                ],
            ],
        ]);
        $apiRes->assertStatus(201)->assertJsonPath('data.rules.0.rate_value', '0.0025');

        // 4. Invalid rate formats rejected cleanly
        foreach (['0', '0.0000', '-0.0025', '0.00255', 'abc', '', null, '100.0001'] as $invalidRate) {
            $thrown = false;
            try {
                $policySvc->createDraft([
                    'organization_id' => $this->org->id,
                    'policy_code' => 'BAD-RATE-'.uniqid(),
                    'name' => 'Invalid Rate Test',
                    'academic_year' => '2026/2027',
                    'effective_from' => '2026-07-01',
                    'source_type' => 'SK',
                    'allocation_model' => AllocationModel::GROSS_REVENUE_PERCENT->value,
                    'rules' => [
                        ['recipient_code' => 'BAD', 'recipient_name' => 'Bad', 'rate_mode' => AllocationPolicyRule::RATE_PERCENTAGE, 'rate_value' => $invalidRate, 'target_account_id' => $this->acc2150->id],
                    ],
                ], $this->operator);
            } catch (InvalidArgumentException) {
                $thrown = true;
            }
            $this->assertTrue($thrown, 'Invalid rate_value '.var_export($invalidRate, true).' must be rejected.');
        }
    }

    // =========================================================================
    // P0-05B: FULL-SETTLEMENT GATE ON ALL 4 PAYMENT PATHS + IDEMPOTENCY
    // =========================================================================

    public function test_full_settlement_gate_releases_across_standard_automated_credit_balance_and_waiver_paths(): void
    {
        $receiptSvc = app(PaymentReceiptService::class);
        $allocEngine = app(PaymentAllocationEngine::class);
        $creditSvc = app(CreditBalanceService::class);
        $waiverSvc = app(ReceivableWaiverService::class);
        $calcSvc = app(AllocationCalculationService::class);

        // --- PATH 1: Standard Allocation (Partial keeps locked; Full unlocks; Idempotent) ---
        $inv1 = $this->createIssuedInvoice('10000.00', 100, 'P213-STD'); // Rp 1,000,000
        $ent1 = $this->createPolicyAndEntitlements($inv1, 'STD');
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent1['kamad']->settlement_gate_status);

        $r1a = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $receiptSvc,
            $this->org->id,
            $this->giro304->id,
            '400000.00',
            '2026-07-05',
            $this->operator,
            $this->school->id,
            null,
            $this->school->name
        );
        $allocEngine->allocatePartial(new AllocatePaymentDTO(
            paymentReceiptId: $r1a->id,
            invoiceId: $inv1->id,
            allocationDate: '2026-07-05',
            allocationAmount: '400000.00',
            allowPartial: true
        ), $this->approver);
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID, $inv1->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent1['kamad']->fresh()->settlement_gate_status);

        $r1b = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $receiptSvc,
            $this->org->id,
            $this->giro304->id,
            '600000.00',
            '2026-07-06',
            $this->operator,
            $this->school->id,
            null,
            $this->school->name
        );
        $allocEngine->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $r1b->id,
            invoiceId: $inv1->id,
            allocationDate: '2026-07-06'
        ), $this->approver);
        $this->assertSame(InvoiceStatus::PAID, $inv1->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent1['kamad']->fresh()->settlement_gate_status);

        // Idempotent repeated release call returns 0 and creates no duplicates
        $this->assertSame(0, $calcSvc->releaseGatesForPaidReceivable($inv1->id, $this->org->id));
        $this->assertSame(2, AllocationEntitlement::withoutGlobalScopes()->where('receivable_id', $inv1->id)->count());

        // --- PATH 2: Automated Allocation (recordAutomatedAllocation via AutoPostExecutionCoordinator) ---
        $inv2 = $this->createIssuedInvoice('5000.00', 100, 'P213-AUTO'); // Rp 500,000
        $ent2 = $this->createPolicyAndEntitlements($inv2, 'AUTO');
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent2['kamad']->settlement_gate_status);

        $rule = ClassificationRule::create([
            'organization_id' => $this->org->id,
            'name' => 'Rule Auto AR P21.3',
            'priority' => 5,
            'is_active' => true,
            'rule_type' => 'KEYWORD',
            'direction' => 'IN',
            'pattern' => 'AUTO-P213-AR',
            'pattern_type' => 'contains',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'target_account_id' => $this->acc1210->id,
            'counterparty_id' => $this->school->id,
            'auto_post' => true,
            'max_auto_post_amount' => '1000000.00',
            'confidence' => 1.00,
            'version' => 1,
            'created_by' => $this->operator->id,
            'approved_by' => $this->approver->id,
            'approved_at' => now(),
        ]);

        $bankTx = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->giro304->id,
            'transaction_date' => '2026-07-08',
            'value_date' => '2026-07-08',
            'description' => "AUTO-P213-AR {$inv2->receivable_number}",
            'reference_number' => 'REF-AUTO-P213',
            'direction' => BankTransactionDirection::IN,
            'amount' => '500000.00',
            'fingerprint' => hash('sha256', 'p213-auto-'.uniqid()),
            'balance_after' => '50500000.00',
        ]);

        $bt = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'bank_transaction_id' => $bankTx->id,
            'transaction_number' => 'BT-P213-AUTO-01',
            'transaction_date' => '2026-07-08',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'direction' => 'IN',
            'amount' => '500000.00',
            'counterparty_id' => $this->school->id,
            'target_account_id' => $this->acc1210->id,
            'matched_receivable_id' => $inv2->id,
            'receivable_match_status' => ReceivableMatchStatus::EXACT_MATCH->value,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'classification_method' => 'RULE',
            'classification_rule_id' => $rule->id,
            'classification_confidence' => 1.00,
            'rule_snapshot' => $rule->toSnapshot(),
            'auto_post_eligible' => true,
            'description' => "AUTO-P213-AR {$inv2->receivable_number}",
            'status' => 'draft',
            'created_by' => $this->operator->id,
        ]);

        $autoRes = app(AutoPostExecutionCoordinator::class)->execute($bt->id);
        $this->assertTrue($autoRes['success'], 'AutoPost failed: '.($autoRes['message'] ?? ''));
        $this->assertSame(InvoiceStatus::PAID, $inv2->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent2['kamad']->fresh()->settlement_gate_status);

        // --- PATH 3: Credit Balance Application (Partial stays locked; Full unlocks) ---
        // Generate an approved Rp 1,000,000 credit balance via overpayment on a separate Rp 200,000 invoice
        $invSeed = $this->createIssuedInvoice('2000.00', 100, 'P213-SEED'); // Rp 200,000
        $rOver = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $receiptSvc,
            $this->org->id,
            $this->giro304->id,
            '1200000.00',
            '2026-07-09',
            $this->operator,
            $this->school->id,
            null,
            $this->school->name
        );
        $overAlloc = $allocEngine->allocateWithOverpayment(new AllocatePaymentDTO(
            paymentReceiptId: $rOver->id,
            invoiceId: $invSeed->id,
            allocationDate: '2026-07-09',
            allowOverpayment: true
        ), $this->approver);
        $credit = $creditSvc->approve($overAlloc->generatedOverpaymentCredit->id, $this->admin);

        $inv3 = $this->createIssuedInvoice('10000.00', 100, 'P213-CRD'); // Rp 1,000,000
        $ent3 = $this->createPolicyAndEntitlements($inv3, 'CRD');
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent3['kamad']->settlement_gate_status);

        // Partial credit Rp 400,000 -> gate remains WAITING_SETTLEMENT
        $creditSvc->applyToInvoice(new ApplyCreditBalanceDTO(
            creditBalanceId: $credit->id,
            invoiceId: $inv3->id,
            amount: '400000.00',
            applicationDate: '2026-07-10',
        ), $this->admin);
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID, $inv3->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent3['kamad']->fresh()->settlement_gate_status);

        // Remaining credit Rp 600,000 -> invoice becomes PAID -> gate unlocks to ELIGIBLE
        $creditSvc->applyToInvoice(new ApplyCreditBalanceDTO(
            creditBalanceId: $credit->id,
            invoiceId: $inv3->id,
            amount: '600000.00',
            applicationDate: '2026-07-10',
        ), $this->admin);
        $this->assertSame(InvoiceStatus::PAID, $inv3->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent3['kamad']->fresh()->settlement_gate_status);

        // --- PATH 4: Receivable Waiver Approval ---
        // 4A. 100% write-off with paid_amount = 0 -> status REVERSED (NOT PAID) -> gate MUST stay WAITING_SETTLEMENT
        $inv4a = $this->createIssuedInvoice('5000.00', 100, 'P213-WVR-FULL'); // Rp 500,000
        $ent4a = $this->createPolicyAndEntitlements($inv4a, 'WVRF');
        $wFull = $waiverSvc->propose($inv4a->id, '500000.00', 'SK-WAIVER-FULL-01', 'Pemutihan penuh', $this->operator, '2026-07-11', $this->acc5100->id);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent4a['kamad']->fresh()->settlement_gate_status);
        $waiverSvc->approve($wFull->id, $this->approver, '2026-07-11');
        $this->assertSame(InvoiceStatus::REVERSED, $inv4a->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent4a['kamad']->fresh()->settlement_gate_status);

        // 4B. Partial payment Rp 700,000 + partial waiver Rp 100,000 (outstanding 200k -> locked) + final waiver Rp 200,000 (PAID -> unlocked!)
        $inv4b = $this->createIssuedInvoice('10000.00', 100, 'P213-WVR-PART'); // Rp 1,000,000
        $ent4b = $this->createPolicyAndEntitlements($inv4b, 'WVRP');
        $r4b = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $receiptSvc,
            $this->org->id,
            $this->giro304->id,
            '700000.00',
            '2026-07-11',
            $this->operator,
            $this->school->id,
            null,
            $this->school->name
        );
        $allocEngine->allocatePartial(new AllocatePaymentDTO(
            paymentReceiptId: $r4b->id,
            invoiceId: $inv4b->id,
            allocationDate: '2026-07-11',
            allocationAmount: '700000.00',
            allowPartial: true
        ), $this->approver);

        $wPart1 = $waiverSvc->propose($inv4b->id, '100000.00', 'SK-WAIVER-P1', 'Keringanan tahap 1', $this->operator, '2026-07-12', $this->acc5100->id);
        $waiverSvc->approve($wPart1->id, $this->approver, '2026-07-12');
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID, $inv4b->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent4b['kamad']->fresh()->settlement_gate_status);

        $wPart2 = $waiverSvc->propose($inv4b->id, '200000.00', 'SK-WAIVER-P2', 'Pelunasan sisa via SK', $this->operator, '2026-07-12', $this->acc5100->id);
        // Pending waiver does not open gate before approval
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent4b['kamad']->fresh()->settlement_gate_status);
        $waiverSvc->approve($wPart2->id, $this->approver, '2026-07-12');
        $this->assertSame(InvoiceStatus::PAID, $inv4b->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent4b['kamad']->fresh()->settlement_gate_status);
    }

    // =========================================================================
    // P0-05C: RELOCK GATES AFTER PAYMENT REVERSAL
    // =========================================================================

    public function test_payment_reversal_relocks_undisbursed_entitlements_and_protects_disbursed_entitlements(): void
    {
        $receiptSvc = app(PaymentReceiptService::class);
        $allocEngine = app(PaymentAllocationEngine::class);
        $realSvc = app(FundRealizationService::class);
        $calcSvc = app(AllocationCalculationService::class);

        // Scenario 1: PAID -> reverse full payment -> ISSUED => undisbursed KAMAD relocks; supplier stays ELIGIBLE
        $inv1 = $this->createIssuedInvoice('10000.00', 100, 'P213-REV1');
        $ent1 = $this->createPolicyAndEntitlements($inv1, 'REV1');

        $r1 = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $receiptSvc,
            $this->org->id,
            $this->giro304->id,
            '1000000.00',
            '2026-07-10',
            $this->operator,
            $this->school->id,
            null,
            $this->school->name
        );
        $alloc1 = $allocEngine->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $r1->id,
            invoiceId: $inv1->id,
            allocationDate: '2026-07-10'
        ), $this->approver);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent1['kamad']->fresh()->settlement_gate_status);

        $allocEngine->reverse($alloc1->id, 'Salah alokasi tagihan', $this->admin, '2026-07-11');
        $this->assertSame(InvoiceStatus::ISSUED, $inv1->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent1['kamad']->fresh()->settlement_gate_status);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent1['supplier']->fresh()->settlement_gate_status);
        $this->assertSame(2, AllocationEntitlement::withoutGlobalScopes()->where('receivable_id', $inv1->id)->count());

        // Idempotent relock call returns 0
        $this->assertSame(0, $calcSvc->relockGatesForUnpaidReceivable($inv1->id, $this->org->id));

        // Subsequent disbursement attempt on relocked KAMAD is blocked again!
        $blocked = false;
        try {
            $realSvc->createDraft([
                'organization_id' => $this->org->id,
                'fund_allocation_id' => $this->fundAlloc->id,
                'allocation_entitlement_id' => $ent1['kamad']->id,
                'bank_account_id' => $this->giro304->id,
                'realization_date' => '2026-07-12',
                'amount' => '500000.00',
                'description' => 'Coba cair setelah relock',
            ], $this->operator);
        } catch (AllocationFullSettlementRequiredException) {
            $blocked = true;
        }
        $this->assertTrue($blocked);

        // Scenario 2: PAID (2 partials) -> reverse 2nd partial -> PARTIALLY_PAID => undisbursed relocks
        $inv2 = $this->createIssuedInvoice('10000.00', 100, 'P213-REV2');
        $ent2 = $this->createPolicyAndEntitlements($inv2, 'REV2');

        $r2a = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $receiptSvc,
            $this->org->id,
            $this->giro304->id,
            '600000.00',
            '2026-07-10',
            $this->operator,
            $this->school->id,
            null,
            $this->school->name
        );
        $allocEngine->allocatePartial(new AllocatePaymentDTO(
            paymentReceiptId: $r2a->id,
            invoiceId: $inv2->id,
            allocationDate: '2026-07-10',
            allocationAmount: '600000.00',
            allowPartial: true
        ), $this->approver);

        $r2b = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $receiptSvc,
            $this->org->id,
            $this->giro304->id,
            '400000.00',
            '2026-07-11',
            $this->operator,
            $this->school->id,
            null,
            $this->school->name
        );
        $alloc2b = $allocEngine->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $r2b->id,
            invoiceId: $inv2->id,
            allocationDate: '2026-07-11'
        ), $this->approver);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent2['kamad']->fresh()->settlement_gate_status);

        // Failed reversal into closed period leaves state completely untouched (rollback)
        $failedClosed = false;
        try {
            $allocEngine->reverse($alloc2b->id, 'Reverse periode tertutup', $this->admin, '2024-01-15');
        } catch (ClosedFiscalPeriodException) {
            $failedClosed = true;
        }
        $this->assertTrue($failedClosed);
        $this->assertSame(InvoiceStatus::PAID, $inv2->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent2['kamad']->fresh()->settlement_gate_status);

        // Valid reversal -> PARTIALLY_PAID -> relocked to WAITING_SETTLEMENT
        $allocEngine->reverse($alloc2b->id, 'Koreksi pelunasan kedua', $this->admin, '2026-07-12');
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID, $inv2->fresh()->status);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent2['kamad']->fresh()->settlement_gate_status);

        // Scenario 3: Entitlement already disbursed (disbursed_amount > 0) MUST NOT be corrupted on payment reversal
        $inv3 = $this->createIssuedInvoice('10000.00', 100, 'P213-REV3');
        $ent3 = $this->createPolicyAndEntitlements($inv3, 'REV3');

        $r3 = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $receiptSvc,
            $this->org->id,
            $this->giro304->id,
            '1000000.00',
            '2026-07-10',
            $this->operator,
            $this->school->id,
            null,
            $this->school->name
        );
        $alloc3 = $allocEngine->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $r3->id,
            invoiceId: $inv3->id,
            allocationDate: '2026-07-10'
        ), $this->approver);

        $kamadReal = $realSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $this->fundAlloc->id,
            'allocation_entitlement_id' => $ent3['kamad']->id,
            'bank_account_id' => $this->giro304->id,
            'realization_date' => '2026-07-12',
            'amount' => '200000.00',
            'description' => 'Pencairan parsial Kamad',
        ], $this->operator);
        $realSvc->submit($kamadReal->id, $this->operator);
        $realSvc->approveAndPost($kamadReal->id, $this->approver);

        $this->assertSame('200000.00', (string) $ent3['kamad']->fresh()->disbursed_amount);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent3['kamad']->fresh()->settlement_gate_status);

        $allocEngine->reverse($alloc3->id, 'Reversal setelah realisasi parsial', $this->admin, '2026-07-13');
        $this->assertSame(InvoiceStatus::ISSUED, $inv3->fresh()->status);
        // Disbursed entitlement keeps disbursed_amount = 200,000.00 and is NOT wiped or unlawfully relocked
        $this->assertSame('200000.00', (string) $ent3['kamad']->fresh()->disbursed_amount);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent3['kamad']->fresh()->settlement_gate_status);
        $this->assertSame(FundRealization::STATUS_POSTED, $kamadReal->fresh()->status);
    }

    // =========================================================================
    // P0-05D: RESTORE ENTITLEMENT AFTER FUND REALIZATION REVERSAL
    // =========================================================================

    public function test_fund_realization_reversal_restores_disbursed_amount_and_status_from_posted_realizations(): void
    {
        $receiptSvc = app(PaymentReceiptService::class);
        $allocEngine = app(PaymentAllocationEngine::class);
        $realSvc = app(FundRealizationService::class);

        // Setup PAID invoice with Rp 500,000 KAMAD entitlement & Rp 200,000 SUPPLIER entitlement
        $inv = $this->createIssuedInvoice('10000.00', 100, 'P213-FRL');
        $ent = $this->createPolicyAndEntitlements($inv, 'FRL');

        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $receiptSvc,
            $this->org->id,
            $this->giro304->id,
            '1000000.00',
            '2026-07-10',
            $this->operator,
            $this->school->id,
            null,
            $this->school->name
        );
        $payAlloc = $allocEngine->allocate(new AllocatePaymentDTO(
            paymentReceiptId: $receipt->id,
            invoiceId: $inv->id,
            allocationDate: '2026-07-10'
        ), $this->approver);

        // 1. Single full realization Rp 500,000 -> DISBURSED -> reverse -> 0.00 & ELIGIBLE
        $fullReal = $realSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $this->fundAlloc->id,
            'allocation_entitlement_id' => $ent['kamad']->id,
            'bank_account_id' => $this->giro304->id,
            'realization_date' => '2026-07-12',
            'amount' => '500000.00',
            'description' => 'Pencairan penuh Kamad',
        ], $this->operator);
        $realSvc->submit($fullReal->id, $this->operator);
        $realSvc->approveAndPost($fullReal->id, $this->approver);

        $this->assertSame('500000.00', (string) $ent['kamad']->fresh()->disbursed_amount);
        $this->assertSame(AllocationEntitlement::GATE_DISBURSED, $ent['kamad']->fresh()->settlement_gate_status);

        // Failed reversal (closed period) rolls back completely
        $closedThrown = false;
        try {
            $realSvc->reverse($fullReal->id, $this->admin, 'Periode tertutup', '2024-01-15');
        } catch (ClosedFiscalPeriodException) {
            $closedThrown = true;
        }
        $this->assertTrue($closedThrown);
        $this->assertSame('500000.00', (string) $ent['kamad']->fresh()->disbursed_amount);

        // Valid reversal restores disbursed_amount = 0.00 and ELIGIBLE
        $realSvc->reverse($fullReal->id, $this->admin, 'Koreksi pencairan penuh', '2026-07-13');
        $this->assertSame('0.00', (string) $ent['kamad']->fresh()->disbursed_amount);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent['kamad']->fresh()->settlement_gate_status);

        // Double reversal of same realization is blocked and never produces negative disbursed_amount
        $doubleThrown = false;
        try {
            $realSvc->reverse($fullReal->id, $this->admin, 'Coba double reverse', '2026-07-13');
        } catch (InvalidFundWorkflowStateException) {
            $doubleThrown = true;
        }
        $this->assertTrue($doubleThrown);
        $this->assertSame('0.00', (string) $ent['kamad']->fresh()->disbursed_amount);

        // 2. Two partial realizations (Rp 200,000 + Rp 300,000 = Rp 500,000 DISBURSED)
        $part1 = $realSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $this->fundAlloc->id,
            'allocation_entitlement_id' => $ent['kamad']->id,
            'bank_account_id' => $this->giro304->id,
            'realization_date' => '2026-07-14',
            'amount' => '200000.00',
            'description' => 'Pencairan parsial 1',
        ], $this->operator);
        $realSvc->submit($part1->id, $this->operator);
        $realSvc->approveAndPost($part1->id, $this->approver);

        $part2 = $realSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $this->fundAlloc->id,
            'allocation_entitlement_id' => $ent['kamad']->id,
            'bank_account_id' => $this->giro304->id,
            'realization_date' => '2026-07-15',
            'amount' => '300000.00',
            'description' => 'Pencairan parsial 2',
        ], $this->operator);
        $realSvc->submit($part2->id, $this->operator);
        $realSvc->approveAndPost($part2->id, $this->approver);

        $this->assertSame('500000.00', (string) $ent['kamad']->fresh()->disbursed_amount);
        $this->assertSame(AllocationEntitlement::GATE_DISBURSED, $ent['kamad']->fresh()->settlement_gate_status);

        // Reverse part2 (Rp 300k) -> disbursed_amount = 200,000.00 (matches remaining posted part1), status = ELIGIBLE
        $realSvc->reverse($part2->id, $this->admin, 'Batal pencairan parsial 2', '2026-07-16');
        $this->assertSame('200000.00', (string) $ent['kamad']->fresh()->disbursed_amount);
        $this->assertSame(AllocationEntitlement::GATE_ELIGIBLE, $ent['kamad']->fresh()->settlement_gate_status);

        // Now reverse the invoice payment (receivable becomes ISSUED) and THEN reverse part1 -> MUST relock to WAITING_SETTLEMENT!
        $allocEngine->reverse($payAlloc->id, 'Pembayaran dibatalkan', $this->admin, '2026-07-17');
        $this->assertSame(InvoiceStatus::ISSUED, $inv->fresh()->status);

        $realSvc->reverse($part1->id, $this->admin, 'Batal pencairan parsial 1 setelah invoice unpaid', '2026-07-18');
        $this->assertSame('0.00', (string) $ent['kamad']->fresh()->disbursed_amount);
        $this->assertSame(
            AllocationEntitlement::GATE_WAITING_SETTLEMENT,
            $ent['kamad']->fresh()->settlement_gate_status,
            'Reversing final realization while receivable is unpaid MUST relock entitlement to WAITING_SETTLEMENT.'
        );

        // 3. Reversal of an audited-override disbursement while receivable is UNPAID must NOT activate entitlement to ELIGIBLE
        $overrideReal = $realSvc->createDraft([
            'organization_id' => $this->org->id,
            'fund_allocation_id' => $this->fundAlloc->id,
            'allocation_entitlement_id' => $ent['kamad']->id,
            'bank_account_id' => $this->giro304->id,
            'realization_date' => '2026-07-19',
            'amount' => '100000.00',
            'description' => 'Pencairan darurat dengan override reason',
            'gate_override_reason' => 'Disetujui Ketua PCNU untuk kebutuhan mendesak madrasah',
        ], $this->operator);
        $realSvc->submit($overrideReal->id, $this->operator);
        $realSvc->approveAndPost($overrideReal->id, $this->approver);
        $this->assertSame('100000.00', (string) $ent['kamad']->fresh()->disbursed_amount);

        $realSvc->reverse($overrideReal->id, $this->admin, 'Batal pencairan override', '2026-07-20');
        $this->assertSame('0.00', (string) $ent['kamad']->fresh()->disbursed_amount);
        $this->assertSame(AllocationEntitlement::GATE_WAITING_SETTLEMENT, $ent['kamad']->fresh()->settlement_gate_status);
    }
}
