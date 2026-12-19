<?php

namespace Tests\Unit;

use App\Domain\Accounting\Exceptions\NonPostableAccountException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\BillingTypeDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\RevenueRecognitionMode;
use App\Domain\Receivable\Exceptions\DuplicateBillingTypeCodeException;
use App\Domain\Receivable\Exceptions\InvalidBillingTypeAccountException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Services\BillingTypeService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingTypeServiceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $userA;

    private Account $accReceivable1210;

    private Account $accRevenue4100;

    private Account $accLiability2120;

    private BillingTypeService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);

        $this->orgA = Organization::first();
        $this->orgB = Organization::where('id', '!=', $this->orgA->id)->first() ?? Organization::create([
            'name' => 'Organisasi B',
            'code' => 'ORG-B',
            'is_active' => true,
        ]);

        $this->userA = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);

        $this->accReceivable1210 = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $this->accRevenue4100 = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();
        $this->accLiability2120 = Account::where('organization_id', $this->orgA->id)->where('code', '2120')->firstOrFail();

        $this->service = new BillingTypeService;
        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_create_valid_billing_type_successfully(): void
    {
        $dto = new BillingTypeDTO(
            organizationId: $this->orgA->id,
            code: 'IURAN_RUTIN',
            name: 'Iuran Rutin Bulanan',
            category: BillingCategory::ROUTINE,
            billingCycle: BillingCycle::MONTHLY,
            targetAccountId: $this->accRevenue4100->id,
            receivableAccountId: $this->accReceivable1210->id,
            revenueRecognitionMode: RevenueRecognitionMode::FULL_ACCRUAL,
            description: 'Tagihan bulanan madrasah binaan',
            isActive: true,
            createdBy: $this->userA->id
        );

        $billingType = $this->service->create($dto, $this->userA);

        $this->assertInstanceOf(BillingType::class, $billingType);
        $this->assertEquals('IURAN_RUTIN', $billingType->code);
        $this->assertEquals($this->orgA->id, $billingType->organization_id);
        $this->assertTrue($billingType->is_active);
        $this->assertDatabaseHas('billing_types', [
            'organization_id' => $this->orgA->id,
            'code' => 'IURAN_RUTIN',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'BILLING_TYPE_CREATED',
            'organization_id' => $this->orgA->id,
        ]);
    }

    public function test_duplicate_code_in_same_tenant_throws_exception(): void
    {
        $dto1 = new BillingTypeDTO(
            organizationId: $this->orgA->id,
            code: 'DUPLICATE_CODE',
            name: 'Tagihan Pertama',
            category: BillingCategory::ROUTINE,
            billingCycle: BillingCycle::MONTHLY,
            targetAccountId: $this->accRevenue4100->id,
            receivableAccountId: $this->accReceivable1210->id
        );

        $this->service->create($dto1, $this->userA);

        $dto2 = new BillingTypeDTO(
            organizationId: $this->orgA->id,
            code: 'DUPLICATE_CODE',
            name: 'Tagihan Kedua',
            category: BillingCategory::ROUTINE,
            billingCycle: BillingCycle::MONTHLY,
            targetAccountId: $this->accRevenue4100->id,
            receivableAccountId: $this->accReceivable1210->id
        );

        $this->expectException(DuplicateBillingTypeCodeException::class);
        $this->service->create($dto2, $this->userA);
    }

    public function test_same_code_in_different_tenants_is_allowed(): void
    {
        // Account for Org B
        TenantContext::setTenantId($this->orgB->id);
        $accReceivableB = Account::create([
            'organization_id' => $this->orgB->id,
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'code' => '1210',
            'name' => 'Piutang B',
            'is_postable' => true,
            'is_active' => true,
        ]);
        $accRevenueB = Account::create([
            'organization_id' => $this->orgB->id,
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'code' => '4100',
            'name' => 'Pendapatan B',
            'is_postable' => true,
            'is_active' => true,
        ]);

        TenantContext::setTenantId($this->orgA->id);

        $dtoA = new BillingTypeDTO(
            organizationId: $this->orgA->id,
            code: 'SHARED_CODE',
            name: 'Tagihan Org A',
            category: BillingCategory::ROUTINE,
            billingCycle: BillingCycle::MONTHLY,
            targetAccountId: $this->accRevenue4100->id,
            receivableAccountId: $this->accReceivable1210->id
        );
        $this->service->create($dtoA, $this->userA);

        TenantContext::setTenantId($this->orgB->id);
        $dtoB = new BillingTypeDTO(
            organizationId: $this->orgB->id,
            code: 'SHARED_CODE',
            name: 'Tagihan Org B',
            category: BillingCategory::ROUTINE,
            billingCycle: BillingCycle::MONTHLY,
            targetAccountId: $accRevenueB->id,
            receivableAccountId: $accReceivableB->id
        );
        $typeB = $this->service->create($dtoB, $this->userA);

        $this->assertEquals($this->orgB->id, $typeB->organization_id);
        $this->assertEquals('SHARED_CODE', $typeB->code);
    }

    public function test_invalid_target_account_type_throws_exception(): void
    {
        // Try passing an expense account as target account (Credit side should be revenue/liability)
        $accExpense = Account::where('organization_id', $this->orgA->id)->where('code', '5100')->firstOrFail();

        $dto = new BillingTypeDTO(
            organizationId: $this->orgA->id,
            code: 'INVALID_TARGET',
            name: 'Tagihan Salah Akun Target',
            category: BillingCategory::ROUTINE,
            billingCycle: BillingCycle::MONTHLY,
            targetAccountId: $accExpense->id,
            receivableAccountId: $this->accReceivable1210->id
        );

        $this->expectException(InvalidBillingTypeAccountException::class);
        $this->service->create($dto, $this->userA);
    }

    public function test_invalid_receivable_account_type_throws_exception(): void
    {
        // Try passing a revenue account as receivable account (Debit side must be asset)
        $dto = new BillingTypeDTO(
            organizationId: $this->orgA->id,
            code: 'INVALID_REC',
            name: 'Tagihan Salah Akun Debit',
            category: BillingCategory::ROUTINE,
            billingCycle: BillingCycle::MONTHLY,
            targetAccountId: $this->accRevenue4100->id,
            receivableAccountId: $this->accRevenue4100->id
        );

        $this->expectException(InvalidBillingTypeAccountException::class);
        $this->service->create($dto, $this->userA);
    }

    public function test_non_postable_account_throws_exception(): void
    {
        $nonPostableAccount = Account::where('organization_id', $this->orgA->id)->where('code', '1200')->firstOrFail();

        $dto = new BillingTypeDTO(
            organizationId: $this->orgA->id,
            code: 'NON_POSTABLE',
            name: 'Tagihan Header',
            category: BillingCategory::ROUTINE,
            billingCycle: BillingCycle::MONTHLY,
            targetAccountId: $this->accRevenue4100->id,
            receivableAccountId: $nonPostableAccount->id
        );

        $this->expectException(NonPostableAccountException::class);
        $this->service->create($dto, $this->userA);
    }

    public function test_cross_tenant_account_throws_exception(): void
    {
        // Account belongs to Org B while creating for Org A
        TenantContext::setTenantId($this->orgB->id);
        $accOrgB = Account::create([
            'organization_id' => $this->orgB->id,
            'account_type' => Account::TYPE_REVENUE,
            'normal_balance' => Account::BALANCE_CREDIT,
            'code' => '4999',
            'name' => 'Pendapatan Org B',
            'is_postable' => true,
            'is_active' => true,
        ]);

        TenantContext::setTenantId($this->orgA->id);
        $dto = new BillingTypeDTO(
            organizationId: $this->orgA->id,
            code: 'CROSS_TENANT',
            name: 'Tagihan Injeksi Akun',
            category: BillingCategory::ROUTINE,
            billingCycle: BillingCycle::MONTHLY,
            targetAccountId: $accOrgB->id,
            receivableAccountId: $this->accReceivable1210->id
        );

        $this->expectException(CrossTenantViolationException::class);
        $this->service->create($dto, $this->userA);
    }

    public function test_toggle_active_status_and_audit(): void
    {
        $dto = new BillingTypeDTO(
            organizationId: $this->orgA->id,
            code: 'TOGGLE_ME',
            name: 'Tagihan Toggle',
            category: BillingCategory::ROUTINE,
            billingCycle: BillingCycle::MONTHLY,
            targetAccountId: $this->accRevenue4100->id,
            receivableAccountId: $this->accReceivable1210->id,
            isActive: true
        );
        $billingType = $this->service->create($dto, $this->userA);

        $toggled = $this->service->toggleActive($billingType, $this->userA);
        $this->assertFalse($toggled->is_active);

        $toggledAgain = $this->service->toggleActive($toggled, $this->userA);
        $this->assertTrue($toggledAgain->is_active);
    }
}
