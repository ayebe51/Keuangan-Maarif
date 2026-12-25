<?php

namespace Tests\Unit;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\TariffVersionDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TariffStatus;
use App\Domain\Receivable\Exceptions\InvalidTariffAmountException;
use App\Domain\Receivable\Exceptions\InvalidTariffEffectiveRangeException;
use App\Domain\Receivable\Exceptions\InvalidTariffStatusTransitionException;
use App\Domain\Receivable\Exceptions\NoApplicableTariffException;
use App\Domain\Receivable\Exceptions\OverlappingActiveTariffException;
use App\Domain\Receivable\Exceptions\TariffAmbiguityException;
use App\Domain\Receivable\Exceptions\TariffNotApprovedException;
use App\Domain\Receivable\Exceptions\TariffSelfApprovalException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\TariffVersion;
use App\Domain\Receivable\Services\TariffService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TariffServiceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $maker;

    private User $checker;

    private BillingType $billingType;

    private TariffService $service;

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

        $this->maker = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);

        $this->checker = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);

        $accRec = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->first();
        $accRev = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->first();

        $this->billingType = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'IURAN_RUTIN',
            'name' => 'Iuran Rutin Lembaga',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $accRev->id,
            'receivable_account_id' => $accRec->id,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);

        $this->service = new TariffService;
        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_can_create_draft_tariff_with_monotonic_version(): void
    {
        $dto1 = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MI,
            amount: '50000.00',
            effectiveFrom: '2026-01-01'
        );

        $tariff1 = $this->service->createDraft($dto1, $this->maker);
        $this->assertEquals(1, $tariff1->version);
        $this->assertEquals(TariffStatus::DRAFT, $tariff1->status);
        $this->assertEquals('50000.00', $tariff1->amount);
        $this->assertEquals($this->maker->id, $tariff1->created_by);

        // Second draft for MI should be version 2
        $dto2 = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MI,
            amount: '60000.00',
            effectiveFrom: '2026-07-01'
        );
        $tariff2 = $this->service->createDraft($dto2, $this->maker);
        $this->assertEquals(2, $tariff2->version);

        // Draft for ALL should start at version 1
        $dtoAll = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::ALL,
            amount: '40000.00',
            effectiveFrom: '2026-01-01'
        );
        $tariffAll = $this->service->createDraft($dtoAll, $this->maker);
        $this->assertEquals(1, $tariffAll->version);
    }

    public function test_can_update_draft_tariff(): void
    {
        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MTS,
            amount: '75000.00',
            effectiveFrom: '2026-01-01'
        );

        $tariff = $this->service->createDraft($dto, $this->maker);

        $updated = $this->service->updateDraft($tariff, [
            'amount' => '80000.00',
            'sk_reference' => 'SK-001/PCNU/2026',
            'description' => 'Revisi tarif awal',
        ], $this->maker);

        $this->assertEquals('80000.00', $updated->amount);
        $this->assertEquals('SK-001/PCNU/2026', $updated->sk_reference);
        $this->assertEquals('Revisi tarif awal', $updated->description);
    }

    public function test_cannot_update_non_draft_tariff(): void
    {
        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::SMP,
            amount: '70000.00',
            effectiveFrom: '2026-01-01'
        );

        $tariff = $this->service->createDraft($dto, $this->maker);
        $this->service->submitForApproval($tariff, $this->maker);

        $this->expectException(InvalidTariffStatusTransitionException::class);
        $this->service->updateDraft($tariff, ['amount' => '90000.00'], $this->maker);
    }

    public function test_can_submit_draft_for_approval(): void
    {
        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MA,
            amount: '100000.00',
            effectiveFrom: '2026-01-01'
        );

        $tariff = $this->service->createDraft($dto, $this->maker);
        $submitted = $this->service->submitForApproval($tariff, $this->maker);

        $this->assertEquals(TariffStatus::PENDING_APPROVAL, $submitted->status);
    }

    public function test_maker_checker_approval_prevents_self_approval(): void
    {
        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MA,
            amount: '100000.00',
            effectiveFrom: '2026-01-01'
        );

        $tariff = $this->service->createDraft($dto, $this->maker);
        $this->service->submitForApproval($tariff, $this->maker);

        $this->expectException(TariffSelfApprovalException::class);
        $this->service->approve($tariff, $this->maker);
    }

    public function test_checker_can_approve_tariff(): void
    {
        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::SMA,
            amount: '120000.00',
            effectiveFrom: '2026-01-01'
        );

        $tariff = $this->service->createDraft($dto, $this->maker);
        $this->service->submitForApproval($tariff, $this->maker);

        $approved = $this->service->approve($tariff, $this->checker, 'SK-KEP-02/2026');

        $this->assertEquals(TariffStatus::APPROVED, $approved->status);
        $this->assertEquals($this->checker->id, $approved->approved_by);
        $this->assertNotNull($approved->approved_at);
        $this->assertEquals('SK-KEP-02/2026', $approved->sk_reference);
    }

    public function test_activation_requires_approved_status(): void
    {
        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::SMK,
            amount: '150000.00',
            effectiveFrom: '2026-01-01'
        );

        $tariff = $this->service->createDraft($dto, $this->maker);

        $this->expectException(TariffNotApprovedException::class);
        $this->service->activate($tariff, $this->checker);
    }

    public function test_can_activate_approved_tariff(): void
    {
        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::RA,
            amount: '35000.00',
            effectiveFrom: '2026-01-01'
        );

        $tariff = $this->service->createDraft($dto, $this->maker);
        $this->service->approve($tariff, $this->checker);

        $activated = $this->service->activate($tariff, $this->checker);

        $this->assertEquals(TariffStatus::ACTIVE, $activated->status);
        $this->assertEquals($this->checker->id, $activated->activated_by);
        $this->assertNotNull($activated->activated_at);
        $this->assertTrue($activated->isActive());
    }

    public function test_overlapping_active_tariffs_are_rejected(): void
    {
        // 1. Create and activate first tariff for MI: 2026-01-01 s/d null
        $dto1 = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MI,
            amount: '50000.00',
            effectiveFrom: '2026-01-01',
            effectiveTo: null
        );
        $tariff1 = $this->service->createDraft($dto1, $this->maker);
        $this->service->approve($tariff1, $this->checker);
