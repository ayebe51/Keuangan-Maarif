<?php

namespace Tests\Feature;

use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentReceiptApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $userA;

    private User $userB;

    private BankAccount $bankAccount;

    private Counterparty $school;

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

        $this->seed(CoaSeeder::class);

        $this->userA = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);
        $this->userA->assignRole(Role::ACCOUNTING_ADMIN);

        $this->userB = User::factory()->create([
            'organization_id' => $this->orgB->id,
            'is_active' => true,
        ]);
        $this->userB->assignRole(Role::ACCOUNTING_ADMIN);

        $this->bankAccount = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_number' => '1234567890',
            'bank_name' => 'Bank BRI',
            'account_name' => 'LP Ma\'arif NU PCNU Cilacap',
            'is_active' => true,
        ]);

        $this->school = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MI Ma\'arif Kroya',
            'code' => 'MI-KROYA-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    public function test_can_create_manual_payment_receipt_via_api(): void
    {
        Sanctum::actingAs($this->userA);

        // DEC-P214-02: Unverified manual bank_transfer without bank_transaction_id parks in REQUIRES_REVIEW
        $unverifiedPayload = [
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => 500000.00,
            'counterparty_id' => $this->school->id,
            'payment_method' => 'bank_transfer',
            'payer_name' => 'Bendahara MI Kroya',
            'description' => 'Klaim transfer menunggu verifikasi mutasi',
        ];

        $unverifiedRes = $this->postJson('/api/v1/payment-receipts', $unverifiedPayload);
        $unverifiedRes->assertStatus(201);
        $unverifiedRes->assertJsonPath('data.amount', '500000.00');
        $unverifiedRes->assertJsonPath('data.unallocated_amount', '500000.00');
        $unverifiedRes->assertJsonPath('data.status', PaymentReceiptStatus::REQUIRES_REVIEW->value);

        // Manual cash payment on TYPE_CASH account is immediately IDENTIFIED
        $cashAccount = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_number' => 'KAS-1110-API',
            'bank_name' => 'Kas Tunai',
            'account_name' => 'Kas Tunai LP Ma\'arif',
            'type' => BankAccount::TYPE_CASH,
            'is_active' => true,
        ]);

        $cashRes = $this->postJson('/api/v1/payment-receipts', [
            'bank_account_id' => $cashAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => 500000.00,
            'counterparty_id' => $this->school->id,
            'payment_method' => 'cash',
            'payer_name' => 'Bendahara MI Kroya',
            'description' => 'Pembayaran iuran tunai di kantor',
        ]);

        $cashRes->assertStatus(201);
        $cashRes->assertJsonPath('data.amount', '500000.00');
        $cashRes->assertJsonPath('data.unallocated_amount', '500000.00');
        $cashRes->assertJsonPath('data.status', PaymentReceiptStatus::IDENTIFIED->value);
    }

    public function test_can_create_payment_receipt_from_bank_transaction_via_api(): void
    {
        Sanctum::actingAs($this->userA);

        $bankTx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'transaction_date' => '2026-03-10',
            'direction' => BankTransactionDirection::IN,
            'amount' => '750000.00',
            'fingerprint' => 'fp-api-1',
            'status' => BankTransactionStatus::UNMATCHED,
            'description' => 'Setoran Iuran MI Kroya',
        ]);

        $payload = [
            'bank_transaction_id' => $bankTx->id,
            'counterparty_id' => $this->school->id,
        ];

        $response = $this->postJson('/api/v1/payment-receipts', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('data.amount', '750000.00');
        $response->assertJsonPath('data.bank_transaction_id', $bankTx->id);
    }

    public function test_cannot_create_duplicate_receipt_from_same_bank_tx_via_api(): void
    {
        Sanctum::actingAs($this->userA);

        $bankTx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'transaction_date' => '2026-03-10',
            'direction' => BankTransactionDirection::IN,
            'amount' => '750000.00',
            'fingerprint' => 'fp-api-2',
            'status' => BankTransactionStatus::UNMATCHED,
        ]);

        // First creation succeeds
        $this->postJson('/api/v1/payment-receipts', ['bank_transaction_id' => $bankTx->id])
            ->assertStatus(201);

        // Second creation rejected with 409 Conflict
        $this->postJson('/api/v1/payment-receipts', ['bank_transaction_id' => $bankTx->id])
            ->assertStatus(409);
    }

    public function test_can_list_payment_receipts_with_filters_via_api(): void
    {
        Sanctum::actingAs($this->userA);

        PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0001',
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->school->id,
            'receipt_date' => '2026-03-10',
            'amount' => '500000.00',
            'unallocated_amount' => '500000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
        ]);

        PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0002',
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-11',
            'amount' => '300000.00',
            'unallocated_amount' => '300000.00',
            'status' => PaymentReceiptStatus::RECEIVED,
        ]);

        $response = $this->getJson('/api/v1/payment-receipts?status=identified');

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.receipt_number', 'REC/LPM/1/2026/03/0001');
    }

    public function test_can_show_payment_receipt_details_via_api(): void
    {
        Sanctum::actingAs($this->userA);

        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0003',
            'bank_account_id' => $this->bankAccount->id,
            'counterparty_id' => $this->school->id,
            'receipt_date' => '2026-03-10',
            'amount' => '450000.00',
            'unallocated_amount' => '450000.00',
            'status' => PaymentReceiptStatus::IDENTIFIED,
        ]);

        $response = $this->getJson("/api/v1/payment-receipts/{$receipt->id}");

        $response->assertStatus(200);
        $response->assertJsonPath('data.id', $receipt->id);
        $response->assertJsonPath('data.receipt_number', 'REC/LPM/1/2026/03/0003');
    }

    public function test_can_mark_receipt_as_requiring_review_via_api(): void
    {
        Sanctum::actingAs($this->userA);

        $receipt = PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0004',
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '450000.00',
            'unallocated_amount' => '450000.00',
            'status' => PaymentReceiptStatus::RECEIVED,
        ]);

        $response = $this->postJson("/api/v1/payment-receipts/{$receipt->id}/mark-review", [
            'reason' => 'Pengirim tidak dikenal, butuh konfirmasi MWC',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.status', PaymentReceiptStatus::REQUIRES_REVIEW->value);
        $response->assertJsonPath('data.review_reason', 'Pengirim tidak dikenal, butuh konfirmasi MWC');
    }

    public function test_can_get_review_queue_via_api(): void
    {
        Sanctum::actingAs($this->userA);

        PaymentReceipt::create([
            'organization_id' => $this->orgA->id,
            'receipt_number' => 'REC/LPM/1/2026/03/0005',
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-10',
            'amount' => '450000.00',
            'unallocated_amount' => '450000.00',
            'status' => PaymentReceiptStatus::REQUIRES_REVIEW,
            'review_reason' => 'Ambigu',
        ]);

        $response = $this->getJson('/api/v1/payment-receipts/review-queue');

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.receipt_number', 'REC/LPM/1/2026/03/0005');
    }
}
