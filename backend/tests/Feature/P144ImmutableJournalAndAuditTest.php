<?php

namespace Tests\Feature;

use App\Domain\Accounting\Exceptions\ImmutableJournalException;
use App\Domain\Accounting\Exceptions\SegregationOfDutiesException;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Exceptions\ImmutableAuditLogException;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Exceptions\ImmutableLedgerException;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\CreditBalanceLedgerEntry;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableLedgerEntry;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P144ImmutableJournalAndAuditTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    private User $approver;

    private User $admin;

    private User $orgSuperAdmin;

    private FiscalPeriod $period;

    private Account $cashAccount;

    private Account $expenseAccount;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->approver = User::where('email', 'approver@maarif-cilacap.org')->firstOrFail();
        $this->admin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();

        $this->orgSuperAdmin = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Org-Bound Super Admin',
            'email' => 'org.superadmin.p144@maarif-cilacap.org',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $this->orgSuperAdmin->assignRole(Role::SUPER_ADMIN);

        TenantContext::setTenantId($this->org->id);

        $this->period = FiscalPeriod::where('organization_id', $this->org->id)
            ->where('status', FiscalPeriod::STATUS_OPEN)
            ->firstOrFail();

        $this->cashAccount = Account::where('organization_id', $this->org->id)
            ->where('account_type', Account::TYPE_ASSET)
            ->where('is_postable', true)
            ->where('code', '!=', '1210')
            ->firstOrFail();

        $this->expenseAccount = Account::where('organization_id', $this->org->id)
            ->where('account_type', Account::TYPE_EXPENSE)
            ->where('is_postable', true)
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    private function createBalancedDraft(User $maker, string $desc = 'Draft P14.4'): JournalEntry
    {
        $entryDate = $this->period->start_date->format('Y-m-d');

        $entry = JournalEntry::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'entry_number' => 'JE-P144-'.uniqid(),
            'entry_date' => $entryDate,
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'description' => $desc,
            'status' => JournalEntry::STATUS_DRAFT,
            'created_by' => $maker->id,
        ]);

        JournalLine::create([
            'organization_id' => $this->org->id,
            'journal_entry_id' => $entry->id,
            'line_number' => 1,
            'account_id' => $this->expenseAccount->id,
            'debit' => '150000.00',
            'credit' => '0.00',
            'description' => 'Debit expense line',
        ]);

        JournalLine::create([
            'organization_id' => $this->org->id,
            'journal_entry_id' => $entry->id,
            'line_number' => 2,
            'account_id' => $this->cashAccount->id,
            'debit' => '0.00',
            'credit' => '150000.00',
            'description' => 'Credit cash line',
        ]);

        return $entry->fresh(['lines']);
    }

    public function test_sec_p14_13_journal_entry_and_lines_immutability_at_application_layer(): void
    {
        $postingService = app(JournalPostingService::class);

        // Draft journals & lines remain mutable and deletable before posting
        $disposableDraft = $this->createBalancedDraft($this->operator, 'Disposable draft');
        $disposableDraft->update(['description' => 'Updated draft description']);
        $disposableDraft->lines()->first()->update(['description' => 'Updated draft line']);
        foreach ($disposableDraft->lines()->get() as $line) {
            $line->delete();
        }
        $disposableDraft->delete();
        $this->assertDatabaseMissing('journal_entries', ['id' => $disposableDraft->id]);

        // Create and post a journal with Maker != Checker
        $draft = $this->createBalancedDraft($this->operator, 'Posted immutability target');
        $posted = $postingService->post($draft, $this->approver);
        $this->assertSame(JournalEntry::STATUS_POSTED, $posted->status);

        // Modifying header of a posted journal is rejected
        $headerUpdateBlocked = false;
        try {
            $posted->update(['description' => 'Tampered description']);
        } catch (ImmutableJournalException) {
            $headerUpdateBlocked = true;
        }
        $this->assertTrue($headerUpdateBlocked, 'Expected ImmutableJournalException on posted header update.');

        // Deleting a posted journal is rejected
        $headerDeleteBlocked = false;
        try {
            $posted->delete();
        } catch (ImmutableJournalException) {
            $headerDeleteBlocked = true;
        }
        $this->assertTrue($headerDeleteBlocked, 'Expected ImmutableJournalException on posted header delete.');

        // Adding, updating, or deleting lines on a posted journal is rejected
        $lineInsertBlocked = false;
        try {
            JournalLine::create([
                'organization_id' => $this->org->id,
                'journal_entry_id' => $posted->id,
                'line_number' => 3,
                'account_id' => $this->cashAccount->id,
                'debit' => '5000.00',
                'credit' => '0.00',
                'description' => 'Unauthorized extra line',
            ]);
        } catch (ImmutableJournalException) {
            $lineInsertBlocked = true;
        }
        $this->assertTrue($lineInsertBlocked, 'Expected ImmutableJournalException on posted line insert.');

        $firstLine = $posted->lines->firstOrFail();
        $lineUpdateBlocked = false;
        try {
            $firstLine->update(['debit' => '999999.00']);
        } catch (ImmutableJournalException) {
            $lineUpdateBlocked = true;
        }
        $this->assertTrue($lineUpdateBlocked, 'Expected ImmutableJournalException on posted line update.');

        $lineDeleteBlocked = false;
        try {
            $firstLine->delete();
        } catch (ImmutableJournalException) {
            $lineDeleteBlocked = true;
        }
        $this->assertTrue($lineDeleteBlocked, 'Expected ImmutableJournalException on posted line delete.');

        // Valid transition POSTED -> REVERSED succeeds via JournalPostingService::reverse()
        $reversal = $postingService->reverse($posted->fresh(['lines']), $this->admin, $this->period->start_date->format('Y-m-d'), 'P14.4 valid reversal');
        $posted->refresh();
        $this->assertSame(JournalEntry::STATUS_REVERSED, $posted->status);
        $this->assertSame($reversal->id, (int) $posted->reversed_entry_id);

        // Once reversed, both original reversed journal and its lines are permanently immutable
        $reversedUpdateBlocked = false;
        try {
            $posted->update(['description' => 'Tamper after reverse']);
        } catch (ImmutableJournalException) {
            $reversedUpdateBlocked = true;
        }
        $this->assertTrue($reversedUpdateBlocked, 'Expected ImmutableJournalException on reversed header update.');

        $reversedDeleteBlocked = false;
        try {
            $posted->delete();
        } catch (ImmutableJournalException) {
            $reversedDeleteBlocked = true;
        }
        $this->assertTrue($reversedDeleteBlocked, 'Expected ImmutableJournalException on reversed header delete.');

        $reversedLineDeleteBlocked = false;
        try {
            $posted->lines->firstOrFail()->delete();
        } catch (ImmutableJournalException) {
            $reversedLineDeleteBlocked = true;
        }
        $this->assertTrue($reversedLineDeleteBlocked, 'Expected ImmutableJournalException on reversed line delete.');
    }

    public function test_sec_p14_14_maker_checker_blocks_superadmin_self_posting(): void
    {
        $postingService = app(JournalPostingService::class);
        $superAdminDraft = $this->createBalancedDraft($this->orgSuperAdmin, 'SuperAdmin self-post check');

        // Service-level SoD guard must reject SUPER_ADMIN self-approval with zero bypass
        $serviceBlocked = false;
        try {
            $postingService->post($superAdminDraft, $this->orgSuperAdmin);
        } catch (SegregationOfDutiesException) {
            $serviceBlocked = true;
        }
        $this->assertTrue($serviceBlocked, 'Expected SegregationOfDutiesException when SUPER_ADMIN posts own draft.');

        // HTTP API level must also return 403 and keep journal status draft
        Sanctum::actingAs($this->orgSuperAdmin);
        $this->postJson("/api/v1/journal-entries/{$superAdminDraft->id}/post", [], [
            'X-Organization-ID' => $this->org->id,
        ])->assertStatus(403);

        $this->assertSame(JournalEntry::STATUS_DRAFT, $superAdminDraft->fresh()->status);
    }

    public function test_sec_p14_15_append_only_audit_log_and_subledger_eloquent_guards(): void
    {
        // 1. AuditLog Eloquent immutability guard
        $audit = AuditService::log(
            action: 'P144_AUDIT_TEST',
            modelType: JournalEntry::class,
            modelId: 999999,
            oldValues: ['status' => 'draft'],
            newValues: ['status' => 'posted'],
            userId: $this->admin->id,
            organizationId: $this->org->id,
            notes: 'Append-only guard verification'
        );

        $auditUpdateBlocked = false;
        try {
            $audit->update(['action' => 'TAMPERED_ACTION']);
        } catch (ImmutableAuditLogException) {
            $auditUpdateBlocked = true;
        }
        $this->assertTrue($auditUpdateBlocked, 'Expected ImmutableAuditLogException when updating AuditLog.');

        $auditDeleteBlocked = false;
        try {
            $audit->delete();
        } catch (ImmutableAuditLogException) {
            $auditDeleteBlocked = true;
        }
        $this->assertTrue($auditDeleteBlocked, 'Expected ImmutableAuditLogException when deleting AuditLog.');

        // 2. ReceivableLedgerEntry & CreditBalanceLedgerEntry Eloquent immutability guards
        $counterparty = Counterparty::create([
            'organization_id' => $this->org->id,
            'role' => 'madrasah',
            'name' => 'Madrasah P14.4 Test',
        ]);

        $receivable = Receivable::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'counterparty_id' => $counterparty->id,
            'receivable_number' => 'INV/P144/'.uniqid(),
            'receivable_type' => 'school_fee',
            'issue_date' => $this->period->start_date->format('Y-m-d'),
            'due_date' => $this->period->end_date->format('Y-m-d'),
            'original_amount' => '100000.00',
            'outstanding_amount' => '100000.00',
            'status' => 'issued',
            'created_by' => $this->operator->id,
        ]);

        $rle = ReceivableLedgerEntry::create([
            'organization_id' => $this->org->id,
            'receivable_id' => $receivable->id,
            'counterparty_id' => $counterparty->id,
            'entry_date' => $this->period->start_date->format('Y-m-d'),
            'entry_type' => 'INVOICE_ISSUED',
            'debit_amount' => '100000.00',
            'credit_amount' => '0.00',
            'running_balance' => '100000.00',
            'reference_type' => 'receivables',
            'reference_id' => $receivable->id,
            'created_by' => $this->approver->id,
        ]);

        $rleBlocked = false;
        try {
            $rle->update(['debit_amount' => '50000.00']);
        } catch (ImmutableLedgerException) {
            $rleBlocked = true;
        }
        $this->assertTrue($rleBlocked, 'Expected ImmutableLedgerException when updating ReceivableLedgerEntry.');

        $creditBalance = CounterpartyCreditBalance::create([
            'organization_id' => $this->org->id,
            'counterparty_id' => $counterparty->id,
            'credit_number' => 'CR/P144/'.uniqid(),
            'original_amount' => '25000.00',
            'available_amount' => '25000.00',
            'credit_date' => $this->period->start_date->format('Y-m-d'),
            'status' => 'available',
            'created_by' => $this->operator->id,
        ]);

        $cble = CreditBalanceLedgerEntry::create([
            'organization_id' => $this->org->id,
            'credit_balance_id' => $creditBalance->id,
            'counterparty_id' => $counterparty->id,
            'entry_date' => $this->period->start_date->format('Y-m-d'),
            'event_type' => 'UNAPPLIED_CREDIT_CREATED',
            'credit_amount' => '25000.00',
            'debit_amount' => '0.00',
            'running_balance' => '25000.00',
            'created_by' => $this->operator->id,
        ]);

        $cbleBlocked = false;
        try {
            $cble->delete();
        } catch (ImmutableLedgerException) {
            $cbleBlocked = true;
        }
        $this->assertTrue($cbleBlocked, 'Expected ImmutableLedgerException when deleting CreditBalanceLedgerEntry.');

        // Sanity assert untouched values remain in DB
        $this->assertSame('P144_AUDIT_TEST', AuditLog::findOrFail($audit->id)->action);
        $this->assertSame('100000.00', ReceivableLedgerEntry::findOrFail($rle->id)->debit_amount);
        $this->assertSame('25000.00', CreditBalanceLedgerEntry::findOrFail($cble->id)->credit_amount);
    }
}
