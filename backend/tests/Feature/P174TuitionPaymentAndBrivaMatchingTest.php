<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\ApplyCreditBalanceDTO;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Exceptions\PaymentReceiptSelfApprovalException;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\CounterpartyCreditBalance;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Services\CreditBalanceService;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\ReceivableBankMatchingService;
use App\Domain\Receivable\Services\SchoolProfileService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Domain\Receivable\Services\TuitionPaymentService;
use App\Models\User;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Tests\TestCase;

class P174TuitionPaymentAndBrivaMatchingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    /**
     * @return array{
     *   org: Organization,
     *   maker: User,
     *   sekretaris: User,
     *   ketua: User,
     *   bankAccount: BankAccount,
     *   billingType: BillingType,
     *   accBank: Account,
     *   accRec: Account,
     *   accUnapplied: Account
     * }
     */
    private function bootstrapFixtures(): array
    {
        $this->seed(RbacSeeder::class);

        $org = Organization::create([
            'code' => 'P174-ORG',
            'name' => 'Org Uji P17.4',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        (new CoaSeeder)->seedCoaForOrganization($org);
        (new BillingTypeSeeder)->seedBillingTypesForOrganization($org);

        foreach ([
            ['2026-07', 'Juli 2026', '2026-07-01', '2026-07-31'],
            ['2026-08', 'Agustus 2026', '2026-08-01', '2026-08-31'],
            ['2026-09', 'September 2026', '2026-09-01', '2026-09-30'],
            ['2026-10', 'Oktober 2026', '2026-10-01', '2026-10-31'],
            ['2026-11', 'November 2026', '2026-11-01', '2026-11-30'],
            ['2026-12', 'Desember 2026', '2026-12-01', '2026-12-31'],
            ['2027-01', 'Januari 2027', '2027-01-01', '2027-01-31'],
        ] as [$code, $name, $start, $end]) {
            FiscalPeriod::firstOrCreate(
                ['organization_id' => $org->id, 'code' => $code],
                [
                    'name' => $name,
                    'period_type' => 'monthly',
                    'start_date' => $start,
                    'end_date' => $end,
                    'status' => FiscalPeriod::STATUS_OPEN,
                    'is_current' => $code === '2026-07',
                ]
            );
        }

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'Staff Maker P174',
            'email' => 'maker.p174@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::STAFF_KEUANGAN);

        $sekretaris = User::create([
            'organization_id' => $org->id,
            'name' => 'Sekretaris Checker P174',
            'email' => 'sekretaris.p174@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $sekretaris->assignRole(Role::SEKRETARIS);

        $ketua = User::create([
            'organization_id' => $org->id,
            'name' => 'Ketua Backup Checker P174',
            'email' => 'ketua.p174@test.local',
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $ketua->assignRole(Role::KETUA);

        $accBank = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1120')->firstOrFail();
        $accRec = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1210')->firstOrFail();
        $accUnapplied = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '2200')->firstOrFail();

        $bankAccount = BankAccount::create([
            'organization_id' => $org->id,
            'account_number' => '030801000999888',
            'bank_name' => 'Bank BRI',
            'account_name' => 'BRI Operasional LP Maarif',
            'account_id' => $accBank->id,
            'is_active' => true,
        ]);

        $billingType = BillingType::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('code', 'IURAN_SISWA')
            ->firstOrFail();

        TenantContext::setTenantId($org->id);

        return compact('org', 'maker', 'sekretaris', 'ketua', 'bankAccount', 'billingType', 'accBank', 'accRec', 'accUnapplied');
    }

    private function createTuitionInvoice(
        Organization $org,
        BillingType $billingType,
        BankAccount $bankAccount,
        SchoolProfile $profile,
        string $billingPeriod,
        int $studentCount,
        string $unitRate,
        User $maker,
        User $checker
    ): Receivable {
        $invoiceService = app(InvoiceService::class);
        $issueDate = "{$billingPeriod}-01";
        $dueDate = "{$billingPeriod}-20";

        $dto = new CreateInvoiceDTO(
            organizationId: $org->id,
            counterpartyId: (int) $profile->counterparty_id,
            receivableType: 'tuition_monthly',
            issueDate: $issueDate,
            dueDate: $dueDate,
            billingPeriod: $billingPeriod,
            items: [
                new InvoiceItemDTO(
                    billingTypeId: $billingType->id,
                    tariffVersionId: null,
                    itemName: "Iuran Siswa {$profile->counterparty->name} ({$billingPeriod})",
                    quantity: $studentCount,
                    unitPrice: $unitRate
                ),
            ],
            bankAccountId: $bankAccount->id
        );

        $draft = $invoiceService->createDraft($dto, $maker);
        $submitted = $invoiceService->submitForApproval($draft, $maker);
        $approved = $invoiceService->approve($submitted, $checker);

        return $invoiceService->issue($approved, $checker);
    }

    /**
     * @return array{bankTx: BankTransaction, bizTx: BusinessTransaction, receipt: PaymentReceipt}
     */
    private function createIncomingTransferWithReceipt(
        Organization $org,
        BankAccount $bankAccount,
        Account $accRec,
        string $date,
        string $amount,
        string $description,
        User $receiptMaker,
        ?int $counterpartyId = null
    ): array {
        $period = FiscalPeriod::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('code', substr($date, 0, 7))
            ->firstOrFail();

        $bankTx = BankTransaction::create([
            'organization_id' => $org->id,
            'bank_account_id' => $bankAccount->id,
            'transaction_date' => $date,
            'value_date' => $date,
            'direction' => BankTransactionDirection::IN,
            'amount' => $amount,
            'description' => $description,
            'counterparty_id' => $counterpartyId,
            'fingerprint' => hash('sha256', uniqid('p174-', true)),
            'status' => BankTransactionStatus::UNMATCHED,
            'classification_status' => ClassificationStatus::CLASSIFIED,
        ]);

        $bizTx = BusinessTransaction::create([
            'organization_id' => $org->id,
            'transaction_number' => 'BT-174-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
            'bank_transaction_id' => $bankTx->id,
            'fiscal_period_id' => $period->id,
            'transaction_date' => $date,
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'direction' => 'IN',
            'amount' => $amount,
            'counterparty_id' => $counterpartyId,
            'target_account_id' => $accRec->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'auto_post_eligible' => true,
            'description' => $description,
            'status' => 'draft',
        ]);

        $bankTx->update(['business_transaction_id' => $bizTx->id]);

        $receipt = PaymentReceipt::create([
            'organization_id' => $org->id,
            'receipt_number' => 'REC-174-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
            'bank_transaction_id' => $bankTx->id,
            'business_transaction_id' => $bizTx->id,
            'bank_account_id' => $bankAccount->id,
            'counterparty_id' => $counterpartyId,
            'receipt_date' => $date,
            'amount' => $amount,
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => $amount,
            'currency' => 'IDR',
            'status' => $counterpartyId ? PaymentReceiptStatus::IDENTIFIED : PaymentReceiptStatus::RECEIVED,
            'description' => $description,
            'created_by' => $receiptMaker->id,
        ]);

        return compact('bankTx', 'bizTx', 'receipt');
    }

    public function test_briva_tier2_exact_single_invoice_match_enriches_counterparty_and_allows_autopost(): void
    {
        $f = $this->bootstrapFixtures();
        $profileService = app(SchoolProfileService::class);
        $matchingService = app(ReceivableBankMatchingService::class);

        $profile = $profileService->upsertProfile($f['org']->id, [
            'name' => 'MI Ma\'arif NU Kroya 01',
            'code' => 'SCH-MI-KRY01',
            'school_level' => 'MI',
            'affiliation_status' => 'murni',
            'briva_customer_id' => '01001',
            'briva_number' => '168100469101001',
        ], $f['maker']);

        $inv = $this->createTuitionInvoice(
            $f['org'],
            $f['billingType'],
            $f['bankAccount'],
            $profile,
            '2026-07',
            100,
            '500.00',
            $f['maker'],
            $f['sekretaris']
        );

        ['bizTx' => $bizTx, 'receipt' => $receipt] = $this->createIncomingTransferWithReceipt(
            $f['org'],
            $f['bankAccount'],
            $f['accRec'],
            '2026-07-15',
            '50000.00',
            'SETORAN BRIVA 168100469101001 IURAN JULI',
            $f['maker'],
            counterpartyId: null
        );

        $result = $matchingService->matchBusinessTransaction($bizTx, $f['sekretaris']);

        $this->assertTrue($result->isExactMatch());
        $this->assertEquals(ReceivableMatchStatus::EXACT_MATCH, $result->status);
        $this->assertSame('EXACT_BRIVA_SINGLE_INVOICE_MATCH', $result->reasonCode);
        $this->assertSame('TIER_2_BRIVA_EXACT_SINGLE', $result->evidence['match_tier']);
        $this->assertSame($inv->id, $result->matchedReceivableId);
        $this->assertSame((int) $profile->counterparty_id, $result->counterpartyId);
        $this->assertTrue($result->autoPostCandidate);

        $bizTx->refresh();
        $receipt->refresh();
        $this->assertSame((int) $profile->counterparty_id, (int) $bizTx->counterparty_id);
        $this->assertSame((int) $profile->counterparty_id, (int) $receipt->counterparty_id);
        $this->assertEquals(PaymentReceiptStatus::IDENTIFIED, $receipt->status);
    }

    public function test_briva_tier2_multi_month_fifo_match_and_atomic_six_month_settlement(): void
    {
        $f = $this->bootstrapFixtures();
        $profileService = app(SchoolProfileService::class);
        $matchingService = app(ReceivableBankMatchingService::class);
        $tuitionPaymentService = app(TuitionPaymentService::class);
        $reconcileService = app(SubledgerGlReconciliationService::class);

        $profile = $profileService->upsertProfile($f['org']->id, [
            'name' => 'MTs Ma\'arif NU Cimanggu',
            'code' => 'SCH-MTS-CMG',
            'school_level' => 'MTS',
            'affiliation_status' => 'murni',
            'briva_customer_id' => '02001',
            'briva_number' => '168100469102001',
        ], $f['maker']);

        $invoices = [];
        foreach (['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'] as $period) {
            $invoices[] = $this->createTuitionInvoice(
                $f['org'],
                $f['billingType'],
                $f['bankAccount'],
                $profile,
                $period,
                108,
                '700.00',
                $f['maker'],
                $f['sekretaris']
            );
        }

        // 6 months * (108 * 700 = 75,600.00) = 453,600.00
        ['bizTx' => $bizTx, 'receipt' => $receipt] = $this->createIncomingTransferWithReceipt(
            $f['org'],
            $f['bankAccount'],
            $f['accRec'],
            '2026-12-18',
            '453600.00',
            'TRF SMART BILLING BRIVA 168100469102001 RAPEL 6 BLN',
            $f['maker'],
            counterpartyId: null
        );

        $matchResult = $matchingService->matchBusinessTransaction($bizTx, $f['sekretaris']);

        $this->assertFalse($matchResult->isExactMatch());
        $this->assertEquals(ReceivableMatchStatus::AMBIGUOUS, $matchResult->status);
        $this->assertSame('BRIVA_MULTI_INVOICE_FIFO_MATCH', $matchResult->reasonCode);
        $this->assertSame('TIER_2_BRIVA_MULTI_INVOICE_FIFO_MATCH', $matchResult->evidence['match_tier']);
        $this->assertTrue($matchResult->evidence['fifo_exact_match']);
        $this->assertSame(6, $matchResult->evidence['matched_invoice_count']);
        $this->assertSame(
            array_map(fn (Receivable $r) => $r->id, $invoices),
            $matchResult->candidateReceivableIds
        );
        $this->assertFalse($matchResult->autoPostCandidate);

        $bizTx->refresh();
        $receipt->refresh();
        $this->assertFalse($bizTx->auto_post_eligible);
        $this->assertSame((int) $profile->counterparty_id, (int) $receipt->counterparty_id);
        $this->assertEquals(PaymentReceiptStatus::REQUIRES_REVIEW, $receipt->status);

        // Execute multi-month FIFO settlement through TuitionPaymentService
        $settlement = $tuitionPaymentService->allocateMulti(
            $f['org']->id,
            $receipt->id,
            [
                'allocation_date' => '2026-12-18',
                'allow_overpayment' => false,
                'idempotency_key' => 'p174-6m-exact',
            ],
            $f['sekretaris']
        );

        $this->assertFalse($settlement['replayed']);
        $this->assertSame(6, $settlement['allocated_count']);
        $this->assertSame('453600.00', $settlement['total_allocated_amount']);
        $this->assertSame('0.00', $settlement['overpayment_amount']);
        $this->assertSame('0.00', $settlement['remaining_unallocated_amount']);

        foreach ($invoices as $inv) {
            $inv->refresh();
            $this->assertEquals(InvoiceStatus::PAID, $inv->status);
            $this->assertSame('0.00', (string) $inv->outstanding_amount);
        }

        $recon = $reconcileService->reconcile($f['org']->id, '2026-12-31');
        $this->assertSame('0.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertSame('0.00', $recon['receivable_reconciliation']['subledger_outstanding_total']);
        $this->assertSame('0.00', $recon['receivable_reconciliation']['discrepancy']);
        $this->assertTrue($recon['receivable_reconciliation']['is_balanced']);
    }

    public function test_excel_anomaly_overpayment_rp_23400_is_isolated_into_account_2200_and_applied_to_next_month(): void
    {
        $f = $this->bootstrapFixtures();
        $profileService = app(SchoolProfileService::class);
        $matchingService = app(ReceivableBankMatchingService::class);
        $tuitionPaymentService = app(TuitionPaymentService::class);
        $creditService = app(CreditBalanceService::class);
        $reconcileService = app(SubledgerGlReconciliationService::class);

        $profile = $profileService->upsertProfile($f['org']->id, [
            'name' => 'MTs Ma\'arif NU Cimanggu',
            'code' => 'SCH-MTS-CMG-OVR',
            'school_level' => 'MTS',
            'affiliation_status' => 'murni',
            'briva_customer_id' => '02009',
            'briva_number' => '168100469102009',
        ], $f['maker']);

        foreach (['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'] as $period) {
            $this->createTuitionInvoice(
                $f['org'],
                $f['billingType'],
                $f['bankAccount'],
                $profile,
                $period,
                108,
                '700.00',
                $f['maker'],
                $f['sekretaris']
            );
        }

        // Real Excel overpayment anomaly: owes 453,600.00 across 6 months, pays 477,000.00 -> excess 23,400.00
        ['bizTx' => $bizTx, 'receipt' => $receipt] = $this->createIncomingTransferWithReceipt(
            $f['org'],
            $f['bankAccount'],
            $f['accRec'],
            '2026-12-20',
            '477000.00',
            'BRIVA 168100469102009 BAYAR LEBIH',
            $f['maker'],
            counterpartyId: null
        );

        $match = $matchingService->matchBusinessTransaction($bizTx, $f['sekretaris']);
        $this->assertEquals(ReceivableMatchStatus::OVERPAYMENT_REQUIRES_REVIEW, $match->status);
        $this->assertSame('BRIVA_OVERPAYMENT_REQUIRES_REVIEW', $match->reasonCode);
        $this->assertSame('23400.00', $match->evidence['excess_amount']);

        $preview = $tuitionPaymentService->previewAllocation($f['org']->id, $receipt->id, ['allow_overpayment' => true]);
        $this->assertSame(6, $preview['planned_invoice_count']);
        $this->assertSame('453600.00', $preview['total_planned_allocated_amount']);
        $this->assertSame('23400.00', $preview['planned_overpayment_amount']);
        $this->assertSame('0.00', $preview['remaining_unallocated_amount']);

        $settlement = $tuitionPaymentService->allocateMulti(
            $f['org']->id,
            $receipt->id,
            [
                'allocation_date' => '2026-12-20',
                'allow_overpayment' => true,
                'idempotency_key' => 'cimanggu-overpay-1',
            ],
            $f['sekretaris']
        );

        $this->assertSame('453600.00', $settlement['total_allocated_amount']);
        $this->assertSame('23400.00', $settlement['overpayment_amount']);
        $this->assertSame('0.00', $settlement['remaining_unallocated_amount']);

        // Idempotent replay with same key returns same outcome without duplicating allocations
        $replay = $tuitionPaymentService->allocateMulti(
            $f['org']->id,
            $receipt->id,
            ['idempotency_key' => 'cimanggu-overpay-1'],
            $f['sekretaris']
        );
        $this->assertTrue($replay['replayed']);
        $this->assertSame('453600.00', $replay['total_allocated_amount']);

        // Verify Account 2200 & CreditBalance isolate exact Rp 23,400.00 and Bank 1120 debited exact Rp 477,000.00
        $credit = CounterpartyCreditBalance::withoutGlobalScopes()
            ->where('organization_id', $f['org']->id)
            ->where('counterparty_id', $profile->counterparty_id)
            ->firstOrFail();
        $this->assertSame('23400.00', (string) $credit->available_amount);

        $bankDebitDec = JournalLine::query()
            ->whereHas('journalEntry', fn ($q) => $q->where('organization_id', $f['org']->id)->where('status', JournalEntry::STATUS_POSTED))
            ->where('account_id', $f['accBank']->id)
            ->sum('debit');
        $this->assertSame(0, bccomp((string) $bankDebitDec, '477000.00', 2));

        $reconDec = $reconcileService->reconcile($f['org']->id, '2026-12-31');
        $this->assertTrue($reconDec['receivable_reconciliation']['is_balanced']);
        $this->assertSame('0.00', $reconDec['receivable_reconciliation']['discrepancy']);
        $this->assertSame('23400.00', $reconDec['liability_2200_attribution']['general_ledger_2200_balance']);
        $this->assertSame('23400.00', $reconDec['liability_2200_attribution']['attributed_credit_balance_subledger']);
        $this->assertTrue($reconDec['liability_2200_attribution']['is_attribution_within_gl']);

        // Issue January 2027 invoice (75,600.00) and apply Rp 23,400.00 credit via distinct Checker KETUA
        $janInv = $this->createTuitionInvoice(
            $f['org'],
            $f['billingType'],
            $f['bankAccount'],
            $profile,
            '2027-01',
            108,
            '700.00',
            $f['maker'],
            $f['sekretaris']
        );

        $creditService->approve($credit->id, $f['ketua']);
        $creditService->applyToInvoice(new ApplyCreditBalanceDTO(
            creditBalanceId: $credit->id,
            invoiceId: $janInv->id,
            amount: '23400.00',
            applicationDate: '2027-01-05',
            idempotencyKey: 'apply-cimanggu-jan-2027'
        ), $f['ketua']);

        $janInv->refresh();
        $this->assertEquals(InvoiceStatus::PARTIALLY_PAID, $janInv->status);
        $this->assertSame('52200.00', (string) $janInv->outstanding_amount);

        // Bank debit unchanged (no double debit), GL 2200 zeroed out, 1210 == 52,200.00
        $bankDebitJan = JournalLine::query()
            ->whereHas('journalEntry', fn ($q) => $q->where('organization_id', $f['org']->id)->where('status', JournalEntry::STATUS_POSTED))
            ->where('account_id', $f['accBank']->id)
            ->sum('debit');
        $this->assertSame(0, bccomp((string) $bankDebitJan, '477000.00', 2));

        $reconJan = $reconcileService->reconcile($f['org']->id, '2027-01-31');
        $this->assertSame('52200.00', $reconJan['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertSame('52200.00', $reconJan['receivable_reconciliation']['subledger_outstanding_total']);
        $this->assertSame('0.00', $reconJan['receivable_reconciliation']['discrepancy']);
        $this->assertSame('0.00', $reconJan['liability_2200_attribution']['general_ledger_2200_balance']);
        $this->assertTrue($reconJan['receivable_reconciliation']['is_balanced']);
        $this->assertTrue($reconJan['liability_2200_attribution']['is_attribution_within_gl']);
    }

    public function test_briva_partial_payment_and_unallocated_cap_route_cleanly(): void
    {
        $f = $this->bootstrapFixtures();
        $profileService = app(SchoolProfileService::class);
        $matchingService = app(ReceivableBankMatchingService::class);
        $tuitionPaymentService = app(TuitionPaymentService::class);

        $profile = $profileService->upsertProfile($f['org']->id, [
            'name' => 'MA Ma\'arif NU 01 Cilacap',
            'code' => 'SCH-MA-CLP01',
            'school_level' => 'MA',
            'affiliation_status' => 'murni',
            'briva_customer_id' => '03001',
            'briva_number' => '168100469103001',
        ], $f['maker']);

        $jul = $this->createTuitionInvoice($f['org'], $f['billingType'], $f['bankAccount'], $profile, '2026-07', 100, '1000.00', $f['maker'], $f['sekretaris']);
        $agu = $this->createTuitionInvoice($f['org'], $f['billingType'], $f['bankAccount'], $profile, '2026-08', 100, '1000.00', $f['maker'], $f['sekretaris']);

        // Case 1: Underpay oldest invoice -> PARTIAL_REQUIRES_REVIEW
        ['bizTx' => $partialTx] = $this->createIncomingTransferWithReceipt(
            $f['org'],
            $f['bankAccount'],
            $f['accRec'],
            '2026-07-22',
            '60000.00',
            'BRIVA 168100469103001 CICIL JULI',
            $f['maker']
        );
        $partialMatch = $matchingService->matchBusinessTransaction($partialTx, $f['sekretaris']);
        $this->assertEquals(ReceivableMatchStatus::PARTIAL_REQUIRES_REVIEW, $partialMatch->status);
        $this->assertSame('BRIVA_PARTIAL_PAYMENT_REQUIRES_REVIEW', $partialMatch->reasonCode);
        $this->assertSame('40000.00', $partialMatch->evidence['shortfall_amount']);

        // Case 2: 150,000 covers Juli full + 50% of Agustus -> BRIVA_MULTI_INVOICE_PARTIAL_REQUIRES_REVIEW
        ['bizTx' => $multiPartialTx, 'receipt' => $multiPartialReceipt] = $this->createIncomingTransferWithReceipt(
            $f['org'],
            $f['bankAccount'],
            $f['accRec'],
            '2026-08-10',
            '150000.00',
            'BRIVA 168100469103001 BAYAR 1.5 BLN',
            $f['maker']
        );
        $multiPartialMatch = $matchingService->matchBusinessTransaction($multiPartialTx, $f['sekretaris']);
        $this->assertEquals(ReceivableMatchStatus::PARTIAL_REQUIRES_REVIEW, $multiPartialMatch->status);
        $this->assertSame('BRIVA_MULTI_INVOICE_PARTIAL_REQUIRES_REVIEW', $multiPartialMatch->reasonCode);
        $this->assertSame('50000.00', $multiPartialMatch->evidence['shortfall_amount']);

        // Case 3: Pay 120,000 targeted ONLY to $jul with allow_overpayment = false -> caps at 100,000 leaving 20,000 unallocated
        ['receipt' => $capReceipt] = $this->createIncomingTransferWithReceipt(
            $f['org'],
            $f['bankAccount'],
            $f['accRec'],
            '2026-08-15',
            '120000.00',
            'Bayar Juli saja tanpa overpayment 2200',
            $f['maker'],
            counterpartyId: (int) $profile->counterparty_id
        );
        $capResult = $tuitionPaymentService->allocateMulti(
            $f['org']->id,
            $capReceipt->id,
            [
                'invoice_ids' => [$jul->id],
                'allow_overpayment' => false,
                'idempotency_key' => 'cap-without-2200',
            ],
            $f['sekretaris']
        );

        $this->assertSame('100000.00', $capResult['total_allocated_amount']);
        $this->assertSame('0.00', $capResult['overpayment_amount']);
        $this->assertSame('20000.00', $capResult['remaining_unallocated_amount']);
        $capReceipt->refresh();
        $this->assertEquals(PaymentReceiptStatus::PARTIALLY_ALLOCATED, $capReceipt->status);
        $agu->refresh();
        $this->assertSame('100000.00', (string) $agu->outstanding_amount);
    }

    public function test_anti_lapping_sod_cross_tenant_and_condition_b_unapplied_cash_guards(): void
    {
        $f = $this->bootstrapFixtures();
        $profileService = app(SchoolProfileService::class);
        $matchingService = app(ReceivableBankMatchingService::class);
        $tuitionPaymentService = app(TuitionPaymentService::class);
        $postingService = app(JournalPostingService::class);

        $profileA = $profileService->upsertProfile($f['org']->id, [
            'name' => 'SD Ma\'arif 01 Sidareja',
            'code' => 'SCH-SD-SDR01',
            'school_level' => 'SD',
            'affiliation_status' => 'murni',
            'briva_customer_id' => '04001',
            'briva_number' => '168100469104001',
        ], $f['maker']);

        $profileB = $profileService->upsertProfile($f['org']->id, [
            'name' => 'SD Ma\'arif 02 Sidareja',
            'code' => 'SCH-SD-SDR02',
            'school_level' => 'SD',
            'affiliation_status' => 'afiliasi',
            'briva_customer_id' => '04002',
            'briva_number' => '168100469104002',
        ], $f['maker']);

        $invA1 = $this->createTuitionInvoice($f['org'], $f['billingType'], $f['bankAccount'], $profileA, '2026-07', 100, '500.00', $f['maker'], $f['sekretaris']);
        $invA2 = $this->createTuitionInvoice($f['org'], $f['billingType'], $f['bankAccount'], $profileA, '2026-08', 100, '500.00', $f['maker'], $f['sekretaris']);
        $invB1 = $this->createTuitionInvoice($f['org'], $f['billingType'], $f['bankAccount'], $profileB, '2026-07', 100, '250.00', $f['maker'], $f['sekretaris']);

        // 1. RSK-06 Anti-lapping: School B pinned on tx, narrative cites School A BRIVA -> AMBIGUOUS mismatch
        ['bizTx' => $lappingTx] = $this->createIncomingTransferWithReceipt(
            $f['org'],
            $f['bankAccount'],
            $f['accRec'],
            '2026-07-18',
            '50000.00',
            'TRF BRIVA 168100469104001',
            $f['maker'],
            counterpartyId: (int) $profileB->counterparty_id
        );
        $lappingRes = $matchingService->matchBusinessTransaction($lappingTx, $f['sekretaris']);
        $this->assertEquals(ReceivableMatchStatus::AMBIGUOUS, $lappingRes->status);
        $this->assertSame('COUNTERPARTY_MISMATCH_WITH_BRIVA', $lappingRes->reasonCode);

        // 2. Self-allocation SoD blocked (Maker cannot allocate own receipt)
        ['receipt' => $sodReceipt] = $this->createIncomingTransferWithReceipt(
            $f['org'],
            $f['bankAccount'],
            $f['accRec'],
            '2026-08-20',
            '100000.00',
            'Bayar 2 bulan SD 01',
            $f['maker'],
            counterpartyId: (int) $profileA->counterparty_id
        );
        $this->expectExceptionOnce(
            PaymentReceiptSelfApprovalException::class,
            fn () => $tuitionPaymentService->allocateMulti($f['org']->id, $sodReceipt->id, [], $f['maker'])
        );

        // 3. Cross-school invoice_ids blocked
        $this->expectExceptionOnce(
            InvalidArgumentException::class,
            fn () => $tuitionPaymentService->allocateMulti($f['org']->id, $sodReceipt->id, [
                'invoice_ids' => [$invB1->id],
            ], $f['sekretaris'])
        );

        // 4. Cross-tenant blocked
        $otherOrg = Organization::create([
            'code' => 'P174-OTHER',
            'name' => 'Org Lain P174',
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->expectExceptionOnce(
            CrossTenantViolationException::class,
            fn () => $tuitionPaymentService->allocateMulti($otherOrg->id, $sodReceipt->id, [], $f['sekretaris'])
        );

        // 5. Condition B: BusinessTransaction ALREADY posted to Account 2200 -> multi-month allocation MUST reclassify 2200->1210 with ZERO duplicate Bank debit
        $bankBeforeCondB = (string) JournalLine::query()
            ->whereHas('journalEntry', fn ($q) => $q->where('organization_id', $f['org']->id)->where('status', JournalEntry::STATUS_POSTED))
            ->where('account_id', $f['accBank']->id)
            ->sum('debit');

        ['bizTx' => $condBBizTx, 'receipt' => $condBReceipt] = $this->createIncomingTransferWithReceipt(
            $f['org'],
            $f['bankAccount'],
            $f['accUnapplied'],
            '2026-08-25',
            '100000.00',
            'Unapplied BRIVA 168100469104001',
            $f['maker'],
            counterpartyId: (int) $profileA->counterparty_id
        );

        $unappliedDraft = $postingService->createDraft([
            'organization_id' => $f['org']->id,
            'entry_date' => '2026-08-25',
            'entry_type' => JournalEntry::TYPE_PAYMENT,
            'business_transaction_id' => $condBBizTx->id,
            'description' => 'Unapplied cash receipt 100k',
            'lines' => [
                ['account_id' => $f['accBank']->id, 'line_number' => 1, 'debit' => '100000.00', 'credit' => '0.00', 'bank_account_id' => $f['bankAccount']->id],
                ['account_id' => $f['accUnapplied']->id, 'line_number' => 2, 'debit' => '0.00', 'credit' => '100000.00', 'counterparty_id' => $profileA->counterparty_id],
            ],
        ], $f['maker']);
        $postedUnapplied = $postingService->post($unappliedDraft, $f['ketua']);
        $condBBizTx->update(['status' => 'posted', 'posted_journal_entry_id' => $postedUnapplied->id]);

        $condBResult = $tuitionPaymentService->allocateMulti(
            $f['org']->id,
            $condBReceipt->id,
            [
                'allocation_date' => '2026-08-26',
                'invoice_ids' => [$invA1->id, $invA2->id],
                'idempotency_key' => 'cond-b-2m',
            ],
            $f['sekretaris']
        );

        $this->assertSame(2, $condBResult['allocated_count']);
        $this->assertSame('100000.00', $condBResult['total_allocated_amount']);

        $bankAfterCondB = (string) JournalLine::query()
            ->whereHas('journalEntry', fn ($q) => $q->where('organization_id', $f['org']->id)->where('status', JournalEntry::STATUS_POSTED))
            ->where('account_id', $f['accBank']->id)
            ->sum('debit');
        // Exact +100,000.00 from initial 2200 deposit; ZERO extra Bank debit from the 2 invoice allocations!
        $this->assertSame(0, bccomp(bcsub($bankAfterCondB, $bankBeforeCondB, 2), '100000.00', 2));
    }

    /**
     * @param  class-string<\Throwable>  $expectedClass
     */
    private function expectExceptionOnce(string $expectedClass, callable $fn): void
    {
        try {
            $fn();
            $this->fail("Expected {$expectedClass} to be thrown.");
        } catch (\Throwable $e) {
            $this->assertInstanceOf($expectedClass, $e);
        }
    }
}
