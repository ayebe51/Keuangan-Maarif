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
        $this->service->activate($tariff1, $this->checker);

        // 2. Create second tariff for MI: 2026-06-01 s/d null
        $dto2 = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MI,
            amount: '55000.00',
            effectiveFrom: '2026-06-01',
            effectiveTo: null
        );
        $tariff2 = $this->service->createDraft($dto2, $this->maker);
        $this->service->approve($tariff2, $this->checker);

        // Activating tariff2 while tariff1 is active and overlapping must throw OverlappingActiveTariffException
        $this->expectException(OverlappingActiveTariffException::class);
        $this->service->activate($tariff2, $this->checker);
    }

    public function test_non_overlapping_tariffs_can_both_be_active(): void
    {
        // 1. First period: 2026-01-01 s/d 2026-06-30
        $dto1 = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MI,
            amount: '50000.00',
            effectiveFrom: '2026-01-01',
            effectiveTo: '2026-06-30'
        );
        $tariff1 = $this->service->createDraft($dto1, $this->maker);
        $this->service->approve($tariff1, $this->checker);
        $this->service->activate($tariff1, $this->checker);

        // 2. Second period: 2026-07-01 s/d 2026-12-31 (does not overlap)
        $dto2 = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MI,
            amount: '55000.00',
            effectiveFrom: '2026-07-01',
            effectiveTo: '2026-12-31'
        );
        $tariff2 = $this->service->createDraft($dto2, $this->maker);
        $this->service->approve($tariff2, $this->checker);
        $activated2 = $this->service->activate($tariff2, $this->checker);

        $this->assertEquals(TariffStatus::ACTIVE, $activated2->status);

        // Also, different school level (MTS) can be active during the same period
        $dtoMts = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MTS,
            amount: '70000.00',
            effectiveFrom: '2026-01-01',
            effectiveTo: null
        );
        $tariffMts = $this->service->createDraft($dtoMts, $this->maker);
        $this->service->approve($tariffMts, $this->checker);
        $activatedMts = $this->service->activate($tariffMts, $this->checker);

        $this->assertEquals(TariffStatus::ACTIVE, $activatedMts->status);
    }

    public function test_can_expire_active_tariff(): void
    {
        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::RA,
            amount: '30000.00',
            effectiveFrom: '2026-01-01'
        );
        $tariff = $this->service->createDraft($dto, $this->maker);
        $this->service->approve($tariff, $this->checker);
        $this->service->activate($tariff, $this->checker);

        $expired = $this->service->expire($tariff, $this->checker, '2026-05-31');
        $this->assertEquals(TariffStatus::EXPIRED, $expired->status);
        $this->assertEquals('2026-05-31', $expired->effective_to->format('Y-m-d'));
    }

    public function test_can_cancel_tariff(): void
    {
        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::SMA,
            amount: '110000.00',
            effectiveFrom: '2026-01-01'
        );
        $tariff = $this->service->createDraft($dto, $this->maker);

        $cancelled = $this->service->cancel($tariff, $this->maker, 'Kesalahan penentuan jenjang');
        $this->assertEquals(TariffStatus::CANCELLED, $cancelled->status);
        $this->assertStringContainsString('Kesalahan penentuan jenjang', $cancelled->description);
    }

    public function test_negative_amount_throws_exception(): void
    {
        $this->expectException(InvalidTariffAmountException::class);
        new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MI,
            amount: '-5000.00',
            effectiveFrom: '2026-01-01'
        );
    }

    public function test_invalid_date_range_throws_exception(): void
    {
        $this->expectException(InvalidTariffEffectiveRangeException::class);
        new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MI,
            amount: '50000.00',
            effectiveFrom: '2026-06-01',
            effectiveTo: '2026-05-01'
        );
    }

    public function test_resolve_applicable_tariff_exact_match_precedence(): void
    {
        // Setup 1: Active tariff for ALL = 40,000
        $dtoAll = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::ALL,
            amount: '40000.00',
            effectiveFrom: '2026-01-01'
        );
        $tariffAll = $this->service->createDraft($dtoAll, $this->maker);
        $this->service->approve($tariffAll, $this->checker);
        $this->service->activate($tariffAll, $this->checker);

        // Setup 2: Specific active tariff for MI = 50,000
        $dtoMi = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MI,
            amount: '50000.00',
            effectiveFrom: '2026-01-01'
        );
        $tariffMi = $this->service->createDraft($dtoMi, $this->maker);
        $this->service->approve($tariffMi, $this->checker);
        $this->service->activate($tariffMi, $this->checker);

        // Resolving for MI should return specific MI tariff (50,000), not default ALL (40,000)
        $resolved = $this->service->resolveApplicableTariffOrFail($this->orgA->id, $this->billingType->id, SchoolLevel::MI, '2026-03-15');
        $this->assertEquals($tariffMi->id, $resolved->id);
        $this->assertEquals('50000.00', $resolved->amount);
    }

    public function test_resolve_applicable_tariff_fallback_to_all(): void
    {
        // Setup: Only active tariff for ALL = 45,000
        $dtoAll = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::ALL,
            amount: '45000.00',
            effectiveFrom: '2026-01-01'
        );
        $tariffAll = $this->service->createDraft($dtoAll, $this->maker);
        $this->service->approve($tariffAll, $this->checker);
        $this->service->activate($tariffAll, $this->checker);

        // Resolving for MTS (no specific tariff) should fallback to ALL
        $resolved = $this->service->resolveApplicableTariffOrFail($this->orgA->id, $this->billingType->id, SchoolLevel::MTS, '2026-03-15');
        $this->assertEquals($tariffAll->id, $resolved->id);
        $this->assertEquals('45000.00', $resolved->amount);
    }

    public function test_resolve_applicable_tariff_returns_null_when_outside_date_range(): void
    {
        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MA,
            amount: '80000.00',
            effectiveFrom: '2026-06-01',
            effectiveTo: '2026-12-31'
        );
        $tariff = $this->service->createDraft($dto, $this->maker);
        $this->service->approve($tariff, $this->checker);
        $this->service->activate($tariff, $this->checker);

        // Target date 2026-05-15 is before effective_from
        $this->assertNull($this->service->resolveApplicableTariff($this->orgA->id, $this->billingType->id, SchoolLevel::MA, '2026-05-15'));

        // Target date 2027-01-01 is after effective_to
        $this->assertNull($this->service->resolveApplicableTariff($this->orgA->id, $this->billingType->id, SchoolLevel::MA, '2027-01-01'));

        $this->expectException(NoApplicableTariffException::class);
        $this->service->resolveApplicableTariffOrFail($this->orgA->id, $this->billingType->id, SchoolLevel::MA, '2026-05-15');
    }

    public function test_non_retroactivity_preserves_historical_tariff(): void
    {
        // Tariff 2025: 40,000 (active for 2025-01-01 s/d 2025-12-31)
        $dto2025 = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::SMP,
            amount: '40000.00',
            effectiveFrom: '2025-01-01',
            effectiveTo: '2025-12-31'
        );
        $t2025 = $this->service->createDraft($dto2025, $this->maker);
        $this->service->approve($t2025, $this->checker);
        $this->service->activate($t2025, $this->checker);

        // Tariff 2026: 50,000 (active for 2026-01-01 s/d null)
        $dto2026 = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::SMP,
            amount: '50000.00',
            effectiveFrom: '2026-01-01',
            effectiveTo: null
        );
        $t2026 = $this->service->createDraft($dto2026, $this->maker);
        $this->service->approve($t2026, $this->checker);
        $this->service->activate($t2026, $this->checker);

        // Historical query on 2025-08-10 MUST resolve to 2025 tariff (40,000)
        $historical = $this->service->resolveApplicableTariffOrFail($this->orgA->id, $this->billingType->id, SchoolLevel::SMP, '2025-08-10');
        $this->assertEquals($t2025->id, $historical->id);
        $this->assertEquals('40000.00', $historical->amount);

        // Current query on 2026-03-01 MUST resolve to 2026 tariff (50,000)
        $current = $this->service->resolveApplicableTariffOrFail($this->orgA->id, $this->billingType->id, SchoolLevel::SMP, '2026-03-01');
        $this->assertEquals($t2026->id, $current->id);
        $this->assertEquals('50000.00', $current->amount);
    }

    public function test_ambiguous_tariffs_throw_ambiguity_exception(): void
    {
        // Manually force two active tariffs for the exact same criteria
        TariffVersion::create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingType->id,
            'school_level' => SchoolLevel::MI->value,
            'amount' => '50000.00',
            'effective_from' => '2026-01-01',
            'version' => 1,
            'status' => TariffStatus::ACTIVE->value,
        ]);

        TariffVersion::create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingType->id,
            'school_level' => SchoolLevel::MI->value,
            'amount' => '55000.00',
            'effective_from' => '2026-01-01',
            'version' => 2,
            'status' => TariffStatus::ACTIVE->value,
        ]);

        $this->expectException(TariffAmbiguityException::class);
        $this->service->resolveApplicableTariff($this->orgA->id, $this->billingType->id, SchoolLevel::MI, '2026-03-01');
    }

    public function test_cross_tenant_isolation_is_enforced(): void
    {
        TenantContext::setTenantId($this->orgB->id);

        $dto = new TariffVersionDTO(
            organizationId: $this->orgA->id,
            billingTypeId: $this->billingType->id,
            schoolLevel: SchoolLevel::MI,
            amount: '50000.00',
            effectiveFrom: '2026-01-01'
        );

        $this->expectException(CrossTenantViolationException::class);
        $this->service->createDraft($dto, $this->maker);
    }
}
