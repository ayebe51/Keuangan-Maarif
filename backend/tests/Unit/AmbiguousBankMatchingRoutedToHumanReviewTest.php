<?php

namespace Tests\Unit;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Counterparty\Models\CounterpartyAlias;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\ReceivableBankMatchingService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AmbiguousBankMatchingRoutedToHumanReviewTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $maker;

    private User $checker;

    private BankAccount $bankAccount;

    private Counterparty $schoolA;

    private Counterparty $schoolB;

    private BillingType $billingType;

    private FiscalPeriod $periodMar;

    private Account $accRec;

    private InvoiceService $invoiceService;

    private ReceivableBankMatchingService $matchingService;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::setTenantId(null);

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);

        $this->org = Organization::first();

        $this->maker = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
        $this->maker->assignRole(Role::ACCOUNTING_OPERATOR);

        $this->checker = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
        $this->checker->assignRole(Role::APPROVER);

        $accBank = Account::where('organization_id', $this->org->id)->where('code', '1120')->firstOrFail();
        $this->accRec = Account::where('organization_id', $this->org->id)->where('code', '1210')->firstOrFail();
        $accRev = Account::where('organization_id', $this->org->id)->where('code', '4100')->firstOrFail();

        $this->bankAccount = BankAccount::create([
            'organization_id' => $this->org->id,
            'account_number' => '030801000123456',
            'bank_name' => 'Bank BRI',
            'account_name' => 'BRI Giro 308',
            'account_id' => $accBank->id,
            'is_active' => true,
        ]);

        $this->schoolA = Counterparty::create([
            'organization_id' => $this->org->id,
            'name' => 'MI Ma\'arif 01 Kroya',
            'code' => 'MI-KRY-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->schoolB = Counterparty::create([
            'organization_id' => $this->org->id,
            'name' => 'MTs Ma\'arif 02 Cilacap',
            'code' => 'MTS-CLP-02',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        CounterpartyAlias::create([
            'organization_id' => $this->org->id,
            'counterparty_id' => $this->schoolA->id,
            'alias_name' => 'MI MAARIF KROYA 1',
            'source' => CounterpartyAlias::SOURCE_MANUAL,
            'is_active' => true,
        ]);

        $this->periodMar = FiscalPeriod::where('organization_id', $this->org->id)
            ->where('code', '2026-03')
            ->firstOrFail();

        $this->billingType = BillingType::create([
            'organization_id' => $this->org->id,
            'code' => 'IURAN_RUTIN',
            'name' => 'Iuran Rutin',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $accRev->id,
            'receivable_account_id' => $this->accRec->id,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);

        $this->invoiceService = app(InvoiceService::class);
        $this->matchingService = app(ReceivableBankMatchingService::class);

        TenantContext::setTenantId($this->org->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function createIssuedInvoice(Counterparty $school, string $amount): Receivable
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->org->id,
            counterpartyId: $school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-01',
            dueDate: '2026-03-20',
            billingPeriod: '2026-03',
            items: [
                new InvoiceItemDTO($this->billingType->id, null, 'Iuran', 1, $amount),
            ],
            bankAccountId: $this->bankAccount->id
        );

        $draft = $this->invoiceService->createDraft($dto, $this->maker);
        $submitted = $this->invoiceService->submitForApproval($draft, $this->maker);
        $approved = $this->invoiceService->approve($submitted, $this->checker);

        return $this->invoiceService->issue($approved, $this->checker);
    }

    private function createTx(
        string $amount,
        string $description,
        ?int $counterpartyId = null,
        ?string $rawPayerName = null,
        string $direction = 'IN',
        bool $withReceipt = false
    ): array {
        $bankTx = BankTransaction::create([
            'organization_id' => $this->org->id,
            'bank_account_id' => $this->bankAccount->id,
            'transaction_date' => '2026-03-10',
            'value_date' => '2026-03-10',
            'direction' => $direction === 'IN' ? BankTransactionDirection::IN : BankTransactionDirection::OUT,
            'amount' => $amount,
            'description' => $description,
            'raw_counterparty_name' => $rawPayerName,
            'counterparty_id' => $counterpartyId,
            'fingerprint' => hash('sha256', uniqid('fp', true)),
            'status' => BankTransactionStatus::UNMATCHED,
            'classification_status' => ClassificationStatus::CLASSIFIED,
        ]);

        $bizTx = BusinessTransaction::create([
            'organization_id' => $this->org->id,
            'transaction_number' => 'BT-2026-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'bank_transaction_id' => $bankTx->id,
            'fiscal_period_id' => $this->periodMar->id,
            'transaction_date' => '2026-03-10',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'direction' => $direction,
            'amount' => $amount,
            'counterparty_id' => $counterpartyId,
            'target_account_id' => $this->accRec->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'auto_post_eligible' => true,
            'description' => $description,
            'status' => 'draft',
        ]);

        $bankTx->update(['business_transaction_id' => $bizTx->id]);

        $receipt = null;
        if ($withReceipt) {
            $receipt = PaymentReceipt::create([
                'organization_id' => $this->org->id,
                'receipt_number' => 'REC-'.uniqid(),
                'bank_transaction_id' => $bankTx->id,
                'business_transaction_id' => $bizTx->id,
                'bank_account_id' => $this->bankAccount->id,
                'counterparty_id' => $counterpartyId,
                'receipt_date' => '2026-03-10',
                'amount' => $amount,
                'allocated_amount' => '0.00',
                'overpayment_amount' => '0.00',
                'unallocated_amount' => $amount,
                'status' => PaymentReceiptStatus::IDENTIFIED,
                'created_by' => $this->maker->id,
            ]);
        }

        return [$bizTx, $receipt];
    }

    public function test_transfer_without_invoice_number_is_routed_to_human_review_anti_guessing(): void
    {
        $inv1 = $this->createIssuedInvoice($this->schoolA, '500000.00');
        $inv2 = $this->createIssuedInvoice($this->schoolA, '500000.00');

        // Transfer uses registered alias name & exact amount, but NO invoice number in narrative!
        [$tx, $receipt] = $this->createTx(
            amount: '500000.00',
            description: 'SETORAN IURAN BULANAN MADRASAH',
            counterpartyId: null,
            rawPayerName: 'mi maarif kroya 1',
            withReceipt: true
        );

        $result = $this->matchingService->matchBusinessTransaction($tx, $this->maker);

        $this->assertFalse($result->isExactMatch());
        $this->assertEquals(ReceivableMatchStatus::AMBIGUOUS, $result->status);
        $this->assertSame('NO_INVOICE_REFERENCE_REQUIRES_HUMAN_REVIEW', $result->reasonCode);
        $this->assertNull($result->matchedReceivableId);
        $this->assertEqualsCanonicalizing([$inv1->id, $inv2->id], $result->candidateReceivableIds);

        // BusinessTransaction blocked from auto-post & PaymentReceipt routed to REQUIRES_REVIEW
        $tx->refresh();
        $this->assertFalse($tx->auto_post_eligible);
        $this->assertNull($tx->matched_receivable_id);

        $receipt->refresh();
        $this->assertEquals(PaymentReceiptStatus::REQUIRES_REVIEW, $receipt->status);
        $this->assertStringContainsString('NO_INVOICE_REFERENCE_REQUIRES_HUMAN_REVIEW', (string) $receipt->review_reason);
    }

    public function test_transfer_with_multiple_invoice_numbers_is_marked_ambiguous(): void
    {
        $inv1 = $this->createIssuedInvoice($this->schoolA, '400000.00');
        $inv2 = $this->createIssuedInvoice($this->schoolA, '600000.00');

        [$tx] = $this->createTx(
            amount: '1000000.00',
            description: "Pelunasan {$inv1->receivable_number} dan {$inv2->receivable_number}",
            counterpartyId: $this->schoolA->id
        );

        $result = $this->matchingService->matchBusinessTransaction($tx);

        $this->assertFalse($result->isExactMatch());
        $this->assertEquals(ReceivableMatchStatus::AMBIGUOUS, $result->status);
        $this->assertSame('MULTIPLE_INVOICE_REFERENCES', $result->reasonCode);
        $this->assertEqualsCanonicalizing([$inv1->id, $inv2->id], $result->candidateReceivableIds);
    }

    public function test_counterparty_mismatch_with_invoice_is_blocked_for_anti_lapping_review(): void
    {
        $invSchoolA = $this->createIssuedInvoice($this->schoolA, '750000.00');

        // Payer is School B, but transfer quotes School A's invoice number (RSK-06 lapping risk!)
        [$tx] = $this->createTx(
            amount: '750000.00',
            description: "TRF {$invSchoolA->receivable_number}",
            counterpartyId: $this->schoolB->id
        );

        $result = $this->matchingService->matchBusinessTransaction($tx);

        $this->assertFalse($result->isExactMatch());
        $this->assertEquals(ReceivableMatchStatus::AMBIGUOUS, $result->status);
        $this->assertSame('COUNTERPARTY_MISMATCH_WITH_INVOICE', $result->reasonCode);
        $this->assertNull($result->matchedReceivableId);
    }

    public function test_overpayment_and_partial_payment_even_with_invoice_number_require_human_review(): void
    {
        $inv = $this->createIssuedInvoice($this->schoolA, '1000000.00');

        // Overpayment: 1,250,000 > 1,000,000
        [$overTx] = $this->createTx('1250000.00', "Bayar {$inv->receivable_number}", $this->schoolA->id);
        $overRes = $this->matchingService->matchBusinessTransaction($overTx);
        $this->assertFalse($overRes->isExactMatch());
        $this->assertEquals(ReceivableMatchStatus::OVERPAYMENT_REQUIRES_REVIEW, $overRes->status);
        $this->assertSame('EXCEEDS_INVOICE_OUTSTANDING', $overRes->reasonCode);
        $this->assertSame('250000.00', $overRes->evidence['excess_amount']);

        // Partial payment: 400,000 < 1,000,000
        [$partialTx] = $this->createTx('400000.00', "Cicilan {$inv->receivable_number}", $this->schoolA->id);
        $partialRes = $this->matchingService->matchBusinessTransaction($partialTx);
        $this->assertFalse($partialRes->isExactMatch());
        $this->assertEquals(ReceivableMatchStatus::PARTIAL_REQUIRES_REVIEW, $partialRes->status);
        $this->assertSame('BELOW_INVOICE_OUTSTANDING', $partialRes->reasonCode);
        $this->assertSame('600000.00', $partialRes->evidence['shortfall_amount']);
    }

    public function test_unknown_payer_and_cash_out_transactions_are_marked_unmatched(): void
    {
        [$unknownTx] = $this->createTx('350000.00', 'TRANSFER HAMBA ALLAH NN', null, 'NN');
        $unknownRes = $this->matchingService->matchBusinessTransaction($unknownTx);
        $this->assertEquals(ReceivableMatchStatus::UNMATCHED, $unknownRes->status);
        $this->assertSame('NO_MATCHING_INVOICE_OR_COUNTERPARTY', $unknownRes->reasonCode);

        [$outTx] = $this->createTx('350000.00', 'BIAYA ADMIN BANK', null, null, direction: 'OUT');
        $outRes = $this->matchingService->matchBusinessTransaction($outTx);
        $this->assertEquals(ReceivableMatchStatus::UNMATCHED, $outRes->status);
        $this->assertSame('INVALID_DIRECTION', $outRes->reasonCode);
    }
}
