<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\PaymentMethod;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Exceptions\InvalidBankTransactionLinkException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

/**
 * P21.4R Controlled Remediation Suite:
 * - D-01 (DEC-P214R-02): Strict relational counterparty & tenant protection on linkBankTransaction()
 * - D-02 (DEC-P214R-03): Payment method & receipt state integrity (Kas Tunai 1110 & settled/linked protection)
 * - D-03 (DEC-P214R-01): Exact BCMath 2-decimal amount matching (Opsi A — zero automatic overwrite, zero bypass)
 * - D-04: Structured 404 BANK_TRANSACTION_NOT_FOUND (added in P21.4R-3)
 */
class P21_4R_RemediationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $operator;

    private User $approver;

    private User $superAdmin;

    private BankAccount $bankGiroA;

    private BankAccount $bankGiroA2;

    private BankAccount $cashAccountA;

    private BankAccount $bankGiroB;

    private Counterparty $schoolA;

    private Counterparty $schoolB;

    private Counterparty $schoolSameNameDifferentId;

    private Counterparty $schoolOrgB;

    private BillingType $btModul;

    private PaymentReceiptService $receiptService;

    private InvoiceService $invoiceService;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed([
            RbacSeeder::class,
            OrganizationSeeder::class,
            CoaSeeder::class,
        ]);

        $this->orgA = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->orgB = Organization::create([
            'name' => 'Org B Isolation P214R',
            'code' => 'ORG-B-P214R',
            'is_active' => true,
        ]);
        (new CoaSeeder)->seedCoaForOrganization($this->orgB);

        $this->operator = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->operator->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));

        $this->approver = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->approver->assignRole(Role::findByName(Role::APPROVER, 'sanctum'));

        $this->superAdmin = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->superAdmin->assignRole(Role::findByName(Role::SUPER_ADMIN, 'sanctum'));

        $acc1110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1110')->firstOrFail();
        $acc1130 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1130')->firstOrFail();
        $acc1210 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $acc4110 = Account::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('code', '4110')->firstOrFail();
        $acc1130B = Account::withoutGlobalScopes()->where('organization_id', $this->orgB->id)->where('code', '1130')->firstOrFail();

        $this->bankGiroA = BankAccount::withoutGlobalScopes()->updateOrCreate(
            ['organization_id' => $this->orgA->id, 'account_number' => '010601002332304'],
            [
                'bank_name' => 'BRI',
                'account_name' => 'BRI Giro 304 Operasional',
                'type' => BankAccount::TYPE_GIRO,
                'account_id' => $acc1130->id,
                'is_active' => true,
            ]
        );

        $this->bankGiroA2 = BankAccount::withoutGlobalScopes()->create([
            'organization_id' => $this->orgA->id,
            'bank_name' => 'BRI',
            'account_number' => '010601002332308',
            'account_name' => 'BRI Giro 308 Cadangan',
            'type' => BankAccount::TYPE_GIRO,
            'account_id' => $acc1130->id,
            'is_active' => true,
        ]);

        $this->cashAccountA = BankAccount::withoutGlobalScopes()->updateOrCreate(
            ['organization_id' => $this->orgA->id, 'account_number' => 'KAS-1110-P214R'],
            [
                'bank_name' => 'Kas Tunai',
                'account_name' => 'Kas Tunai Kantor 1110',
                'type' => BankAccount::TYPE_CASH,
                'account_id' => $acc1110->id,
                'is_active' => true,
            ]
        );

        $this->bankGiroB = BankAccount::withoutGlobalScopes()->create([
            'organization_id' => $this->orgB->id,
            'bank_name' => 'BRI',
            'account_number' => '010601009999999',
            'account_name' => 'BRI Giro Org B',
            'type' => BankAccount::TYPE_GIRO,
            'account_id' => $acc1130B->id,
            'is_active' => true,
        ]);

        $this->schoolA = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'MI-A-01',
            'name' => 'MI Ma\'arif 01 Kroya',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->schoolB = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'MTS-B-02',
            'name' => 'MTs Ma\'arif 02 Sidareja',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        // Distinct counterparty ID with identical display name (relational identity test!)
        $this->schoolSameNameDifferentId = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'code' => 'MI-A-01-DUP',
            'name' => 'MI Ma\'arif 01 Kroya',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->schoolOrgB = Counterparty::create([
            'organization_id' => $this->orgB->id,
            'code' => 'MI-ORGB-01',
            'name' => 'MI Ma\'arif Org B',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        FiscalPeriod::withoutGlobalScopes()->updateOrCreate(
            ['organization_id' => $this->orgA->id, 'code' => '2026-07'],
            [
                'name' => 'Juli 2026',
                'period_type' => 'monthly',
                'start_date' => '2026-07-01',
                'end_date' => '2026-07-31',
                'status' => FiscalPeriod::STATUS_OPEN,
            ]
        );

        $this->btModul = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'MODUL_P214R',
            'name' => 'Modul MI P214R',
            'category' => BillingCategory::INCIDENTAL->value,
            'billing_cycle' => BillingCycle::SEMESTER->value,
            'target_account_id' => $acc4110->id,
            'receivable_account_id' => $acc1210->id,
            'is_active' => true,
            'created_by' => $this->operator->id,
        ]);

        $this->receiptService = app(PaymentReceiptService::class);
        $this->invoiceService = app(InvoiceService::class);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function createUnverifiedTransferClaim(string $amount = '1000000.00', ?int $counterpartyId = null, ?int $bankAccountId = null): PaymentReceipt
    {
        return $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $bankAccountId ?? $this->bankGiroA->id,
            'receipt_date' => '2026-07-15',
            'amount' => $amount,
            'counterparty_id' => $counterpartyId,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'reference_number' => 'KLAIM-P214R',
            'description' => 'Klaim transfer menunggu verifikasi mutasi',
        ]), $this->operator)->fresh();
    }

    private function createIssuedInvoice(Counterparty $school, string $amount): Receivable
    {
        $draft = $this->invoiceService->createDraft(new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $school->id,
            receivableType: ReceivableType::INCIDENTAL->value,
            issueDate: '2026-07-02',
            dueDate: '2026-07-31',
            billingPeriod: '2026-07',
            items: [new InvoiceItemDTO($this->btModul->id, null, 'Modul MI', 1, $amount)],
            bankAccountId: $this->bankGiroA->id
        ), $this->operator);

        $approved = $this->invoiceService->approve($this->invoiceService->submitForApproval($draft, $this->operator), $this->approver);

        return $this->invoiceService->issue($approved, $this->approver);
    }

    private function assertReceiptUntouched(PaymentReceipt $before, PaymentReceipt $after): void
    {
        $this->assertSame($before->bank_transaction_id, $after->bank_transaction_id);
        $this->assertSame($before->bank_account_id, $after->bank_account_id);
        $this->assertSame($before->counterparty_id, $after->counterparty_id);
        $this->assertSame((string) $before->amount, (string) $after->amount);
        $this->assertSame((string) $before->unallocated_amount, (string) $after->unallocated_amount);
        $this->assertSame((string) $before->allocated_amount, (string) $after->allocated_amount);
        $this->assertSame($before->payment_method->value, $after->payment_method->value);
        $this->assertSame($before->status->value, $after->status->value);
        $this->assertSame($before->review_reason, $after->review_reason);
    }

    // =========================================================================
    // D-01 (DEC-P214R-02): COUNTERPARTY & TENANT MISMATCH PROTECTION
    // =========================================================================

    public function test_d01_blocks_cross_madrasah_same_name_null_counterparty_cross_tenant_excluded_and_out_tx(): void
    {
        $claimA = $this->createUnverifiedTransferClaim('1000000.00', $this->schoolA->id);
        $claimNullCp = $this->createUnverifiedTransferClaim('1000000.00', null);
        $journalsBefore = JournalEntry::count();

        Sanctum::actingAs($this->operator);

        // 1. Receipt Madrasah A + BankTransaction Madrasah B -> 422 BANK_LINK_COUNTERPARTY_MISMATCH
        $txSchoolB = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-07-15',
            $this->schoolB->id
        );
        $this->postJson("/api/v1/payment-receipts/{$claimA->id}/link-bank-transaction", [
            'bank_transaction_id' => $txSchoolB->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_COUNTERPARTY_MISMATCH);
        $this->assertReceiptUntouched($claimA, $claimA->fresh());

        // 2. Identical display name but different relational counterparty_id -> STILL 422!
        $txSameNameOtherId = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-07-15',
            $this->schoolSameNameDifferentId->id,
            'TRF MI MAARIF 01 KROYA',
            'MI Ma\'arif 01 Kroya'
        );
        $this->postJson("/api/v1/payment-receipts/{$claimA->id}/link-bank-transaction", [
            'bank_transaction_id' => $txSameNameOtherId->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_COUNTERPARTY_MISMATCH);
        $this->assertReceiptUntouched($claimA, $claimA->fresh());

        // 3. Receipt Org A + BankTransaction Org B -> 403 CROSS_TENANT_VIOLATION
        $txOrgB = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgB->id,
            $this->bankGiroB->id,
            '1000000.00',
            '2026-07-15',
            $this->schoolOrgB->id
        );
        $this->postJson("/api/v1/payment-receipts/{$claimA->id}/link-bank-transaction", [
            'bank_transaction_id' => $txOrgB->id,
        ])->assertStatus(403)
            ->assertJsonPath('error', 'CROSS_TENANT_VIOLATION');
        $this->assertReceiptUntouched($claimA, $claimA->fresh());

        // 4. BankTransaction with NULL counterparty_id (unverified counterparty relation) -> 422
        $txNullCp = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-07-15',
            null
        );
        $this->postJson("/api/v1/payment-receipts/{$claimA->id}/link-bank-transaction", [
            'bank_transaction_id' => $txNullCp->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_MISSING_COUNTERPARTY);
        $this->assertReceiptUntouched($claimA, $claimA->fresh());

        // 5. Receipt with NULL counterparty_id -> 422
        $txSchoolA = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-07-15',
            $this->schoolA->id
        );
        $this->postJson("/api/v1/payment-receipts/{$claimNullCp->id}/link-bank-transaction", [
            'bank_transaction_id' => $txSchoolA->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_MISSING_COUNTERPARTY);
        $this->assertReceiptUntouched($claimNullCp, $claimNullCp->fresh());

        // 6. BankTransaction direction OUT -> 422
        $txOut = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankGiroA->id,
            'counterparty_id' => $this->schoolA->id,
            'transaction_date' => '2026-07-15',
            'direction' => BankTransactionDirection::OUT,
            'amount' => '1000000.00',
            'fingerprint' => 'p214r-d01-out',
            'status' => BankTransactionStatus::UNMATCHED,
        ]);
        $this->postJson("/api/v1/payment-receipts/{$claimA->id}/link-bank-transaction", [
            'bank_transaction_id' => $txOut->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_INVALID_DIRECTION);
        $this->assertReceiptUntouched($claimA, $claimA->fresh());

        // 7. BankTransaction status EXCLUDED -> 422
        $txExcluded = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankGiroA->id,
            'counterparty_id' => $this->schoolA->id,
            'transaction_date' => '2026-07-15',
            'direction' => BankTransactionDirection::IN,
            'amount' => '1000000.00',
            'fingerprint' => 'p214r-d01-excluded',
            'status' => BankTransactionStatus::EXCLUDED,
        ]);
        $this->postJson("/api/v1/payment-receipts/{$claimA->id}/link-bank-transaction", [
            'bank_transaction_id' => $txExcluded->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_INVALID_BANK_TX_STATUS);
        $this->assertReceiptUntouched($claimA, $claimA->fresh());

        // 8. BankTransaction already used by another receipt -> 409 DUPLICATE_PAYMENT_SOURCE
        $usedReceipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-07-14',
            $this->operator,
            $this->schoolA->id
        );
        $this->postJson("/api/v1/payment-receipts/{$claimA->id}/link-bank-transaction", [
            'bank_transaction_id' => $usedReceipt->bank_transaction_id,
        ])->assertStatus(409)
            ->assertJsonPath('error', 'DUPLICATE_PAYMENT_SOURCE');
        $this->assertReceiptUntouched($claimA, $claimA->fresh());

        // Zero side effects: no allocations, no journals
        $this->assertSame(0, ReceivableAllocation::count());
        $this->assertSame($journalsBefore, JournalEntry::count());
    }

    // =========================================================================
    // D-02 (DEC-P214R-03): PAYMENT METHOD & STATE MACHINE INTEGRITY
    // =========================================================================

    public function test_d02_blocks_cash_1110_mutation_already_linked_allocated_disallowed_status_and_manipulative_params(): void
    {
        $validTxA = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-07-15',
            $this->schoolA->id
        );

        // 1 & 2. Cash receipt on Kas Tunai 1110 (status = identified) -> MUST BE BLOCKED 422
        $cashReceipt = $this->receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->cashAccountA->id,
            'receipt_date' => '2026-07-15',
            'amount' => '1000000.00',
            'counterparty_id' => $this->schoolA->id,
            'payment_method' => PaymentMethod::CASH->value,
            'reference_number' => 'KWT-KAS-001',
        ]), $this->operator)->fresh();
        $this->assertSame(PaymentMethod::CASH, $cashReceipt->payment_method);
        $this->assertSame(PaymentReceiptStatus::IDENTIFIED, $cashReceipt->status);

        Sanctum::actingAs($this->superAdmin);

        // Even with SuperAdmin & manipulative request payload spoofing payment_method/status -> 422!
        $this->postJson("/api/v1/payment-receipts/{$cashReceipt->id}/link-bank-transaction", [
            'bank_transaction_id' => $validTxA->id,
            'payment_method' => 'bank_transfer',
            'status' => 'requires_review',
            'bank_account_id' => $this->bankGiroA->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_INVALID_PAYMENT_METHOD);
        $this->assertReceiptUntouched($cashReceipt, $cashReceipt->fresh());

        // Even if cash receipt were in requires_review -> STILL blocked by payment_method guard!
        $cashReceiptReview = $this->receiptService->markRequiresReview($cashReceipt, 'TEST_REVIEW', $this->operator);
        $this->postJson("/api/v1/payment-receipts/{$cashReceiptReview->id}/link-bank-transaction", [
            'bank_transaction_id' => $validTxA->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_INVALID_PAYMENT_METHOD);
        $this->assertReceiptUntouched($cashReceiptReview, $cashReceiptReview->fresh());

        // 3. Bank transfer receipt in disallowed status (REJECTED) -> 422
        $rejectedClaim = $this->createUnverifiedTransferClaim('1000000.00', $this->schoolA->id);
        $rejectedClaim->status = PaymentReceiptStatus::REJECTED;
        $rejectedClaim->save();
        $this->postJson("/api/v1/payment-receipts/{$rejectedClaim->id}/link-bank-transaction", [
            'bank_transaction_id' => $validTxA->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_INVALID_RECEIPT_STATE);
        $this->assertReceiptUntouched($rejectedClaim, $rejectedClaim->fresh());

        // 4. Already-linked transfer receipt attempting re-link (both same tx and different tx) -> 422
        $linkedReceipt = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-07-15',
            $this->operator,
            $this->schoolA->id
        )->fresh();
        $this->postJson("/api/v1/payment-receipts/{$linkedReceipt->id}/link-bank-transaction", [
            'bank_transaction_id' => $linkedReceipt->bank_transaction_id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_ALREADY_LINKED);

        $this->postJson("/api/v1/payment-receipts/{$linkedReceipt->id}/link-bank-transaction", [
            'bank_transaction_id' => $validTxA->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_ALREADY_LINKED);
        $this->assertReceiptUntouched($linkedReceipt, $linkedReceipt->fresh());

        // 5. Already-allocated transfer receipt attempting re-link -> 422
        $inv = $this->createIssuedInvoice($this->schoolA, '1000000.00');
        Sanctum::actingAs($this->approver);
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $linkedReceipt->id,
            'allocation_date' => '2026-07-15',
            'allocations' => [['receivable_id' => $inv->id, 'amount' => '1000000.00']],
        ])->assertStatus(201);

        $allocatedFresh = $linkedReceipt->fresh();
        $this->postJson("/api/v1/payment-receipts/{$allocatedFresh->id}/link-bank-transaction", [
            'bank_transaction_id' => $validTxA->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_ALREADY_ALLOCATED);
        $this->assertReceiptUntouched($allocatedFresh, $allocatedFresh->fresh());

        // 6. BankAccount mismatch (Claim on Giro 304 vs BankTx on Giro 308) -> 422 (no arbitrary bank_account_id mutation)
        $claimOnGiro1 = $this->createUnverifiedTransferClaim('1000000.00', $this->schoolA->id, $this->bankGiroA->id);
        $txOnGiro2 = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgA->id,
            $this->bankGiroA2->id,
            '1000000.00',
            '2026-07-15',
            $this->schoolA->id
        );
        Sanctum::actingAs($this->operator);
        $this->postJson("/api/v1/payment-receipts/{$claimOnGiro1->id}/link-bank-transaction", [
            'bank_transaction_id' => $txOnGiro2->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_BANK_ACCOUNT_MISMATCH);
        $this->assertReceiptUntouched($claimOnGiro1, $claimOnGiro1->fresh());
    }

    // =========================================================================
    // D-03 (DEC-P214R-01 OPSI A): EXACT AMOUNT MATCHING (ZERO OVERWRITE / BYPASS)
    // =========================================================================

    public function test_d03_enforces_exact_bcmath_amount_matching_matrix_without_overwrite_or_bypass(): void
    {
        $claim = $this->createUnverifiedTransferClaim('1000000.00', $this->schoolA->id);
        $journalsBefore = JournalEntry::count();

        // Test every mismatch case (+0.01, -0.01, +1.00, 950k, 50M) including SuperAdmin & manipulative override params
        $mismatchAmounts = [
            '1000000.01',
            '999999.99',
            '1000001.00',
            '950000.00',
            '50000000.00',
        ];

        Sanctum::actingAs($this->superAdmin);
        foreach ($mismatchAmounts as $idx => $bankAmt) {
            $txMismatch = VerifiedBankReceiptHelper::createVerifiedBankTx(
                $this->orgA->id,
                $this->bankGiroA->id,
                $bankAmt,
                '2026-07-15',
                $this->schoolA->id,
                "MISMATCH CASE {$idx}"
            );

            $this->postJson("/api/v1/payment-receipts/{$claim->id}/link-bank-transaction", [
                'bank_transaction_id' => $txMismatch->id,
                'confirm_amount_override' => true,
                'override_amount' => true,
                'force' => true,
                'amount' => $bankAmt,
            ])->assertStatus(422)
                ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_AMOUNT_MISMATCH);

            // Assert ZERO mutation on receipt: exact original amount, unallocated_amount, status, null bank_tx
            $this->assertReceiptUntouched($claim, $claim->fresh());
        }

        // Zero-amount BankTransaction -> 422 BANK_LINK_INVALID_AMOUNT
        $txZero = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankGiroA->id,
            'counterparty_id' => $this->schoolA->id,
            'transaction_date' => '2026-07-15',
            'direction' => BankTransactionDirection::IN,
            'amount' => '0.00',
            'fingerprint' => 'p214r-d03-zero',
            'status' => BankTransactionStatus::UNMATCHED,
        ]);
        $this->postJson("/api/v1/payment-receipts/{$claim->id}/link-bank-transaction", [
            'bank_transaction_id' => $txZero->id,
        ])->assertStatus(422)
            ->assertJsonPath('error', InvalidBankTransactionLinkException::CODE_INVALID_AMOUNT);
        $this->assertReceiptUntouched($claim, $claim->fresh());

        $this->assertSame(0, ReceivableAllocation::count());
        $this->assertSame($journalsBefore, JournalEntry::count());

        // Exact match (1,000,000.00 === 1,000,000.00) -> HTTP 200 PASS!
        $txExact = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-07-16',
            $this->schoolA->id,
            'TRF EXACT MATCH',
            'MI Ma\'arif 01 Kroya',
            'BRI-EXACT-2026'
        );

        Sanctum::actingAs($this->operator);
        $this->postJson("/api/v1/payment-receipts/{$claim->id}/link-bank-transaction", [
            'bank_transaction_id' => $txExact->id,
        ])->assertStatus(200)
            ->assertJsonPath('data.bank_transaction_id', $txExact->id)
            ->assertJsonPath('data.amount', '1000000.00')
            ->assertJsonPath('data.unallocated_amount', '1000000.00')
            ->assertJsonPath('data.payment_method', PaymentMethod::BANK_TRANSFER->value)
            ->assertJsonPath('data.status', PaymentReceiptStatus::IDENTIFIED->value)
            ->assertJsonPath('data.reference_number', 'BRI-EXACT-2026');
    }

    // =========================================================================
    // D-04: STRUCTURED 404 NOT FOUND (ZERO RAW ModelNotFoundException LEAKAGE)
    // =========================================================================

    public function test_d04_returns_structured_404_when_bank_transaction_or_receipt_is_not_found(): void
    {
        $claim = $this->createUnverifiedTransferClaim('1000000.00', $this->schoolA->id);
        Sanctum::actingAs($this->operator);

        $missingBankRes = $this->postJson("/api/v1/payment-receipts/{$claim->id}/link-bank-transaction", [
            'bank_transaction_id' => 999999,
        ]);
        $missingBankRes->assertStatus(404)
            ->assertJsonPath('error', 'BANK_TRANSACTION_NOT_FOUND');
        $this->assertStringNotContainsString('No query results for model', (string) $missingBankRes->json('message'));
        $this->assertStringNotContainsString('App\\Domain', (string) $missingBankRes->json('message'));
        $this->assertReceiptUntouched($claim, $claim->fresh());

        $validTx = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-07-15',
            $this->schoolA->id
        );
        $missingReceiptRes = $this->postJson('/api/v1/payment-receipts/999999/link-bank-transaction', [
            'bank_transaction_id' => $validTx->id,
        ]);
        $missingReceiptRes->assertStatus(404)
            ->assertJsonPath('error', 'PAYMENT_RECEIPT_NOT_FOUND');
        $this->assertStringNotContainsString('No query results for model', (string) $missingReceiptRes->json('message'));
    }

    // =========================================================================
    // C-M2: IDEMPOTENCY REPLAY & CROSS-PERIOD / CROSS-RECEIPT CONFLICT
    // =========================================================================

    public function test_cm2_cross_period_cross_receipt_same_idempotency_key_returns_409_conflict_not_500(): void
    {
        FiscalPeriod::withoutGlobalScopes()->updateOrCreate(
            ['organization_id' => $this->orgA->id, 'code' => '2026-08'],
            [
                'name' => 'Agustus 2026',
                'period_type' => 'monthly',
                'start_date' => '2026-08-01',
                'end_date' => '2026-08-31',
                'status' => FiscalPeriod::STATUS_OPEN,
            ]
        );

        $invA = $this->createIssuedInvoice($this->schoolA, '1000000.00');
        $invB = $this->createIssuedInvoice($this->schoolA, '1000000.00');

        $rcpJul = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-07-15',
            $this->operator,
            $this->schoolA->id
        );
        $rcpAug = VerifiedBankReceiptHelper::registerVerifiedTransfer(
            $this->receiptService,
            $this->orgA->id,
            $this->bankGiroA->id,
            '1000000.00',
            '2026-08-15',
            $this->operator,
            $this->schoolA->id
        );

        Sanctum::actingAs($this->approver);

        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $rcpJul->id,
            'allocation_date' => '2026-07-15',
            'allocations' => [['receivable_id' => $invA->id, 'amount' => '1000000.00']],
        ], ['Idempotency-Key' => 'cm2-cross-period-key'])->assertStatus(201);

        // Same key across different period, receipt, and invoice -> 409 IDEMPOTENCY_CONFLICT!
        $this->postJson('/api/v1/receivable-allocations/multi', [
            'payment_receipt_id' => $rcpAug->id,
            'allocation_date' => '2026-08-15',
            'allocations' => [['receivable_id' => $invB->id, 'amount' => '1000000.00']],
        ], ['Idempotency-Key' => 'cm2-cross-period-key'])->assertStatus(409)
            ->assertJsonPath('error', 'IDEMPOTENCY_CONFLICT');

        $this->assertSame(1, ReceivableAllocation::count());
        $this->assertSame('1000000.00', (string) $invB->fresh()->outstanding_amount);
    }
}
