<?php

namespace Tests\Unit;

use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableLedgerEntryType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\ReceivableSubledgerService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceivableSubledgerServiceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $user;

    private Counterparty $school;

    private FiscalPeriod $period;

    private ReceivableSubledgerService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);

        $this->org = Organization::first();
        TenantContext::setTenantId($this->org->id);

        $this->user = User::factory()->create([
            'organization_id' => $this->org->id,
            'is_active' => true,
        ]);

        $this->school = Counterparty::create([
            'organization_id' => $this->org->id,
            'role' => Counterparty::ROLE_SCHOOL,
            'code' => 'MTS-01',
            'name' => 'MTs Ma\'arif 01',
            'is_active' => true,
        ]);

        $this->period = FiscalPeriod::where('organization_id', $this->org->id)->firstOrFail();
        $this->service = new ReceivableSubledgerService;
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_can_record_invoice_issuance_in_subledger(): void
    {
        $invoice = Receivable::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'counterparty_id' => $this->school->id,
            'receivable_number' => 'INV/TEST/001',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '150000.00',
            'original_amount' => '150000.00',
            'outstanding_amount' => '150000.00',
            'status' => InvoiceStatus::APPROVED->value,
            'created_by' => $this->user->id,
        ]);

        $entry = $this->service->recordInvoiceIssuance($invoice, null, $this->user);

        $this->assertEquals(ReceivableLedgerEntryType::INVOICE_ISSUED, $entry->entry_type);
        $this->assertEquals('150000.00', $entry->debit_amount);
        $this->assertEquals('0.00', $entry->credit_amount);
        $this->assertEquals('150000.00', $entry->running_balance);
        $this->assertNull($entry->journal_entry_id);

        // Current running balance query
        $balance = $this->service->getRunningBalance($this->org->id, $this->school->id);
        $this->assertEquals('150000.00', $balance);
    }

    public function test_running_balance_accumulates_across_multiple_invoices(): void
    {
        // First invoice: 100,000
        $inv1 = Receivable::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'counterparty_id' => $this->school->id,
            'receivable_number' => 'INV/TEST/001',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '100000.00',
            'original_amount' => '100000.00',
            'outstanding_amount' => '100000.00',
            'status' => InvoiceStatus::ISSUED->value,
        ]);
        $this->service->recordInvoiceIssuance($inv1, null, $this->user);

        // Second invoice: 250,000
        $inv2 = Receivable::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'counterparty_id' => $this->school->id,
            'receivable_number' => 'INV/TEST/002',
            'receivable_type' => 'syahriyah',
            'issue_date' => '2026-03-05',
            'due_date' => '2026-04-05',
            'subtotal_amount' => '250000.00',
            'original_amount' => '250000.00',
            'outstanding_amount' => '250000.00',
            'status' => InvoiceStatus::ISSUED->value,
        ]);
        $entry2 = $this->service->recordInvoiceIssuance($inv2, null, $this->user);

        $this->assertEquals('350000.00', $entry2->running_balance);
        $this->assertEquals('350000.00', $this->service->getRunningBalance($this->org->id, $this->school->id));
    }

    public function test_cancellation_entry_reduces_running_balance(): void
    {
        $inv = Receivable::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'counterparty_id' => $this->school->id,
            'receivable_number' => 'INV/TEST/001',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '200000.00',
            'original_amount' => '200000.00',
            'outstanding_amount' => '200000.00',
            'status' => InvoiceStatus::ISSUED->value,
        ]);
        $this->service->recordInvoiceIssuance($inv, null, $this->user);

        $this->assertEquals('200000.00', $this->service->getRunningBalance($this->org->id, $this->school->id));

        // Record cancellation
        $cancelEntry = $this->service->recordCancellation($inv, 'Batal', null, $this->user);

        $this->assertNotNull($cancelEntry);
        $this->assertEquals(ReceivableLedgerEntryType::CANCELLATION, $cancelEntry->entry_type);
        $this->assertEquals('200000.00', $cancelEntry->credit_amount);
        $this->assertEquals('0.00', $cancelEntry->running_balance);
        $this->assertEquals('0.00', $this->service->getRunningBalance($this->org->id, $this->school->id));
    }

    public function test_reconstruct_outstanding_balance(): void
    {
        $inv = Receivable::create([
            'organization_id' => $this->org->id,
            'fiscal_period_id' => $this->period->id,
            'counterparty_id' => $this->school->id,
            'receivable_number' => 'INV/TEST/001',
            'receivable_type' => 'school_fee',
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-31',
            'subtotal_amount' => '300000.00',
            'original_amount' => '300000.00',
            'outstanding_amount' => '300000.00',
            'status' => InvoiceStatus::ISSUED->value,
        ]);
        $this->service->recordInvoiceIssuance($inv, null, $this->user);

        $reconstructed = $this->service->reconstructOutstandingBalance($inv);
        $this->assertEquals('300000.00', $reconstructed);
    }
}
