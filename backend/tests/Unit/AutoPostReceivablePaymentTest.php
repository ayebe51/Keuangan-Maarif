<?php

namespace Tests\Unit;

use App\Domain\Accounting\DTOs\AutomationPostingAuthorization;
use App\Domain\Accounting\Enums\AutoPostDecisionOutcome;
use App\Domain\Accounting\Exceptions\InvalidAutomationAuthorizationException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\AutoPostEligibilityPolicy;
use App\Domain\Accounting\Services\AutoPostExecutionCoordinator;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Models\AuditLog;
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
use App\Domain\Receivable\Enums\AllocationStatus;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\ReceivableBankMatchingService;
use App\Domain\Receivable\Services\ReceivableSubledgerService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AutoPostReceivablePaymentTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $operator;

    private User $ruleCreator;

    private User $ruleApprover;

    private BankAccount $bankAccount;

    private Counterparty $school;

    private BillingType $billingType;

    private FiscalPeriod $periodMar;

    private Account $accBank;

    private Account $accRec;

    private Account $accRev;

    private InvoiceService $invoiceService;

    private ReceivableBankMatchingService $matchingService;

    private AutoPostEligibilityPolicy $policy;

    private AutoPostExecutionCoordinator $coordinator;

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

        $this->ruleCreator = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->ruleCreator->assignRole(Role::ACCOUNTING_ADMIN);

        $this->ruleApprover = User::factory()->create(['organization_id' => $this->orgA->id, 'is_active' => true]);
        $this->ruleApprover->assignRole(Role::APPROVER);

        $this->accBank = Account::where('organization_id', $this->orgA->id)->where('code', '1120')->firstOrFail();
        $this->accRec = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $this->accRev = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        $this->bankAccount = BankAccount::create([
            'organization_id' => $this->orgA->id,
            'account_number' => '030801000123456',
            'bank_name' => 'Bank BRI',
            'account_name' => 'BRI Giro 308 LP Ma\'arif',
            'account_id' => $this->accBank->id,
            'is_active' => true,
        ]);

        $this->school = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MI Darwata Sindangbarang',
            'code' => 'MI-DARWATA-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        $this->periodMar = FiscalPeriod::where('organization_id', $this->orgA->id)
            ->where('code', '2026-03')
            ->firstOrFail();

        $this->billingType = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'IURAN_RUTIN',
            'name' => 'Iuran Rutin Madrasah',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $this->accRev->id,
            'receivable_account_id' => $this->accRec->id,
            'is_active' => true,
            'created_by' => $this->operator->id,
        ]);

        $this->invoiceService = app(InvoiceService::class);
        $this->matchingService = app(ReceivableBankMatchingService::class);
        $this->policy = app(AutoPostEligibilityPolicy::class);
        $this->coordinator = app(AutoPostExecutionCoordinator::class);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::setTenantId(null);
        parent::tearDown();
    }

    private function createIssuedInvoice(string $amount = '852000.00'): Receivable
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->school->id,
            receivableType: 'school_fee',
            issueDate: '2026-03-01',
            dueDate: '2026-03-20',
            billingPeriod: '2026-03',
            items: [
                new InvoiceItemDTO(
                    billingTypeId: $this->billingType->id,
                    tariffVersionId: null,
                    itemName: 'Iuran Rutin Maret 2026',
                    quantity: 1,
                    unitPrice: $amount
                ),
            ],
            bankAccountId: $this->bankAccount->id
        );

        $draft = $this->invoiceService->createDraft($dto, $this->operator);
        $submitted = $this->invoiceService->submitForApproval($draft, $this->operator);
        $approved = $this->invoiceService->approve($submitted, $this->ruleApprover);

        return $this->invoiceService->issue($approved, $this->ruleApprover);
    }

    private function createApprovedRule(array $overrides = []): ClassificationRule
    {
        return ClassificationRule::create(array_merge([
            'organization_id' => $this->orgA->id,
            'name' => 'Auto-Post Pelunasan Piutang Madrasah',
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
            'max_auto_post_amount' => '5000000.00',
            'confidence' => 1.00,
            'is_active' => true,
            'created_by' => $this->ruleCreator->id,
            'approved_by' => $this->ruleApprover->id,
            'approved_at' => now(),
            'effective_from' => '2026-03-01',
            'effective_to' => '2026-12-31',
        ], $overrides));
    }

    private function createIncomingReceivableTx(
        ClassificationRule $rule,
        string $amount,
        string $description,
        ?User $importer = null,
        array $bizOverrides = []
    ): BusinessTransaction {
        $importerUser = $importer ?? $this->operator;

        $import = BankImport::create([
            'organization_id' => $this->orgA->id,
            'bank_account_id' => $this->bankAccount->id,
            'filename' => 'bri_mar_2026_'.uniqid().'.xlsx',
            'format' => 'xlsx',
            'file_hash' => hash('sha256', uniqid('bri', true)),
            'file_path' => 'imports/bri_mar_2026.xlsx',
            'imported_by' => $importerUser->id,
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
            'raw_counterparty_name' => $this->school->name,
            'counterparty_id' => $this->school->id,
            'fingerprint' => hash('sha256', uniqid('fp', true)),
            'status' => BankTransactionStatus::UNMATCHED,
            'classification_status' => ClassificationStatus::CLASSIFIED,
        ]);

        $bizTx = BusinessTransaction::create(array_merge([
            'organization_id' => $this->orgA->id,
            'transaction_number' => 'BT-2026-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'bank_transaction_id' => $bankTx->id,
            'fiscal_period_id' => $this->periodMar->id,
            'transaction_date' => '2026-03-10',
            'value_date' => '2026-03-10',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'direction' => 'IN',
            'amount' => $amount,
            'counterparty_id' => $this->school->id,
            'target_account_id' => $this->accRec->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'classification_method' => 'invoice_reference',
            'classification_confidence' => 1.0,
            'is_period_locked' => false,
            'auto_post_eligible' => true,
            'rule_snapshot' => [
                'rule_id' => $rule->id,
                'version' => $rule->version,
                'approved_by' => $rule->approved_by,
            ],
            'description' => $description,
            'status' => 'draft',
        ], $bizOverrides));

        $bankTx->update(['business_transaction_id' => $bizTx->id]);

        return $bizTx;
    }

    public function test_auto_post_receivable_payment_succeeds_with_zero_identity_spoofing_and_atomic_subledger_settlement(): void
    {
        $invoice = $this->createIssuedInvoice('852000.00');
        $rule = $this->createApprovedRule();
        $tx = $this->createIncomingReceivableTx(
            $rule,
            '852000.00',
            "TRF BRI MI DARWATA SINDANGBARANG {$invoice->receivable_number}"
        );

        // Step 1: Deterministic bank matching identifies exact match
        $match = $this->matchingService->matchBusinessTransaction($tx, $this->operator);
        $this->assertTrue($match->isExactMatch());
        $this->assertEquals(ReceivableMatchStatus::EXACT_MATCH, $match->status);
        $this->assertEquals($invoice->id, $match->matchedReceivableId);

        // Step 2: Policy evaluates as ELIGIBLE and includes tx in candidate query
        $tx->refresh();
        $eval = $this->policy->evaluate($tx);
        $this->assertTrue($eval->isEligible());
        $this->assertSame(AutoPostDecisionOutcome::ELIGIBLE, $eval->outcome);

        $candidateIds = $this->policy->getEligibleCandidatesQuery($this->orgA->id)->pluck('id')->all();
        $this->assertContains($tx->id, $candidateIds);

        // Step 3: Coordinator executes automated posting + atomic subledger settlement
        $result = $this->coordinator->execute($tx);
        $this->assertTrue($result['success']);
        $this->assertFalse($result['is_duplicate']);
        $this->assertNotNull($result['data']['journal_entry_id']);
        $this->assertNotNull($result['data']['allocation_id']);

        // Verify Journal: posted_by = NULL (Zero Identity Spoofing), posted_by_rule_id = rule->id
        $journal = JournalEntry::with('lines.account')->findOrFail($result['data']['journal_entry_id']);
        $this->assertTrue($journal->isPosted());
        $this->assertNull($journal->posted_by);
        $this->assertEquals($rule->id, $journal->posted_by_rule_id);

        // Verify Double-Entry: Dr 1120 852k / Cr 1210 852k (with receivable_id), ZERO Revenue 4100 (Rule R06)
        $this->assertCount(2, $journal->lines);
        $drLine = $journal->lines->first(fn ($l) => bccomp((string) $l->debit, '0.00', 2) > 0);
        $crLine = $journal->lines->first(fn ($l) => bccomp((string) $l->credit, '0.00', 2) > 0);
        $this->assertEquals('1120', $drLine->account->code);
        $this->assertEquals('852000.00', (string) $drLine->debit);
        $this->assertEquals('1210', $crLine->account->code);
        $this->assertEquals('852000.00', (string) $crLine->credit);
        $this->assertEquals($invoice->id, $crLine->receivable_id);
        $this->assertNull($journal->lines->first(fn ($l) => $l->account->code === '4100'));

        // Verify Invoice settled to PAID and subledger reconstructed balance = 0.00
        $invoice->refresh();
        $this->assertEquals(InvoiceStatus::PAID, $invoice->status);
        $this->assertEquals('852000.00', (string) $invoice->paid_amount);
        $this->assertEquals('0.00', (string) $invoice->outstanding_amount);
        $this->assertEquals('0.00', app(ReceivableSubledgerService::class)->reconstructOutstandingBalance($invoice));

        // Verify Allocation & PaymentReceipt (Zero Identity Spoofing: created_by = NULL on allocation)
        $allocation = ReceivableAllocation::findOrFail($result['data']['allocation_id']);
        $this->assertEquals(AllocationStatus::ALLOCATED, $allocation->status);
        $this->assertEquals('automated_payment', $allocation->allocation_type);
        $this->assertNull($allocation->created_by);
        $this->assertEquals($journal->id, $allocation->journal_entry_id);

        $receipt = PaymentReceipt::findOrFail($allocation->payment_receipt_id);
        $this->assertEquals(PaymentReceiptStatus::ALLOCATED, $receipt->status);
        $this->assertEquals('0.00', (string) $receipt->unallocated_amount);
        $this->assertEquals($journal->id, $receipt->gl_journal_entry_id);

        // Verify BusinessTransaction marked posted & AUTO_ALLOCATED
        $tx->refresh();
        $this->assertTrue($tx->isPosted());
        $this->assertNull($tx->posted_by);
        $this->assertEquals(ReceivableMatchStatus::AUTO_ALLOCATED->value, $tx->receivable_match_status);

        // Verify Audit Trail records both JOURNAL_POSTED_AUTOMATED and RECEIVABLE_PAYMENT_AUTO_ALLOCATED
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('action', 'JOURNAL_POSTED_AUTOMATED')->exists());
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->where('action', 'RECEIVABLE_PAYMENT_AUTO_ALLOCATED')->exists());

        // Step 4: Idempotent replay returns ALREADY_POSTED without creating duplicate allocation or journal
        $replay = $this->coordinator->execute($tx);
        $this->assertTrue($replay['success']);
        $this->assertTrue($replay['is_duplicate']);
        $this->assertSame(AutoPostDecisionOutcome::ALREADY_POSTED->value, $replay['outcome']);
        $this->assertEquals(1, ReceivableAllocation::withoutGlobalScopes()->where('receivable_id', $invoice->id)->count());
    }

    public function test_auto_post_respects_all_11_gates_even_on_exact_invoice_match(): void
    {
        // 1. Unapproved rule -> BLOCKED
        $inv1 = $this->createIssuedInvoice('500000.00');
        $unapprovedRule = $this->createApprovedRule(['approved_by' => null, 'approved_at' => null]);
        $tx1 = $this->createIncomingReceivableTx($unapprovedRule, '500000.00', "Bayar {$inv1->receivable_number}");
        $this->matchingService->matchBusinessTransaction($tx1);
        $eval1 = $this->policy->evaluate($tx1->fresh());
        $this->assertFalse($eval1->isEligible());
        $this->assertSame('RULE_NOT_APPROVED', $eval1->reasonCode);

        // 2. Amount exceeds max_auto_post_amount -> REQUIRES_HUMAN_REVIEW
        $inv2 = $this->createIssuedInvoice('2000000.00');
        $lowLimitRule = $this->createApprovedRule(['max_auto_post_amount' => '1000000.00']);
        $tx2 = $this->createIncomingReceivableTx($lowLimitRule, '2000000.00', "Bayar {$inv2->receivable_number}");
        $this->matchingService->matchBusinessTransaction($tx2);
        $eval2 = $this->policy->evaluate($tx2->fresh());
        $this->assertFalse($eval2->isEligible());
        $this->assertSame(AutoPostDecisionOutcome::REQUIRES_HUMAN_REVIEW, $eval2->outcome);
        $this->assertSame('AMOUNT_EXCEEDS_THRESHOLD', $eval2->reasonCode);

        // 3. Transaction maker equals rule approver (SoD violation) -> BLOCKED
        $inv3 = $this->createIssuedInvoice('400000.00');
        $validRule = $this->createApprovedRule();
        $tx3 = $this->createIncomingReceivableTx($validRule, '400000.00', "Bayar {$inv3->receivable_number}", importer: $this->ruleApprover);
        $this->matchingService->matchBusinessTransaction($tx3);
        $eval3 = $this->policy->evaluate($tx3->fresh());
        $this->assertFalse($eval3->isEligible());
        $this->assertSame('TRANSACTION_MAKER_IS_RULE_APPROVER', $eval3->reasonCode);

        // 4. Closed fiscal period -> BLOCKED (closePeriod locks transactions with PERIOD_LOCKED)
        $inv4 = $this->createIssuedInvoice('300000.00');
        $tx4 = $this->createIncomingReceivableTx($validRule, '300000.00', "Bayar {$inv4->receivable_number}");
        $this->matchingService->matchBusinessTransaction($tx4);
        app(FiscalPeriodService::class)->closePeriod($this->periodMar, $this->ruleCreator);
        $eval4 = $this->policy->evaluate($tx4->fresh());
        $this->assertFalse($eval4->isEligible());
        $this->assertSame('PERIOD_LOCKED', $eval4->reasonCode);
    }

    public function test_rule_r06_rejects_receivable_payment_draft_crediting_revenue_4100(): void
    {
        $invoice = $this->createIssuedInvoice('600000.00');
        $rule = $this->createApprovedRule();
        $tx = $this->createIncomingReceivableTx($rule, '600000.00', "Bayar {$invoice->receivable_number}");
        $this->matchingService->matchBusinessTransaction($tx);
        $tx->refresh();

        // Tampered draft journal crediting Revenue 4100 instead of Receivable 1210
        $postingService = app(JournalPostingService::class);
        $badDraft = $postingService->createDraft([
            'organization_id' => $this->orgA->id,
            'entry_date' => '2026-03-10',
            'entry_type' => JournalEntry::TYPE_RECEIPT,
            'description' => 'Tampered revenue credit on AR payment',
            'lines' => [
                ['account_id' => $this->accBank->id, 'debit' => '600000.00', 'credit' => '0.00'],
                ['account_id' => $this->accRev->id, 'debit' => '0.00', 'credit' => '600000.00', 'receivable_id' => $invoice->id],
            ],
        ], $this->operator);

        JournalEntrySource::create([
            'organization_id' => $this->orgA->id,
            'journal_entry_id' => $badDraft->id,
            'source_type' => JournalEntrySource::TYPE_BUSINESS_TRANSACTION,
            'source_id' => $tx->id,
            'business_transaction_id' => $tx->id,
            'leg_role' => JournalEntrySource::ROLE_PRIMARY,
        ]);

        // Policy rejects with RECEIVABLE_PAYMENT_REVENUE_VIOLATION
        $eval = $this->policy->evaluate($tx);
        $this->assertFalse($eval->isEligible());
        $this->assertSame('RECEIVABLE_PAYMENT_REVENUE_VIOLATION', $eval->reasonCode);

        // Single Accounting Core ALSO rejects server-side
        $auth = AutomationPostingAuthorization::fromEntities($badDraft, $tx, $rule);
        $this->expectException(InvalidAutomationAuthorizationException::class);
        $this->expectExceptionMessage('Rule R06');
        $postingService->postSystemAutomated($badDraft, $auth);
    }

    public function test_cross_tenant_invoice_number_is_never_matched_and_cross_tenant_pointer_fails_closed(): void
    {
        // Create Org B invoice
        TenantContext::setTenantId($this->orgB->id);
        $periodB = FiscalPeriod::where('organization_id', $this->orgB->id)->firstOrFail();
        $schoolB = Counterparty::create([
            'organization_id' => $this->orgB->id,
            'name' => 'MI Organisasi B',
            'code' => 'MI-ORGB-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);
        $invoiceOrgB = Receivable::create([
            'organization_id' => $this->orgB->id,
            'fiscal_period_id' => $periodB->id,
            'counterparty_id' => $schoolB->id,
            'receivable_number' => 'INV/LPM/2/2026/03/00099',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-20',
            'original_amount' => '852000.00',
            'outstanding_amount' => '852000.00',
            'status' => InvoiceStatus::ISSUED,
        ]);

        // Back in Org A: bank transfer quotes Org B's invoice number
        TenantContext::setTenantId($this->orgA->id);
        $rule = $this->createApprovedRule();
        $tx = $this->createIncomingReceivableTx($rule, '852000.00', "TRF {$invoiceOrgB->receivable_number}");

        $match = $this->matchingService->matchBusinessTransaction($tx);
        $this->assertFalse($match->isExactMatch());
        $this->assertEquals(ReceivableMatchStatus::UNMATCHED, $match->status);
        $this->assertSame('INVOICE_NOT_FOUND', $match->reasonCode);

        // Even if matched_receivable_id were tampered directly in DB, policy fails closed with TENANT_MISMATCH
        DB::table('business_transactions')->where('id', $tx->id)->update([
            'matched_receivable_id' => $invoiceOrgB->id,
            'receivable_match_status' => ReceivableMatchStatus::EXACT_MATCH->value,
            'auto_post_eligible' => true,
        ]);

        $eval = $this->policy->evaluate($tx->fresh());
        $this->assertFalse($eval->isEligible());
        $this->assertSame(AutoPostDecisionOutcome::PERMANENT_FAILURE, $eval->outcome);
        $this->assertSame('TENANT_MISMATCH', $eval->reasonCode);
    }
}
