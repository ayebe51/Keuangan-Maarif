<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\StaffBadgeStatus;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Models\StaffProfile;
use App\Domain\Payroll\Services\StaffBadgeService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class P192BadgeAndPdfTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $maker;

    private StaffProfile $staff;

    private StaffBadgeService $service;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->org = Organization::create([
            'code' => 'P192-ORG',
            'name' => "LP Ma'arif Uji P19.2",
            'type' => 'cabang',
            'is_active' => true,
        ]);

        $this->maker = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Maker P19.2',
            'email' => 'maker.p192@example.org',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);

        $cp = Counterparty::create([
            'organization_id' => $this->org->id,
            'role' => 'internal',
            'code' => 'STF-192',
            'name' => 'Siti Rohmah',
            'is_active' => true,
        ]);

        $this->staff = StaffProfile::create([
            'organization_id' => $this->org->id,
            'counterparty_id' => $cp->id,
            'employee_code' => 'NIP-192',
            'full_name' => 'Siti Rohmah',
            'position_title' => 'Staf Administrasi',
            'unit_name' => 'Sekretariat PCNU',
            'employment_type' => 'tetap',
            'join_date' => '2025-01-01',
            'work_days_per_week' => 5,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);

        $this->service = app(StaffBadgeService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_issue_badge_auto_revokes_previous_active_badge_and_verifies_hmac(): void
    {
        $v1 = $this->service->issueBadge($this->staff, $this->maker);
        $this->assertSame(1, $v1->badge_version);
        $this->assertSame(StaffBadgeStatus::ACTIVE, $v1->status);
        $this->assertStringStartsWith('BDG-', $v1->badge_uid);

        $payloadV1 = $this->service->buildQrPayload($v1);
        $this->assertStringStartsWith('MAARIF1|'.$v1->badge_uid.'|', $payloadV1);
        $verified = $this->service->verifyQrPayloadOrFail($this->org->id, $payloadV1);
        $this->assertSame($v1->id, $verified->id);

        // Issue replacement v2 -> v1 must be revoked automatically
        $v2 = $this->service->issueBadge($this->staff, $this->maker);
        $this->assertSame(2, $v2->badge_version);
        $this->assertSame(StaffBadgeStatus::ACTIVE, $v2->status);

        $v1->refresh();
        $this->assertSame(StaffBadgeStatus::REVOKED, $v1->status);
        $this->assertNotNull($v1->revoked_at);

        // Old v1 QR payload is rejected as REVOKED_BADGE
        $inspectOld = $this->service->inspectQrPayload($this->org->id, $payloadV1);
        $this->assertFalse($inspectOld['valid']);
        $this->assertSame('REVOKED_BADGE', $inspectOld['reason']);

        // Tampered HMAC is rejected as BADGE_HMAC_INVALID
        $payloadV2 = $this->service->buildQrPayload($v2);
        $tampered = substr($payloadV2, 0, -4).'0000';
        $inspectTampered = $this->service->inspectQrPayload($this->org->id, $tampered);
        $this->assertFalse($inspectTampered['valid']);
        $this->assertSame('BADGE_HMAC_INVALID', $inspectTampered['reason']);

        $this->expectException(InvalidPayrollWorkflowException::class);
        $this->service->verifyQrPayloadOrFail($this->org->id, $tampered);
    }

    public function test_badge_generates_offline_png_qr_and_valid_pdf_card(): void
    {
        $badge = $this->service->issueBadge($this->staff, $this->maker);

        $dataUri = $this->service->renderBadgeQrPngDataUri($badge);
        $this->assertStringStartsWith('data:image/png;base64,', $dataUri);

        $response = $this->service->renderBadgeCardPdf($badge);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());

        // Revoked badge cannot be printed
        $revoked = $this->service->revokeBadge($badge, $this->maker, 'Kartu hilang');
        $this->assertSame(StaffBadgeStatus::REVOKED, $revoked->status);

        $this->expectException(InvalidPayrollWorkflowException::class);
        $this->service->renderBadgeCardPdf($revoked);
    }

    public function test_cross_tenant_badge_inspection_is_blocked(): void
    {
        $otherOrg = Organization::create([
            'code' => 'P192-OTHER',
            'name' => 'Org Lain',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        $badge = $this->service->issueBadge($this->staff, $this->maker);

        TenantContext::setTenantId($otherOrg->id);
        $this->expectException(CrossTenantViolationException::class);
        $this->service->buildQrPayload($badge);
    }
}
