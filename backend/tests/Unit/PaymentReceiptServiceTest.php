<?php

namespace Tests\Unit;

use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\PaymentMethod;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\DuplicatePaymentSourceException;
use App\Domain\Receivable\Exceptions\InvalidReceivableSubjectException;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Services\PaymentReceiptNumberGenerator;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Domain\Receivable\Services\ReceivableSubjectValidator;
use App\Models\User;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

class PaymentReceiptServiceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $user;

    private BankAccount $bankAccount;

    private Counterparty $school;

    private PaymentReceiptService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);

        $this->orgA = Organization::first();
        $this->orgB = Organization::where('id', '!=', $this->orgA->id)->first() ?? Organization::create([
            'name' => 'Organisasi B',
            'code' => 'ORG-B',
            'is_active' => true,
        ]);

        $this->user = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);

        $this->bankAccount = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_number' => '1234567890',
            'bank_name' => 'Bank BRI',
            'account_name' => 'LP Ma\'arif NU PCNU Cilacap',
            'is_active' => true,
        ]);

        $this->school = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MI Ma\'arif 01 Kesugihan',
            'code' => 'MI-KSG-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        TenantContext::setTenantId($this->orgA->id);

        $this->service = new PaymentReceiptService(
            new PaymentReceiptNumberGenerator,
            new ReceivableSubjectValidator
        );
    }

    public function test_can_register_receipt_from_bank_transaction(): void
    {
        $bankTx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'transaction_date' => '2026-03-10',
            'direction' => BankTransactionDirection::IN,
            'amount' => '850000.00',
            'fingerprint' => 'fp-1',
            'status' => BankTransactionStatus::UNMATCHED,
            'description' => 'Transfer Pembayaran Iuran MI Kesugihan',
            'raw_counterparty_name' => 'MI Kesugihan',
            'counterparty_id' => $this->school->id,
        ]);

        $receipt = $this->service->registerFromBankTransaction($bankTx->id, $this->user);

        $this->assertInstanceOf(PaymentReceipt::class, $receipt);
        $this->assertEquals($this->orgA->id, $receipt->organization_id);
        $this->assertEquals($bankTx->id, $receipt->bank_transaction_id);
        $this->assertEquals('850000.00', (string) $receipt->amount);
        $this->assertEquals('850000.00', (string) $receipt->unallocated_amount);
        $this->assertEquals(PaymentReceiptStatus::IDENTIFIED, $receipt->status);
        $this->assertEquals($this->school->id, $receipt->counterparty_id);
        $this->assertStringStartsWith("REC/LPM/{$this->orgA->id}/2026/03/", $receipt->receipt_number);
    }

    public function test_cannot_register_duplicate_receipt_from_same_bank_transaction(): void
    {
        $bankTx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'transaction_date' => '2026-03-10',
            'direction' => BankTransactionDirection::IN,
            'amount' => '500000.00',
            'fingerprint' => 'fp-2',
            'status' => BankTransactionStatus::UNMATCHED,
        ]);

        $this->service->registerFromBankTransaction($bankTx->id, $this->user);

        $this->expectException(DuplicatePaymentSourceException::class);
        $this->service->registerFromBankTransaction($bankTx->id, $this->user);
    }

    public function test_rejects_cash_out_transaction_as_payment_receipt(): void
    {
        $bankTx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'transaction_date' => '2026-03-10',
            'direction' => BankTransactionDirection::OUT,
            'amount' => '200000.00',
            'fingerprint' => 'fp-3',
            'status' => BankTransactionStatus::UNMATCHED,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->service->registerFromBankTransaction($bankTx->id, $this->user);
    }

    public function test_can_register_manual_payment_receipt(): void
    {
        $cashAccount = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_number' => 'KAS-TUNAI-01',
            'bank_name' => 'Kas Tunai',
            'account_name' => 'Kas Tunai Kantor LP Ma\'arif',
            'type' => BankAccount::TYPE_CASH,
            'is_active' => true,
        ]);

        $dto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $cashAccount->id,
            'receipt_date' => '2026-03-15',
            'amount' => '1200000.00',
            'counterparty_id' => $this->school->id,
            'payment_method' => PaymentMethod::CASH->value,
            'payer_name' => 'Bendahara MI Kesugihan',
            'description' => 'Pembayaran tunai di kantor cabang',
        ]);

        $receipt = $this->service->registerManual($dto, $this->user);

        $this->assertInstanceOf(PaymentReceipt::class, $receipt);
        $this->assertEquals('1200000.00', (string) $receipt->amount);
        $this->assertEquals(PaymentMethod::CASH, $receipt->payment_method);
        $this->assertEquals(PaymentReceiptStatus::IDENTIFIED, $receipt->status);
    }

    public function test_validates_counterparty_school_role_on_manual_receipt(): void
    {
        $vendor = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Toko Buku Mitra',
            'code' => 'VND-TB-01',
            'role' => Counterparty::ROLE_VENDOR,
            'is_active' => true,
        ]);

        $dto = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-15',
            'amount' => '500000.00',
            'counterparty_id' => $vendor->id,
        ]);

        $this->expectException(InvalidReceivableSubjectException::class);
        $this->service->registerManual($dto, $this->user);
    }

    public function test_can_mark_payment_receipt_as_requiring_review(): void
    {
        $receipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->service,
            $this->orgA->id,
            $this->bankAccount->id,
            '300000.00',
            '2026-03-15',
            $this->user
        );
        $this->assertEquals(PaymentReceiptStatus::RECEIVED, $receipt->status);

        $reviewed = $this->service->markRequiresReview($receipt, 'Transfer anonim tanpa berita', $this->user);

        $this->assertEquals(PaymentReceiptStatus::REQUIRES_REVIEW, $reviewed->status);
        $this->assertEquals('Transfer anonim tanpa berita', $reviewed->review_reason);
    }

    public function test_can_query_payment_receipt_review_queue(): void
    {
        $dto1 = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-15',
            'amount' => '300000.00',
        ]);
        $dto2 = RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'receipt_date' => '2026-03-16',
            'amount' => '400000.00',
        ]);

        $r1 = $this->service->registerManual($dto1, $this->user);
        $r2 = $this->service->registerManual($dto2, $this->user);

        $this->service->markRequiresReview($r1, 'Ambigu 1', $this->user);
        $this->service->markRequiresReview($r2, 'Ambigu 2', $this->user);

        $queue = $this->service->getReviewQueue($this->orgA->id);

        $this->assertCount(2, $queue);
        $this->assertTrue($queue->contains('id', $r1->id));
        $this->assertTrue($queue->contains('id', $r2->id));
    }

    public function test_cross_tenant_bank_transaction_rejected(): void
    {
        TenantContext::setTenantId($this->orgB->id);
        $bankTxB = BankTransaction::create([
            'organization_id' => $this->orgB->id,
            'bank_account_id' => $this->bankAccount->id,
            'transaction_date' => '2026-03-10',
            'direction' => BankTransactionDirection::IN,
            'amount' => '100000.00',
            'fingerprint' => 'fp-4',
            'status' => BankTransactionStatus::UNMATCHED,
        ]);

        TenantContext::setTenantId($this->orgA->id);

        $this->expectException(CrossTenantViolationException::class);
        $this->service->registerFromBankTransaction($bankTxB->id, $this->user);
    }
}
