<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\InvoiceService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P86BankMatchingAndAutoPostApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $operator;

    private User $admin;

    private User $approver;

    private User $viewer;

    private User $orgBUser;

    private BankAccount $bankAccount;

    private Counterparty $school;

    private BillingType $billingType;

    private FiscalPeriod $periodMar;

    private Account $accRec;

    private ClassificationRule $approvedRule;

    private InvoiceService $invoiceService;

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

        $this->operator = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->operator->assignRole(Role::ACCOUNTING_OPERATOR);

        $this->admin = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->admin->assignRole(Role::ACCOUNTING_ADMIN);

        $this->approver = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->approver->assignRole(Role::APPROVER);

        $this->viewer = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->viewer->assignRole(Role::REPORT_VIEWER);

        $this->orgBUser = User::factory()->create(['organization_id' => $this->orgB->id, 'is_active' => true]);
        $this->orgBUser->assignRole(Role::ACCOUNTING_ADMIN);

        $accBank = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->accRec = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $accRev = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        $this->bankAccount = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_number' => '030801000123456',
            'bank_name' => 'Bank BRI',
            'account_name' => 'BRI Giro 308',
            'account_id' => $accBank->id,
            'is_active' => true,
        ]);

        $this->school = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MI Ma\'arif Sidareja',
            'code' => 'MI-SDR-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->periodMar = FiscalPeriod::where('organization_id', $this->orgA->id)
            ->where('code', '2026-03')
            ->firstOrFail();

        $this->billingType = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'IURAN_RUTIN',
            'name' => 'Iuran Rutin',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $accRev->id,
            'receivable_account_id' => $this->accRec->id,
            'is_active' => true,
            'created_by' => $this->operator->id,
        ]);

        $this->approvedRule = ClassificationRule::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Auto-Post Pelunasan Piutang Madrasah API',
            'priority' => 1,
            'version' => 1,
            'rule_type' => 'deterministic',
            'direction' => 'IN',
            'bank_account_id' => $this->bankAccount->id,
            'pattern' => 'INV/LPM/',
            'pattern_type' => 'contains',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'target_account_id' => $this->accRec->id,
            'auto_post' => true,
            'max_auto_post_amount' => '10000000.00',
            'confidence' => 1.00,
            'is_active' => true,
            'created_by' => $this->admin->id,
            'approved_by' => $this->approver->id,
            'approved_at' => now(),
            'effective_from' => '2026-03-01',
            'effective_to' => '2026-12-31',
        ]);

        $this->invoiceService = app(InvoiceService::class);
        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function createIssuedInvoice(string $amount): Receivable
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-01',
            dueDate: '2026-03-20',
            billingPeriod: '2026-03',
            items: [
                new InvoiceItemDTO($this->billingType->id, null, 'Iuran Rutin', 1, $amount),
            ],
            bankAccountId: $this->bankAccount->id
        );

        $draft = $this->invoiceService->createDraft($dto, $this->operator);
        $submitted = $this->invoiceService->submitForApproval($draft, $this->operator);
        $approved = $this->invoiceService->approve($submitted, $this->approver);

        return $this->invoiceService->issue($approved, $this->approver);
    }

    private function createBankAndBizTx(string $amount, string $description, ?int $counterpartyId = null): array
    {
        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'filename' => 'bri_'.uniqid().'.xlsx',
            'format' => 'xlsx',
            'file_hash' => hash('sha256', uniqid('f', true)),
            'file_path' => 'imports/bri.xlsx',
            'imported_by' => $this->operator->id,
            'status' => 'done',
            'total_rows' => 1,
            'imported_rows' => 1,
        ]);

        $bankTx = BankTransaction::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'bank_import_id' => $import->id,
            'transaction_date' => '2026-03-10',
            'value_date' => '2026-03-10',
            'direction' => BankTransactionDirection::IN,
            'amount' => $amount,
            'description' => $description,
            'raw_counterparty_name' => $counterpartyId ? $this->school->name : null,
            'counterparty_id' => $counterpartyId,
            'fingerprint' => hash('sha256', uniqid('fp', true)),
            'status' => BankTransactionStatus::UNMATCHED,
            'classification_status' => ClassificationStatus::CLASSIFIED,
        ]);

        $bizTx = BusinessTransaction::create([
            'organization_id' => $this->orgA->id,
            'transaction_number' => 'BT-2026-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'bank_transaction_id' => $bankTx->id,
            'fiscal_period_id' => $this->periodMar->id,
            'transaction_date' => '2026-03-10',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'direction' => 'IN',
            'amount' => $amount,
            'counterparty_id' => $counterpartyId,
            'target_account_id' => $this->accRec->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'auto_post_eligible' => true,
            'rule_snapshot' => [
                'rule_id' => $this->approvedRule->id,
                'version' => $this->approvedRule->version,
                'approved_by' => $this->approvedRule->approved_by,
            ],
            'description' => $description,
            'status' => 'draft',
        ]);

        $bankTx->update(['business_transaction_id' => $bizTx->id]);

        return [$bankTx, $bizTx];
    }

    public function test_auto_match_single_endpoint_posts_exact_match_and_settles_invoice(): void
    {
        $invoice = $this->createIssuedInvoice('852000.00');
        [$bankTx, $bizTx] = $this->createBankAndBizTx('852000.00', "TRF {$invoice->receivable_number}", $this->school->id);

        Sanctum::actingAs($this->approver);

        $res = $this->postJson('/api/v1/receivable-allocations/auto-match', [
            'bank_transaction_id' => $bankTx->id,
            'execute_auto_post' => true,
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.match_status', ReceivableMatchStatus::EXACT_MATCH->value)
            ->assertJsonPath('data.matched_receivable_id', $invoice->id)
            ->assertJsonPath('data.auto_posted', true);

        $journalId = $res->json('data.journal_entry_id');
        $this->assertNotNull($journalId);

        $journal = JournalEntry::findOrFail($journalId);
        $this->assertNull($journal->posted_by);
        $this->assertEquals($this->approvedRule->id, $journal->posted_by_rule_id);

        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
    }

    public function test_auto_match_batch_separates_exact_ambiguous_overpayment_and_unmatched(): void
    {
        $invExact = $this->createIssuedInvoice('500000.00');
        $invOver = $this->createIssuedInvoice('400000.00');

        [, $txExact] = $this->createBankAndBizTx('500000.00', "Bayar {$invExact->receivable_number}", $this->school->id);
        [, $txAmbiguous] = $this->createBankAndBizTx('400000.00', 'TRANSFER IURAN TANPA NOMOR INVOICE', $this->school->id);
        [, $txOver] = $this->createBankAndBizTx('600000.00', "Bayar {$invOver->receivable_number}", $this->school->id);
        [, $txUnmatched] = $this->createBankAndBizTx('250000.00', 'TRANSFER NN TIDAK DIKENAL', null);

        Sanctum::actingAs($this->approver);

        $res = $this->postJson('/api/v1/receivable-allocations/auto-match', [
            'business_transaction_ids' => [$txExact->id, $txAmbiguous->id, $txOver->id, $txUnmatched->id],
            'execute_auto_post' => true,
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.total_evaluated', 4)
            ->assertJsonPath('data.matched_exact_count', 1)
            ->assertJsonPath('data.auto_posted_count', 1)
            ->assertJsonPath('data.routed_to_review_count', 2)
            ->assertJsonPath('data.unmatched_count', 1);

        $this->assertEquals(InvoiceStatus::PAID, $invExact->fresh()->status);
        $this->assertEquals(InvoiceStatus::ISSUED, $invOver->fresh()->status);
    }

    public function test_auto_match_enforces_rbac_and_tenant_isolation(): void
    {
        $invoice = $this->createIssuedInvoice('500000.00');
        [, $bizTx] = $this->createBankAndBizTx('500000.00', "Bayar {$invoice->receivable_number}", $this->school->id);

        // REPORT_VIEWER gets 403
        Sanctum::actingAs($this->viewer);
        $this->postJson('/api/v1/receivable-allocations/auto-match', [
            'business_transaction_id' => $bizTx->id,
        ])->assertStatus(403);

        // Cross-tenant Org B user gets 403
        Sanctum::actingAs($this->orgBUser);
        TenantContext::setTenantId($this->orgB->id);
        $this->postJson('/api/v1/receivable-allocations/auto-match', [
            'business_transaction_id' => $bizTx->id,
        ])->assertStatus(403);
    }
}
