<?php

namespace Tests\Unit;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableLedgerEntryType;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TariffStatus;
use App\Domain\Receivable\Exceptions\ImmutableInvoiceException;
use App\Domain\Receivable\Exceptions\InactiveReceivableSubjectException;
use App\Domain\Receivable\Exceptions\InvalidReceivableSubjectException;
use App\Domain\Receivable\Exceptions\InvoiceAlreadyIssuedException;
use App\Domain\Receivable\Exceptions\InvoiceNotApprovedException;
use App\Domain\Receivable\Exceptions\InvoiceSelfApprovalException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\TariffVersion;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\ReceivableSubledgerService;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceServiceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private User $maker;

    private User $checker;

    private Counterparty $schoolMI;

    private Counterparty $nonSchoolCp;

    private BillingType $billingType;

    private TariffVersion $tariffMI;

    private InvoiceService $invoiceService;

    private ReceivableSubledgerService $subledgerService;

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

        $this->seed(CoaSeeder::class);

        $this->maker = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);

        $this->checker = User::factory()->create([
            'organization_id' => $this->orgA->id,
            'is_active' => true,
        ]);

        // Counterparty with ROLE_SCHOOL
        $this->schoolMI = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'MI Ma\'arif 01 Cilacap',
            'code' => 'MI-MAARIF-01',
            'role' => Counterparty::ROLE_SCHOOL,
            'is_active' => true,
        ]);

        // Counterparty without ROLE_SCHOOL
        $this->nonSchoolCp = Counterparty::create([
            'organization_id' => $this->orgA->id,
            'name' => 'Vendor Percetakan',
            'code' => 'VND-01',
            'role' => Counterparty::ROLE_VENDOR,
            'is_active' => true,
        ]);

        $accRec = Account::where('organization_id', $this->orgA->id)->where('code', '1210')->firstOrFail();
        $accRev = Account::where('organization_id', $this->orgA->id)->where('code', '4100')->firstOrFail();

        $this->billingType = BillingType::create([
            'organization_id' => $this->orgA->id,
            'code' => 'IURAN_RUTIN',
            'name' => 'Iuran Rutin Lembaga',
            'category' => BillingCategory::ROUTINE->value,
            'billing_cycle' => BillingCycle::MONTHLY->value,
            'target_account_id' => $accRev->id,
            'receivable_account_id' => $accRec->id,
            'is_active' => true,
            'created_by' => $this->maker->id,
        ]);

        $this->tariffMI = TariffVersion::create([
            'organization_id' => $this->orgA->id,
            'billing_type_id' => $this->billingType->id,
            'school_level' => SchoolLevel::MI->value,
            'amount' => '50000.00',
            'effective_from' => '2026-01-01',
            'version' => 1,
            'status' => TariffStatus::ACTIVE->value,
            'created_by' => $this->maker->id,
            'approved_by' => $this->checker->id,
            'approved_at' => now(),
            'activated_by' => $this->checker->id,
            'activated_at' => now(),
        ]);

        $this->subledgerService = app(ReceivableSubledgerService::class);
        $this->invoiceService = app(InvoiceService::class);

        TenantContext::setTenantId($this->orgA->id);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_can_create_draft_invoice_with_valid_school(): void
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->schoolMI->id,
            bankAccountId: null,
            receivableType: 'school_fee',
            billingPeriod: '2026-03',
            issueDate: '2026-03-01',
            dueDate: '2026-03-31',
            description: 'Tagihan Iuran Rutin Maret 2026',
            items: [
                new InvoiceItemDTO(
                    billingTypeId: $this->billingType->id,
                    tariffVersionId: $this->tariffMI->id,
                    itemName: 'Iuran Rutin MI Maret 2026',
                    quantity: 10,
                    unitPrice: '50000.00'
                ),
            ],
            discountAmount: '0.00'
        );

        $invoice = $this->invoiceService->createDraft($dto, $this->maker);

        $this->assertEquals(InvoiceStatus::DRAFT, $invoice->status);
        $this->assertStringStartsWith("INV/LPM/{$this->orgA->id}/2026/03/", $invoice->receivable_number);
        $this->assertEquals('500000.00', $invoice->subtotal_amount);
        $this->assertEquals('500000.00', $invoice->original_amount);
        $this->assertEquals('500000.00', $invoice->outstanding_amount);
        $this->assertEquals('0.00', $invoice->paid_amount);
        $this->assertCount(1, $invoice->items);
        $this->assertEquals($this->tariffMI->id, $invoice->items->first()->tariff_version_id);
    }

    public function test_rejection_if_subject_does_not_have_role_school(): void
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->nonSchoolCp->id,
            bankAccountId: null,
            receivableType: 'school_fee',
            billingPeriod: '2026-03',
            issueDate: '2026-03-01',
            dueDate: '2026-03-31',
            items: [
                new InvoiceItemDTO(
                    billingTypeId: $this->billingType->id,
                    tariffVersionId: null,
                    itemName: 'Iuran',
                    quantity: 1,
                    unitPrice: '50000.00'
                ),
            ]
        );

        $this->expectException(InvalidReceivableSubjectException::class);
        $this->invoiceService->createDraft($dto, $this->maker);
    }

    public function test_rejection_if_school_is_inactive(): void
    {
        $this->schoolMI->update(['is_active' => false]);

        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->schoolMI->id,
            bankAccountId: null,
            receivableType: 'school_fee',
            billingPeriod: '2026-03',
            issueDate: '2026-03-01',
            dueDate: '2026-03-31',
            items: [
                new InvoiceItemDTO(
                    billingTypeId: $this->billingType->id,
                    tariffVersionId: null,
                    itemName: 'Iuran',
                    quantity: 1,
                    unitPrice: '50000.00'
                ),
            ]
        );

        $this->expectException(InactiveReceivableSubjectException::class);
        $this->invoiceService->createDraft($dto, $this->maker);
    }

    public function test_automatic_tariff_resolution_and_snapshot(): void
    {
        // Don't supply tariff_version_id, let service resolve based on school level MI and issueDate
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->schoolMI->id,
            bankAccountId: null,
            receivableType: 'school_fee',
            billingPeriod: '2026-03',
            issueDate: '2026-03-01',
            dueDate: '2026-03-31',
            items: [
                new InvoiceItemDTO(
                    billingTypeId: $this->billingType->id,
                    tariffVersionId: null,
                    itemName: 'Iuran Otomatis',
                    quantity: 2,
                    unitPrice: '0.00' // Should be filled from active tariff
                ),
            ]
        );

        $invoice = $this->invoiceService->createDraft($dto, $this->maker);

        $item = $invoice->items->first();
        $this->assertEquals($this->tariffMI->id, $item->tariff_version_id);
        $this->assertEquals('50000.00', $item->unit_price);
        $this->assertEquals('100000.00', $item->amount);
    }

    public function test_can_update_draft_invoice(): void
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->schoolMI->id,
            bankAccountId: null,
            receivableType: 'school_fee',
            billingPeriod: '2026-03',
            issueDate: '2026-03-01',
            dueDate: '2026-03-31',
            items: [
                new InvoiceItemDTO(
                    billingTypeId: $this->billingType->id,
                    tariffVersionId: $this->tariffMI->id,
                    itemName: 'Item 1',
                    quantity: 1,
                    unitPrice: '50000.00'
                ),
            ]
        );

        $invoice = $this->invoiceService->createDraft($dto, $this->maker);

        $updated = $this->invoiceService->updateDraft($invoice, [
            'discount_amount' => '10000.00',
            'description' => 'Diskon 10rb diberikan',
        ], $this->maker);

        $this->assertEquals('10000.00', $updated->discount_amount);
        $this->assertEquals('40000.00', $updated->original_amount);
        $this->assertEquals('40000.00', $updated->outstanding_amount);
    }

    public function test_cannot_update_non_draft_invoice(): void
    {
        $dto = new CreateInvoiceDTO(
            organizationId: $this->orgA->id,
            counterpartyId: $this->schoolMI->id,
