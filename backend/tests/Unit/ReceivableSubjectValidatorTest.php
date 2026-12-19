<?php

namespace Tests\Unit;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Exceptions\InactiveReceivableSubjectException;
use App\Domain\Receivable\Exceptions\InvalidReceivableSubjectException;
use App\Domain\Receivable\Services\ReceivableSubjectValidator;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceivableSubjectValidatorTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private ReceivableSubjectValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::setTenantId(null);

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->orgA = Organization::first();
        $this->orgB = Organization::where('id', '!=', $this->orgA->id)->first() ?? Organization::create([
            'name' => 'Organisasi B',
            'code' => 'ORG-B',
            'is_active' => true,
        ]);

        $this->validator = new ReceivableSubjectValidator;
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    public function test_valid_school_counterparty_passes_validation(): void
    {
        $school = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => 'MI-DARWATA-01',
            'name' => 'MI Darwata Sindangbarang',
            'is_active' => true,
        ]);

        $validated = $this->validator->validate($school, $this->orgA->id);

        $this->assertEquals($school->id, $validated->id);
        $this->assertTrue($this->validator->isValidSchool($school->id, $this->orgA->id));
    }

    public function test_non_school_role_throws_invalid_subject_exception(): void
    {
        $vendor = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'role' => Counterparty::ROLE_VENDOR,
            'code' => 'VEND-ATK-01',
            'name' => 'Toko ATK Berkah',
            'is_active' => true,
        ]);

        $this->expectException(InvalidReceivableSubjectException::class);
        $this->validator->validate($vendor, $this->orgA->id);
    }

    public function test_inactive_school_throws_inactive_subject_exception(): void
    {
        $inactiveSchool = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => 'MI-TUTUP-01',
            'name' => 'MI Ma\'arif Nonaktif',
            'is_active' => false,
        ]);

        $this->expectException(InactiveReceivableSubjectException::class);
        $this->validator->validate($inactiveSchool, $this->orgA->id);
    }

    public function test_cross_tenant_school_throws_cross_tenant_violation_exception(): void
    {
        $schoolB = Counterparty::create([
            'organization_id' => $this->orgB->id,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => 'MI-ORGB-01',
            'name' => 'MI Cabang Tetangga',
            'is_active' => true,
        ]);

        $this->expectException(CrossTenantViolationException::class);
        $this->validator->validate($schoolB, $this->orgA->id);
    }

    public function test_non_existent_subject_throws_invalid_subject_exception(): void
    {
        $this->expectException(InvalidReceivableSubjectException::class);
        $this->validator->validate(999999, $this->orgA->id);
    }

    public function test_is_valid_school_returns_false_for_invalid_cases(): void
    {
        $this->assertFalse($this->validator->isValidSchool(999999, $this->orgA->id));
    }
}
