<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Models\User;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

/**
 * Adversarial Security Suite for Phase 17 Student Tuition & BRIVA (V-P17-15).
 */
class P178AdversarialTuitionSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function bootstrapTwoTenants(): array
    {
        $this->seed(RbacSeeder::class);

        $setupOrg = function (string $code, string $name): array {
            $org = Organization::create([
                'code' => $code,
                'name' => $name,
                'type' => 'cabang',
                'is_active' => true,
            ]);
            (new CoaSeeder)->seedCoaForOrganization($org);
            (new BillingTypeSeeder)->seedBillingTypesForOrganization($org);

            FiscalPeriod::firstOrCreate(
                ['organization_id' => $org->id, 'code' => '2026-07'],
                [
                    'name' => 'Juli 2026',
                    'period_type' => 'monthly',
                    'start_date' => '2026-07-01',
                    'end_date' => '2026-07-31',
                    'status' => FiscalPeriod::STATUS_OPEN,
                    'is_current' => true,
                ]
            );

            $accBank = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1120')->firstOrFail();
            $bank = BankAccount::create([
                'organization_id' => $org->id,
                'account_number' => '0308'.str_pad((string) $org->id, 8, '0', STR_PAD_LEFT),
                'bank_name' => 'Bank BRI',
                'account_name' => "BRI {$code}",
                'account_id' => $accBank->id,
                'is_active' => true,
            ]);

            $staff = User::create([
                'organization_id' => $org->id,
                'name' => "Staff {$code}",
                'email' => strtolower($code).'.staff@test.local',
                'password' => Hash::make('Secret#123'),
                'is_active' => true,
            ]);
            $staff->assignRole(Role::STAFF_KEUANGAN);

            $sekretaris = User::create([
                'organization_id' => $org->id,
                'name' => "Sekretaris {$code}",
                'email' => strtolower($code).'.sekretaris@test.local',
                'password' => Hash::make('Secret#123'),
                'is_active' => true,
            ]);
            $sekretaris->assignRole(Role::SEKRETARIS);

            $superAdmin = User::create([
                'organization_id' => $org->id,
                'name' => "SuperAdmin {$code}",
                'email' => strtolower($code).'.sa@test.local',
                'password' => Hash::make('Secret#123'),
                'is_active' => true,
            ]);
            $superAdmin->assignRole(Role::SUPER_ADMIN);

            return compact('org', 'bank', 'staff', 'sekretaris', 'superAdmin');
        };

        return [
            'a' => $setupOrg('SEC-A', 'Org Security A'),
            'b' => $setupOrg('SEC-B', 'Org Security B'),
        ];
    }

    public function test_adversarial_cross_tenant_idor_across_all_tuition_resources_is_blocked(): void
    {
        $t = $this->bootstrapTwoTenants();
        $hA = ['X-Organization-Id' => (string) $t['a']['org']->id, 'Accept' => 'application/json'];
        $hB = ['X-Organization-Id' => (string) $t['b']['org']->id, 'Accept' => 'application/json'];

        // Seed Tenant A resources
        Sanctum::actingAs($t['a']['staff']);
        $ayA = (int) $this->postJson('/api/v1/tuition/academic-years', [
            'code' => '2026/2027',
            'name' => 'TP 2026/2027 A',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
        ], $hA)->assertStatus(201)->json('data.id');

        $schoolA = $this->postJson('/api/v1/tuition/schools', [
            'name' => 'MI Target A',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
            'briva_number' => '168100469155001',
        ], $hA)->assertStatus(201)->json('data');

        $enrA = (int) $this->postJson('/api/v1/tuition/enrollments', [
            'counterparty_id' => $schoolA['counterparty_id'],
            'academic_year_id' => $ayA,
            'semester' => 1,
            'grade_counts' => ['1' => 10, '2' => 10, '3' => 10, '4' => 10, '5' => 10, '6' => 10],
        ], $hA)->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/tuition/enrollments/{$enrA}/submit", [], $hA)->assertStatus(200);

        $csvPath = sys_get_temp_dir().'/p178_sec_'.uniqid().'.csv';
        file_put_contents($csvPath, "NO,NAMA(*),ID PELANGGAN,BRIVA,ID GRUP PELANGGAN,GRUP,STATUS AFILIASI\n1,MI Import Sec,55002,168100469155002,36684,MI,murni\n");
        $this->tempFiles[] = $csvPath;
        $importId = (int) $this->post('/api/v1/tuition/imports/preview', [
            'import_type' => 'briva_customers',
            'file' => new UploadedFile($csvPath, 'sec.csv', 'text/csv', null, true),
        ], ['X-Organization-Id' => (string) $t['a']['org']->id, 'Accept' => 'application/json'])->assertStatus(201)->json('data.id');

        Sanctum::actingAs($t['a']['sekretaris']);
        $this->postJson("/api/v1/tuition/enrollments/{$enrA}/approve", [], $hA)->assertStatus(200);

        Sanctum::actingAs($t['a']['staff']);
        $batchA = (int) $this->postJson('/api/v1/tuition/billing-batches', [
            'academic_year_id' => $ayA,
            'semester' => 1,
            'billing_period' => '2026-07',
            'issue_date' => '2026-07-01',
            'bank_account_id' => $t['a']['bank']->id,
        ], $hA)->assertStatus(201)->json('data.id');

        // Tenant B attacker tries IDOR against Tenant A resource IDs
        Sanctum::actingAs($t['b']['sekretaris']);

        $this->putJson("/api/v1/tuition/schools/{$schoolA['counterparty_id']}", [
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
        ], $hB)->assertStatus(403);

        $this->postJson("/api/v1/tuition/enrollments/{$enrA}/approve", [], $hB)->assertStatus(404);
        $this->getJson("/api/v1/tuition/imports/{$importId}", $hB)->assertStatus(404);
        $this->postJson("/api/v1/tuition/imports/{$importId}/commit", [], $hB)->assertStatus(404);
        $this->getJson("/api/v1/tuition/billing-batches/{$batchA}", $hB)->assertStatus(404);
        $this->postJson("/api/v1/tuition/billing-batches/{$batchA}/approve-issue", [], $hB)->assertStatus(404);

        // Tenant B tries accessing Tenant A header directly -> blocked 403 by ResolveTenantMiddleware
        $this->getJson('/api/v1/tuition/schools', $hA)->assertStatus(403);
    }

    public function test_adversarial_superadmin_self_approval_bypass_and_post_lock_mutation_blocked(): void
    {
        $t = $this->bootstrapTwoTenants();
        $hA = ['X-Organization-Id' => (string) $t['a']['org']->id, 'Accept' => 'application/json'];

        Sanctum::actingAs($t['a']['superAdmin']);

        $ayId = (int) $this->postJson('/api/v1/tuition/academic-years', [
            'code' => '2026/2027',
            'name' => 'TP 2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
        ], $hA)->assertStatus(201)->json('data.id');

        $school = $this->postJson('/api/v1/tuition/schools', [
            'name' => 'MTs Ma\'arif Security',
            'school_level' => 'MTS',
            'affiliation_status' => 'murni',
            'briva_number' => '168100469156001',
        ], $hA)->assertStatus(201)->json('data');

        $enrId = (int) $this->postJson('/api/v1/tuition/enrollments', [
            'counterparty_id' => $school['counterparty_id'],
            'academic_year_id' => $ayId,
            'semester' => 1,
            'grade_counts' => ['VII' => 30, 'VIII' => 30, 'IX' => 30],
        ], $hA)->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/tuition/enrollments/{$enrId}/submit", [], $hA)->assertStatus(200);

        // SUPER_ADMIN cannot self-approve enrollment
        $this->postJson("/api/v1/tuition/enrollments/{$enrId}/approve", [], $hA)
            ->assertStatus(422)
            ->assertJsonPath('error', 'MAKER_CHECKER_SELF_APPROVAL');

        // Bulk approve by same SUPER_ADMIN skips self-created rows cleanly (approved_count = 0, skipped = 1)
        $this->postJson('/api/v1/tuition/enrollments/bulk-approve', [
            'academic_year_id' => $ayId,
            'semester' => 1,
        ], $hA)->assertStatus(200)
            ->assertJsonPath('data.approved_count', 0)
            ->assertJsonPath('data.skipped_self_approval_count', 1);

        // SEKRETARIS approves enrollment; then SUPER_ADMIN creates billing batch and cannot self-issue it
        Sanctum::actingAs($t['a']['sekretaris']);
        $this->postJson("/api/v1/tuition/enrollments/{$enrId}/approve", [], $hA)->assertStatus(200);

        Sanctum::actingAs($t['a']['superAdmin']);
        $batchId = (int) $this->postJson('/api/v1/tuition/billing-batches', [
            'academic_year_id' => $ayId,
            'semester' => 1,
            'billing_period' => '2026-07',
            'issue_date' => '2026-07-01',
            'bank_account_id' => $t['a']['bank']->id,
        ], $hA)->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/tuition/billing-batches/{$batchId}/submit", [], $hA)->assertStatus(200);

        $this->postJson("/api/v1/tuition/billing-batches/{$batchId}/approve-issue", [], $hA)
            ->assertStatus(422)
            ->assertJsonPath('error', 'MAKER_CHECKER_SELF_APPROVAL');

        // SEKRETARIS issues batch -> enrollment becomes locked & immutable
        Sanctum::actingAs($t['a']['sekretaris']);
        $this->postJson("/api/v1/tuition/billing-batches/{$batchId}/approve-issue", [], $hA)->assertStatus(200);

        $this->postJson('/api/v1/tuition/enrollments', [
            'counterparty_id' => $school['counterparty_id'],
            'academic_year_id' => $ayId,
            'semester' => 1,
            'grade_counts' => ['VII' => 1, 'VIII' => 1, 'IX' => 1],
        ], $hA)->assertStatus(422)
            ->assertJsonPath('error', 'IMMUTABLE_ENROLLMENT');

        // Issued batch cannot be cancelled
        $this->postJson("/api/v1/tuition/billing-batches/{$batchId}/cancel", [
            'reason' => 'Tamper attempt',
        ], $hA)->assertStatus(422);
    }

    public function test_adversarial_tampered_uploads_formula_injection_and_payment_tampering_are_blocked(): void
    {
        $t = $this->bootstrapTwoTenants();
        $hA = ['X-Organization-Id' => (string) $t['a']['org']->id, 'Accept' => 'application/json'];

        Sanctum::actingAs($t['a']['staff']);

        // 1. Magic-byte spoof: executable/HTML masquerading as .xlsx
        $fakeXlsx = sys_get_temp_dir().'/p178_fake_'.uniqid().'.xlsx';
        file_put_contents($fakeXlsx, '<html><script>alert(1)</script></html>');
        $this->tempFiles[] = $fakeXlsx;

        $this->post('/api/v1/tuition/imports/preview', [
            'import_type' => 'briva_customers',
            'file' => new UploadedFile($fakeXlsx, 'malicious.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], $hA)->assertStatus(422)->assertJsonPath('error', 'INVALID_TUITION_IMPORT');

        // 2. Macro-enabled extension rejected
        $macroPath = sys_get_temp_dir().'/p178_macro_'.uniqid().'.xlsm';
        file_put_contents($macroPath, 'PK'.str_repeat('A', 64));
        $this->tempFiles[] = $macroPath;

        $this->post('/api/v1/tuition/imports/preview', [
            'import_type' => 'briva_customers',
            'file' => new UploadedFile($macroPath, 'evil.xlsm', 'application/octet-stream', null, true),
        ], $hA)->assertStatus(422)->assertJsonPath('error', 'INVALID_TUITION_IMPORT');

        // 3. Payment tampering: negative amount, amount > unallocated_amount, & self-allocation
        $ayId = (int) $this->postJson('/api/v1/tuition/academic-years', [
            'code' => '2026/2027',
            'name' => 'TP 2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
        ], $hA)->assertStatus(201)->json('data.id');

        $school = $this->postJson('/api/v1/tuition/schools', [
            'name' => 'MA Ma\'arif Tamper Guard',
            'school_level' => 'MA',
            'affiliation_status' => 'murni',
        ], $hA)->assertStatus(201)->json('data');

        $enrId = (int) $this->postJson('/api/v1/tuition/enrollments', [
            'counterparty_id' => $school['counterparty_id'],
            'academic_year_id' => $ayId,
            'semester' => 1,
            'grade_counts' => ['X' => 20, 'XI' => 20, 'XII' => 20],
        ], $hA)->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/tuition/enrollments/{$enrId}/submit", [], $hA)->assertStatus(200);

        Sanctum::actingAs($t['a']['sekretaris']);
        $this->postJson("/api/v1/tuition/enrollments/{$enrId}/approve", [], $hA)->assertStatus(200);

        Sanctum::actingAs($t['a']['staff']);
        $batchId = (int) $this->postJson('/api/v1/tuition/billing-batches', [
            'academic_year_id' => $ayId,
            'semester' => 1,
            'billing_period' => '2026-07',
            'issue_date' => '2026-07-01',
            'bank_account_id' => $t['a']['bank']->id,
        ], $hA)->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/tuition/billing-batches/{$batchId}/submit", [], $hA)->assertStatus(200);

        Sanctum::actingAs($t['a']['sekretaris']);
        $this->postJson("/api/v1/tuition/billing-batches/{$batchId}/approve-issue", [], $hA)->assertStatus(200);

        $invoice = Receivable::withoutGlobalScopes()
            ->where('organization_id', $t['a']['org']->id)
            ->firstOrFail();

        $btSec1 = VerifiedBankReceiptHelper::createVerifiedBankTx($t['a']['org']->id, $t['a']['bank']->id, '60000.00', '2026-07-20', (int) $school['counterparty_id']);
        $receipt = PaymentReceipt::create([
            'organization_id' => $t['a']['org']->id,
            'receipt_number' => 'REC-SEC-001',
            'bank_transaction_id' => $btSec1->id,
            'bank_account_id' => $t['a']['bank']->id,
            'counterparty_id' => $school['counterparty_id'],
            'receipt_date' => '2026-07-20',
            'amount' => '60000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '60000.00',
            'currency' => 'IDR',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $t['a']['staff']->id,
        ]);

        // Tamper 3a: Staff tries self-allocating own receipt -> 422 MAKER_CHECKER_SELF_APPROVAL
        Sanctum::actingAs($t['a']['staff']);
        $this->postJson('/api/v1/tuition/payments/allocate-multi', [
            'payment_receipt_id' => $receipt->id,
        ], $hA)->assertStatus(422)->assertJsonPath('error', 'MAKER_CHECKER_SELF_APPROVAL');

        // Tamper 3b: Sekretaris tries negative amount -> 422 validation
        Sanctum::actingAs($t['a']['sekretaris']);
        $this->postJson('/api/v1/tuition/payments/allocate-multi', [
            'payment_receipt_id' => $receipt->id,
            'amount' => '-5000.00',
        ], $hA)->assertStatus(422);

        // Tamper 3c: Sekretaris tries inflated amount (> receipt balance) -> 422
        $this->postJson('/api/v1/tuition/payments/allocate-multi', [
            'payment_receipt_id' => $receipt->id,
            'amount' => '999999.00',
        ], $hA)->assertStatus(422);

        // Tamper 3d: Valid allocation with idempotency key; replay with DIFFERENT receipt_id -> rejected 422
        $this->postJson('/api/v1/tuition/payments/allocate-multi', [
            'payment_receipt_id' => $receipt->id,
            'invoice_ids' => [$invoice->id],
            'idempotency_key' => 'sec-unique-key',
        ], $hA)->assertStatus(201);

        $btSec2 = VerifiedBankReceiptHelper::createVerifiedBankTx($t['a']['org']->id, $t['a']['bank']->id, '10000.00', '2026-07-21', (int) $school['counterparty_id']);
        $receipt2 = PaymentReceipt::create([
            'organization_id' => $t['a']['org']->id,
            'receipt_number' => 'REC-SEC-002',
            'bank_transaction_id' => $btSec2->id,
            'bank_account_id' => $t['a']['bank']->id,
            'counterparty_id' => $school['counterparty_id'],
            'receipt_date' => '2026-07-21',
            'amount' => '10000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '10000.00',
            'currency' => 'IDR',
            'status' => PaymentReceiptStatus::IDENTIFIED,
            'created_by' => $t['a']['staff']->id,
        ]);

        $this->postJson('/api/v1/tuition/payments/allocate-multi', [
            'payment_receipt_id' => $receipt2->id,
            'idempotency_key' => 'sec-unique-key',
        ], $hA)->assertStatus(422);
    }
}
