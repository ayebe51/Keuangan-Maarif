<?php

declare(strict_types=1);

namespace App\Domain\Migration\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Fund\Services\FundGlReconciliationService;
use App\Domain\Fund\Services\FundRealizationService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\DTOs\ResolveUnappliedPaymentDTO;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Domain\Receivable\Services\UnappliedPaymentResolutionService;
use App\Domain\Reconciliation\Models\Reconciliation;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Orchestrates Subphase P20.5 (Official Foundation Cut-Off 1 Juli 2026 & Pink Block Remediation):
 *
 * Strictly idempotent, DEC-002 compliant (Maker != Checker), P14.4 immutability safe
 * (zero in-place SQL edits on posted journals; uses formal JournalPostingService, InvoiceService,
 * UnappliedPaymentResolutionService, FundAllocationService, and FundRealizationService), and
 * verifies 0.00 variance on Subledger-to-GL tie-outs (1210 & 21xx) + bank reconciliations.
 */
class Juli2026CutOffRemediationService
{
    public const OPENING_DATE = '2026-07-01';

    public const HISTORICAL_DUE_DATE = '2026-06-30';

    public const CLOSING_DATE = '2026-07-31';

    public function __construct(
        protected FiscalPeriodService $fiscalPeriodService,
        protected JournalPostingService $journalPostingService,
        protected InvoiceService $invoiceService,
        protected UnappliedPaymentResolutionService $unappliedResolutionService,
        protected FundAllocationService $fundAllocationService,
        protected FundRealizationService $fundRealizationService,
        protected SubledgerGlReconciliationService $receivableReconService,
        protected FundGlReconciliationService $fundReconService,
        protected ReconciliationSessionService $reconciliationSessionService,
    ) {}

    /**
     * Returns exact 9 school-level opening receivables for 1315 (LKS Ke-NU-an II MTs 25/26),
     * summing to Rp 11.108.500,00 per SUP-03.
     *
     * @return list<array{key: string, counterparty_code: string, name: string, amount: string}>
     */
    public static function lks1315OpeningSpecs(): array
    {
        return [
            ['key' => '1315-MTS-MIFHUDA-KPG', 'counterparty_code' => 'MTS-MIFHUDA-KPG', 'name' => 'MTs Miftahul Huda Karangpucung', 'amount' => '994500.00'],
            ['key' => '1315-SMP-WANAREJA-01', 'counterparty_code' => 'SMP-WANAREJA-01', 'name' => "SMP Ma'arif NU 01 Wanareja", 'amount' => '442000.00'],
            ['key' => '1315-MTS-PATIMUAN', 'counterparty_code' => 'MTS-PATIMUAN', 'name' => "MTs Ma'arif Patimuan", 'amount' => '227500.00'],
            ['key' => '1315-MTS-NURULHUDA-KPG', 'counterparty_code' => 'MTS-NURULHUDA-KPG', 'name' => 'MTs Nurul Huda Karangpucung', 'amount' => '1332500.00'],
            ['key' => '1315-MTS-BANUMANGUN', 'counterparty_code' => 'MTS-BANUMANGUN', 'name' => 'MTs Banumangun Kedungreja', 'amount' => '2112500.00'],
            ['key' => '1315-MTS-NH-PATIMUAN', 'counterparty_code' => 'MTS-NH-PATIMUAN', 'name' => 'MTs Nurul Huda Patimuan', 'amount' => '1033500.00'],
            ['key' => '1315-MTS-MUKAROMAH-SMP', 'counterparty_code' => 'MTS-MUKAROMAH-SMP', 'name' => 'MTs Al Mukaromah Sampang', 'amount' => '1579500.00'],
            ['key' => '1315-MTS-MAFATIHUL-KPG', 'counterparty_code' => 'MTS-MAFATIHUL-KPG', 'name' => 'MTs Mafatikhul Huda', 'amount' => '3009500.00'],
            ['key' => '1315-SMP-MAJENANG-01', 'counterparty_code' => 'SMP-MAJENANG-01', 'name' => "SMP Ma'arif NU 01 Majenang", 'amount' => '377000.00'],
        ];
    }

    /**
     * Executes idempotent P20.5 Cut-Off 1 Juli 2026 remediation for a tenant organization.
     *
     * @return array<string, mixed>
     */
    public function execute(int $organizationId, User $maker, User $checker): array
    {
        $this->assertValidActors($organizationId, $maker, $checker);

        $period = $this->fiscalPeriodService->ensureDateInOpenPeriod(self::OPENING_DATE, $organizationId);
        if ($period->isClosed()) {
            throw new RuntimeException("Periode {$period->code} berstatus closed dan tidak dapat diremediasi.");
        }

        return DB::transaction(function () use ($organizationId, $maker, $checker): array {
            $accounts = Account::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->get()
                ->keyBy('code')
                ->all();

            $this->ensureMasterRemediationRecords($organizationId, $accounts);

            // Step 1: Opening AR 1314 adjustment (+14,760,500.00 -> 170,271,020.00 total opening)
            $ar1314Stats = $this->remediateOpeningAr1314($organizationId, $maker, $checker);

            // Step 2: Opening AR 1315 (9 invoices = 11,108,500.00) + resolve 4 unapplied receipts (2,996,500.00)
            $ar1315Stats = $this->remediate1315AndReceipts($organizationId, $maker, $checker);

            // Step 3: Supersede 2217 9M carve-out (+9,123,300.00 to 2217 & restore +9,000,000.00 to FND-HIST-BRIVA)
            $fund2217Stats = $this->remediateFund2217AndHistorical($organizationId, $accounts, $maker, $checker);

            // Step 4: SK Guru 4103 50/50 split (22,550,000.00 from 4110 -> FND-2221-SK-26 [2150])
            $skStats = $this->remediateSk50Split($organizationId, $accounts, $maker, $checker);

            // Step 5: SAKOMA 4126 (Opening FND-SAKOMA 25,502,240.00 + reverse JE 5120 + FundRealization 3,000,000.00)
            $sakomaStats = $this->remediateSakoma($organizationId, $accounts, $maker, $checker);

            // Step 6: Non-Fund P&L / 2200 reclassifications (MANUJER 25M, Faozan 30M, Overpay 51k & Refund 100k)
            $reclassStats = $this->remediateActivityAndUnappliedAdjustments($organizationId, $accounts, $maker, $checker);

            // Step 7: Separate Cash 1110 vs Kasbon 1220 (14,150,000.00) & Opname Adjustment (+6,848,083.00)
            $cashStats = $this->remediateCashAndKasbon($organizationId, $accounts, $maker, $checker);

            // Step 8: Refresh & re-finalize completed July reconciliations with P20.1 opening boundary & Kas opname
            $reconStats = $this->refreshAndCloseReconciliations($organizationId, $maker, $checker);

            // Step 9: Enforce zero variance on Subledger-to-GL gates
            $arGate = $this->receivableReconService->reconcile($organizationId, self::CLOSING_DATE, $checker);
            $fundGate = $this->fundReconService->reconcile($organizationId, self::CLOSING_DATE, $checker, writeAudit: false);

            $arBalanced = ($arGate['receivable_reconciliation']['is_balanced'] ?? false) === true;
            $fundBalanced = ($fundGate['summary']['is_balanced'] ?? false) === true;

            if (! $arBalanced || ! $fundBalanced) {
                throw new RuntimeException(
                    'Remediasi P20.5 gagal tie-out subledger: '.json_encode([
                        'ar_balanced' => $arBalanced,
                        'fund_balanced' => $fundBalanced,
                        'fund_exceptions' => $fundGate['exceptions'] ?? [],
                    ])
                );
            }

            AuditService::log(
                action: 'JULI_2026_CUTOFF_REMEDIATED_P205',
                modelType: Account::class,
                modelId: $organizationId,
                newValues: [
                    'ar_1314' => $ar1314Stats,
                    'ar_1315' => $ar1315Stats,
                    'fund_2217_and_hist' => $fund2217Stats,
                    'sk_50_split' => $skStats,
                    'sakoma' => $sakomaStats,
                    'reclassifications' => $reclassStats,
                    'cash_and_kasbon' => $cashStats,
                    'reconciliations_refreshed' => $reconStats,
                ],
                notes: 'Remediasi resmi Cut-Off 1 Juli 2026 & Blok Merah Muda (P20.5) berhasil dan terverifikasi seimbang.',
                userId: $checker->id,
                organizationId: $organizationId
            );

            return [
                'ar_1314' => $ar1314Stats,
                'ar_1315' => $ar1315Stats,
                'fund_2217_and_hist' => $fund2217Stats,
                'sk_50_split' => $skStats,
                'sakoma' => $sakomaStats,
                'reclassifications' => $reclassStats,
                'cash_and_kasbon' => $cashStats,
                'reconciliations_refreshed' => $reconStats,
                'gates' => [
                    'ar_subledger_balanced' => $arBalanced,
                    'fund_subledger_balanced' => $fundBalanced,
                ],
            ];
        });
    }

    /**
     * @param  array<string, Account>  $accounts
     */
    private function ensureMasterRemediationRecords(int $organizationId, array &$accounts): void
    {
        if (! isset($accounts['1220'])) {
            $parent1200 = $accounts['1200'] ?? null;
            $accounts['1220'] = Account::withoutGlobalScopes()->firstOrCreate(
                ['organization_id' => $organizationId, 'code' => '1220'],
                [
                    'parent_id' => $parent1200?->id,
                    'account_type' => Account::TYPE_ASSET,
                    'normal_balance' => Account::BALANCE_DEBIT,
                    'name' => 'Piutang Karyawan / Kasbon',
                    'is_postable' => true,
                    'sort_order' => 32,
                    'is_active' => true,
                ]
            );
        }

        foreach ([
            ['code' => 'MTS-NH-PATIMUAN', 'name' => 'MTs Nurul Huda Patimuan'],
            ['code' => 'MTS-MAFATIHUL-KPG', 'name' => 'MTs Mafatikhul Huda'],
        ] as $cp) {
            Counterparty::withoutGlobalScopes()->firstOrCreate(
                ['organization_id' => $organizationId, 'code' => $cp['code']],
                ['role' => Counterparty::ROLE_SCHOOL, 'name' => $cp['name'], 'is_active' => true]
            );
        }

        $acc2150 = $accounts['2150'] ?? throw new RuntimeException('Akun 2150 belum tersedia.');

        foreach ([
            [
                'code' => 'FND-2221-SK-26',
                'legacy_code' => '2221',
                'name' => 'Alokasi Ops SK Guru 2026 (Porsi 50%)',
                'budget_amount' => '22550000.00',
            ],
            [
                'code' => 'FND-SAKOMA',
                'legacy_code' => '4126',
                'name' => 'Dana Kegiatan SAKOMA PC LP Ma\'arif',
                'budget_amount' => '25502240.00',
            ],
        ] as $fundSpec) {
            Fund::withoutGlobalScopes()->firstOrCreate(
                ['organization_id' => $organizationId, 'code' => $fundSpec['code']],
                [
                    'name' => $fundSpec['name'],
                    'fund_type' => Fund::TYPE_RESTRICTED,
                    'account_id' => $acc2150->id,
                    'academic_year' => '2025/2026',
                    'legacy_code' => $fundSpec['legacy_code'],
                    'budget_amount' => $fundSpec['budget_amount'],
                    'description' => "Dana program terikat P20.5 ({$fundSpec['code']})",
                    'status' => Fund::STATUS_ACTIVE,
                    'is_active' => true,
                ]
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function remediateOpeningAr1314(int $organizationId, User $maker, User $checker): array
    {
        $marker = '[P20.5-AR:1314-ADJ]';
        $existing = Receivable::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('description', 'LIKE', $marker.'%')
            ->first();

        if ($existing) {
            return ['status' => 'skipped', 'amount' => (string) $existing->original_amount];
        }

        $school = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', 'SCH-COHORT-LPM')
            ->firstOrFail();

        $billingType = BillingType::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', 'AR_1314_MODUL2_2526')
            ->firstOrFail();

        $amount = '14760500.00';
        $dto = new CreateInvoiceDTO(
            organizationId: $organizationId,
            counterpartyId: $school->id,
            bankAccountId: null,
            receivableType: ReceivableType::OPENING_BALANCE->value,
            billingPeriod: 'OP-1314-ADJ',
            issueDate: self::OPENING_DATE,
            dueDate: self::HISTORICAL_DUE_DATE,
            description: "{$marker} Penyesuaian Saldo Awal Piutang Modul MI S2 2025/2026 (CONF-14: 170.271.020 vs 155.510.520)",
            items: [
                new InvoiceItemDTO(
                    billingTypeId: $billingType->id,
                    itemName: 'Penyesuaian Saldo Awal Piutang 1314 (SUP-02)',
                    quantity: 1,
                    unitPrice: $amount,
                    tariffVersionId: null,
                    notes: 'CONF-14 SUP-02 subledger reconciliation'
                ),
            ],
            discountAmount: '0.00'
        );

        $draft = $this->invoiceService->createDraft($dto, $maker);
        $approved = $this->invoiceService->approve($draft, $checker);
        $this->invoiceService->issue($approved, $checker);

        return ['status' => 'created', 'amount' => $amount];
    }

    /**
     * @return array<string, mixed>
     */
    private function remediate1315AndReceipts(int $organizationId, User $maker, User $checker): array
    {
        $billingType = BillingType::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', 'AR_1315_LKS2_MTS_2526')
            ->firstOrFail();

        $counterparties = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->get()
            ->keyBy('code')
            ->all();

        $invoicesByCounterpartyId = [];
        $createdInvoices = 0;

        foreach (self::lks1315OpeningSpecs() as $spec) {
            $marker = "[P20.5-AR:{$spec['key']}]";
            $existing = Receivable::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('description', 'LIKE', $marker.'%')
                ->first();

            $school = $counterparties[$spec['counterparty_code']]
                ?? throw new RuntimeException("Counterparty '{$spec['counterparty_code']}' tidak ditemukan.");

            if ($existing) {
                $invoicesByCounterpartyId[(int) $school->id] = $existing;

                continue;
            }

            $dto = new CreateInvoiceDTO(
                organizationId: $organizationId,
                counterpartyId: $school->id,
                bankAccountId: null,
                receivableType: ReceivableType::OPENING_BALANCE->value,
                billingPeriod: 'OP-1315',
                issueDate: self::OPENING_DATE,
                dueDate: self::HISTORICAL_DUE_DATE,
                description: "{$marker} Piutang Awal LKS Ke-NU-an II MTs 2025/2026 — {$spec['name']}",
                items: [
                    new InvoiceItemDTO(
                        billingTypeId: $billingType->id,
                        itemName: "Piutang Awal LKS II MTs 25/26 — {$spec['name']}",
                        quantity: 1,
                        unitPrice: $spec['amount'],
                        tariffVersionId: null,
                        notes: 'SUP-03 Opening AR 1315 per 1 Juli 2026'
                    ),
                ],
                discountAmount: '0.00'
            );

            $draft = $this->invoiceService->createDraft($dto, $maker);
            $approved = $this->invoiceService->approve($draft, $checker);
            $issued = $this->invoiceService->issue($approved, $checker);
            $invoicesByCounterpartyId[(int) $school->id] = $issued;
            $createdInvoices++;
        }

        // Resolve 1315 unapplied receipts from 2200 -> 1210 via UnappliedPaymentResolutionService
        $resolvedReceipts = 0;
        $resolvedTotal = '0.00';

        $pendingReceipts = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('reference_number', '1315')
            ->where('unallocated_amount', '>', '0')
            ->orderBy('id')
            ->get();

        foreach ($pendingReceipts as $receipt) {
            $cpId = (int) $receipt->counterparty_id;
            $targetInvoice = $invoicesByCounterpartyId[$cpId] ?? null;
            if (! $targetInvoice) {
                throw new RuntimeException("Invoice 1315 untuk counterparty #{$cpId} belum tersedia untuk receipt #{$receipt->id}.");
            }

            $amt = Money::of((string) $receipt->unallocated_amount)->getAmount();

            $dto = new ResolveUnappliedPaymentDTO(
                paymentReceiptId: (int) $receipt->id,
                counterpartyId: $cpId,
                invoiceId: (int) $targetInvoice->id,
                allocationAmount: $amt,
                resolutionDate: $receipt->receipt_date?->format('Y-m-d') ?? self::CLOSING_DATE,
                allowPartial: true,
                allowOverpayment: false,
                parkAsCredit: false,
                notes: 'P20.5 SUP-03: Resolusi pelunasan LKS Ke-NU-an II MTs (1315) dari 2200 ke 1210',
                idempotencyKey: "P205-RESOLVE-1315-REC-{$receipt->id}"
            );

            $this->unappliedResolutionService->resolve($dto, $checker);
            $resolvedReceipts++;
            $resolvedTotal = bcadd($resolvedTotal, $amt, 2);
        }

        return [
            'opening_invoices_created' => $createdInvoices,
            'receipts_resolved' => $resolvedReceipts,
            'resolved_total' => $resolvedTotal,
        ];
    }

    /**
     * @param  array<string, Account>  $accounts
     * @return array<string, mixed>
     */
    private function remediateFund2217AndHistorical(int $organizationId, array $accounts, User $maker, User $checker): array
    {
        $acc3100Id = (int) $accounts['3100']->id;
        $applied = [];

        $topUpSpecs = [
            [
                'idem' => 'P205-FND-2217-TOPUP',
                'fund_code' => 'FND-2217-LKS2-25',
                'amount' => '9123300.00',
                'description' => 'P20.5 SUP-03 (N97): Top-up kewajiban eksternal riil LKS II MTs 25/26 menjadi Rp 18.123.300,00',
            ],
            [
                'idem' => 'P205-FND-HIST-RESTORE-9M',
                'fund_code' => 'FND-HIST-BRIVA',
                'amount' => '9000000.00',
                'description' => 'P20.5: Pemulihan potongan carve-out sintetis P13 Rp 9.000.000,00 ke FND-HIST-BRIVA',
            ],
        ];

        foreach ($topUpSpecs as $spec) {
            $fund = Fund::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', $spec['fund_code'])
                ->firstOrFail();

            $created = $this->createAndPostFundAllocation(
                organizationId: $organizationId,
                fund: $fund,
                sourceType: FundAllocation::SOURCE_INTERNAL_EARMARK,
                sourceAccountId: $acc3100Id,
                amount: $spec['amount'],
                date: self::OPENING_DATE,
                description: $spec['description'],
                idempotencyKey: $spec['idem'],
                maker: $maker,
                checker: $checker
            );

            $applied[$spec['fund_code']] = ['status' => $created ? 'created' : 'skipped', 'amount' => $spec['amount']];
        }

        return $applied;
    }

    /**
     * @param  array<string, Account>  $accounts
     * @return array<string, mixed>
     */
    private function remediateSk50Split(int $organizationId, array $accounts, User $maker, User $checker): array
    {
        $fundSk = Fund::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', 'FND-2221-SK-26')
            ->firstOrFail();

        $total4103 = (string) (BusinessTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('description', 'LIKE', '%[4103]%')
            ->sum('amount') ?? '0.00');

        if (bccomp(Money::of($total4103)->getAmount(), '0.00', 2) <= 0) {
            return ['status' => 'skipped_no_4103', 'amount' => '0.00'];
        }

        $halfAmount = bcdiv(Money::of($total4103)->getAmount(), '2', 2);
        $created = $this->createAndPostFundAllocation(
            organizationId: $organizationId,
            fund: $fundSk,
            sourceType: FundAllocation::SOURCE_INTERNAL_EARMARK,
            sourceAccountId: (int) $accounts['4110']->id,
            amount: $halfAmount,
            date: self::CLOSING_DATE,
            description: 'P20.5 CONF-06: Split 50% Hak Program SK Guru 2026 dari Pendapatan 4110 ke FND-2221-SK-26 (2150)',
            idempotencyKey: 'P205-SK26-SPLIT-50',
            maker: $maker,
            checker: $checker
        );

        return ['status' => $created ? 'created' : 'skipped', 'amount' => $halfAmount];
    }

    /**
     * @param  array<string, Account>  $accounts
     * @return array<string, mixed>
     */
    private function remediateSakoma(int $organizationId, array $accounts, User $maker, User $checker): array
    {
        $fundSakoma = Fund::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', 'FND-SAKOMA')
            ->firstOrFail();

        // 1. Opening SAKOMA allocation (25,502,240.00 per 6. JUNI!RKR!D66)
        $allocCreated = $this->createAndPostFundAllocation(
            organizationId: $organizationId,
            fund: $fundSakoma,
            sourceType: FundAllocation::SOURCE_INTERNAL_EARMARK,
            sourceAccountId: (int) $accounts['3100']->id,
            amount: '25502240.00',
            date: self::OPENING_DATE,
            description: 'P20.5 CONF-05: Saldo Awal Dana Kegiatan SAKOMA per 1 Juli 2026 (6. JUNI!RKR!D66)',
            idempotencyKey: 'P205-SAKOMA-OPENING',
            maker: $maker,
            checker: $checker
        );

        $sakomaAlloc = FundAllocation::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('idempotency_key', 'P205-SAKOMA-OPENING')
            ->firstOrFail();

        // 2. Locate [4126] DP Banner SAKOMA 3,000,000.00 posted to 5120
        $btSakoma = BusinessTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('description', 'LIKE', '%[4126]%')
            ->where('amount', '3000000.00')
            ->first();

        $realizedCreated = false;
        if ($btSakoma) {
            $bankTx = $btSakoma->bankTransaction;
            $postedJe = $btSakoma->posted_journal_entry_id
                ? JournalEntry::withoutGlobalScopes()->find($btSakoma->posted_journal_entry_id)
                : null;

            // Reverse original 5120 expense entry if not yet reversed
            if ($postedJe && $postedJe->isPosted() && ! $postedJe->isReversed()) {
                $this->journalPostingService->reverse(
                    $postedJe,
                    $checker,
                    '2026-07-30',
                    'P20.5 CONF-05: Reklasifikasi 4126 DP Banner SAKOMA dari Beban 5120 ke Fund Subledger FND-SAKOMA'
                );
            }

            // Create and approve FundRealization for the 3,000,000.00 disbursement via Giro 304
            $realIdem = 'P205-SAKOMA-DP-BANNER-3M';
            $existingReal = FundRealization::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('idempotency_key', $realIdem)
                ->first();

            if (! $existingReal && $bankTx) {
                $realDraft = $this->fundRealizationService->createDraft([
                    'organization_id' => $organizationId,
                    'fund_allocation_id' => $sakomaAlloc->id,
                    'bank_account_id' => (int) $bankTx->bank_account_id,
                    'realization_date' => '2026-07-30',
                    'amount' => '3000000.00',
                    'description' => 'P20.5 CONF-05: Realisasi DP Banner & Bendera Pramuka SAKOMA (4126)',
                    'reference_document' => $postedJe?->entry_number ?? 'BT-4126',
                ], $maker, $realIdem);

                $this->fundRealizationService->submit($realDraft->id, $maker);
                $this->fundRealizationService->approveAndPost($realDraft->id, $checker);
                $realizedCreated = true;
            }
        }

        return [
            'opening_allocation' => $allocCreated ? 'created' : 'skipped',
            'realization_3m' => $realizedCreated ? 'created' : 'skipped',
        ];
    }

    /**
     * @param  array<string, Account>  $accounts
     * @return array<string, mixed>
     */
    private function remediateActivityAndUnappliedAdjustments(int $organizationId, array $accounts, User $maker, User $checker): array
    {
        $entries = [
            [
                'ref' => 'P205-ADJ-MANUJER-25M',
                'date' => '2026-07-13',
                'desc' => 'P20.5 CONF-11: Reklasifikasi Penyaluran Pembangunan Masjid MANUJER (ABAS ROSADI) keluar dari Beban Ops 5100 ke 5400',
                'lines' => [
                    ['account_id' => $accounts['5400']->id, 'debit' => '25000000.00', 'credit' => '0.00'],
                    ['account_id' => $accounts['5100']->id, 'debit' => '0.00', 'credit' => '25000000.00'],
                ],
            ],
            [
                'ref' => 'P205-ADJ-FAOZAN-30M',
                'date' => '2026-07-27',
                'desc' => 'P20.5 CONF-10: Reklasifikasi Faozan Pelunasan Buku dari Pendapatan Lain-lain 4300 ke Pendapatan Program/Barang 4120',
                'lines' => [
                    ['account_id' => $accounts['4300']->id, 'debit' => '30000000.00', 'credit' => '0.00'],
                    ['account_id' => $accounts['4120']->id, 'debit' => '0.00', 'credit' => '30000000.00'],
                ],
            ],
            [
                'ref' => 'P205-ADJ-WELAHAN-OB-2200',
                'date' => self::OPENING_DATE,
                'desc' => 'P20.5: Pengakuan Saldo Awal Titipan Kelebihan Transfer Pra-Juli (MI Welahan) ke 2200 Unapplied Cash',
                'lines' => [
                    ['account_id' => $accounts['3100']->id, 'debit' => '50000.00', 'credit' => '0.00'],
                    ['account_id' => $accounts['2200']->id, 'debit' => '0.00', 'credit' => '50000.00'],
                ],
            ],
            [
                'ref' => 'P205-ADJ-OVERPAY-51K',
                'date' => self::CLOSING_DATE,
                'desc' => 'P20.5: Reklasifikasi Kelebihan Transfer Masuk (MI Muktisari 50.000 + MI Panisihan 1.000) dari 4300 ke 2200',
                'lines' => [
                    ['account_id' => $accounts['4300']->id, 'debit' => '51000.00', 'credit' => '0.00'],
                    ['account_id' => $accounts['2200']->id, 'debit' => '0.00', 'credit' => '51000.00'],
                ],
            ],
            [
                'ref' => 'P205-ADJ-REFUND-100K',
                'date' => self::CLOSING_DATE,
                'desc' => 'P20.5: Reklasifikasi Pengembalian Kelebihan Transfer (Welahan 50.000 + Muktisari 50.000) keluar dari 5100/5200 ke 2200',
                'lines' => [
                    ['account_id' => $accounts['2200']->id, 'debit' => '100000.00', 'credit' => '0.00'],
                    ['account_id' => $accounts['5100']->id, 'debit' => '0.00', 'credit' => '50000.00'],
                    ['account_id' => $accounts['5200']->id, 'debit' => '0.00', 'credit' => '50000.00'],
                ],
            ],
        ];

        $posted = 0;
        $skipped = 0;
        foreach ($entries as $item) {
            if ($this->postIdempotentAdjustment($organizationId, $item['ref'], $item['date'], $item['desc'], $item['lines'], $maker, $checker)) {
                $posted++;
            } else {
                $skipped++;
            }
        }

        return ['posted' => $posted, 'skipped' => $skipped];
    }

    /**
     * @param  array<string, Account>  $accounts
     * @return array<string, mixed>
     */
    private function remediateCashAndKasbon(int $organizationId, array $accounts, User $maker, User $checker): array
    {
        $cashBank = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('account_number', 'KAS-TUNAI-01')
            ->first();

        $posted = 0;
        $skipped = 0;

        $entries = [
            [
                'ref' => 'P205-ADJ-KASBON-14150K',
                'date' => self::CLOSING_DATE,
                'desc' => 'P20.5 CONF-03: Pemisahan Piutang Karyawan / Kasbon (1220) dari Kas Tunai (1110) sesuai Blok Merah Muda K70',
                'lines' => [
                    ['account_id' => $accounts['1220']->id, 'debit' => '14150000.00', 'credit' => '0.00'],
                    ['account_id' => $accounts['1110']->id, 'debit' => '0.00', 'credit' => '14150000.00', 'bank_account_id' => $cashBank?->id],
                ],
            ],
            [
                'ref' => 'P205-ADJ-OPNAME-6848K',
                'date' => self::CLOSING_DATE,
                'desc' => 'P20.5 CONF-03: Penyesuaian Opname Fisik Kas Historis (+Rp 6.848.083,00) ke 3100 sehingga 1110 = Rp 89.544.000,00 (B88)',
                'lines' => [
                    ['account_id' => $accounts['1110']->id, 'debit' => '6848083.00', 'credit' => '0.00', 'bank_account_id' => $cashBank?->id],
                    ['account_id' => $accounts['3100']->id, 'debit' => '0.00', 'credit' => '6848083.00'],
                ],
            ],
        ];

        foreach ($entries as $item) {
            if ($this->postIdempotentAdjustment($organizationId, $item['ref'], $item['date'], $item['desc'], $item['lines'], $maker, $checker)) {
                $posted++;
            } else {
                $skipped++;
            }
        }

        return ['posted' => $posted, 'skipped' => $skipped];
    }

    /**
     * @return array<string, int>
     */
    private function refreshAndCloseReconciliations(int $organizationId, User $maker, User $checker): array
    {
        $recons = Reconciliation::withoutGlobalScopes()
            ->with('bankAccount')
            ->where('organization_id', $organizationId)
            ->where('period_start', self::OPENING_DATE)
            ->where('period_end', self::CLOSING_DATE)
            ->orderBy('id')
            ->get();

        $refreshed = 0;
        foreach ($recons as $recon) {
            $wasCompleted = $recon->isCompleted();
            if ($wasCompleted) {
                $this->reconciliationSessionService->reopen(
                    (int) $recon->id,
                    $maker,
                    'P20.5: Refresh saldo awal rekonsiliasi P20.1 & opname kas fisik Juli 2026'
                );
            }

            $overrideEnding = $recon->bankAccount?->account_number === 'KAS-TUNAI-01'
                ? '89544000.00'
                : null;

            $this->reconciliationSessionService->refreshBalances(
                reconciliationId: (int) $recon->id,
                actor: $maker,
                overrideStatementEndingBalance: $overrideEnding
            );

            $recon->refresh();
            if ($recon->status === Reconciliation::STATUS_IN_PROGRESS || $recon->status === Reconciliation::STATUS_DRAFT) {
                $this->reconciliationSessionService->submit((int) $recon->id, $maker);
            }
            $this->reconciliationSessionService->approveAndFinalize((int) $recon->id, $checker);
            $refreshed++;
        }

        return ['refreshed_count' => $refreshed];
    }

    private function createAndPostFundAllocation(
        int $organizationId,
        Fund $fund,
        string $sourceType,
        int $sourceAccountId,
        string $amount,
        string $date,
        string $description,
        string $idempotencyKey,
        User $maker,
        User $checker
    ): bool {
        $existing = FundAllocation::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            if ($existing->status === FundAllocation::STATUS_DRAFT) {
                $this->fundAllocationService->submit($existing->id, $maker);
                $existing->refresh();
            }
            if ($existing->status === FundAllocation::STATUS_PENDING_APPROVAL) {
                $this->fundAllocationService->approveAndPost($existing->id, $checker);

                return true;
            }

            return false;
        }

        $draft = $this->fundAllocationService->createDraft([
            'organization_id' => $organizationId,
            'fund_id' => $fund->id,
            'allocation_date' => $date,
            'source_type' => $sourceType,
            'source_account_id' => $sourceAccountId,
            'allocated_amount' => $amount,
            'description' => $description,
        ], $maker, $idempotencyKey);

        $this->fundAllocationService->submit($draft->id, $maker);
        $this->fundAllocationService->approveAndPost($draft->id, $checker);

        return true;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function postIdempotentAdjustment(
        int $organizationId,
        string $reference,
        string $date,
        string $description,
        array $lines,
        User $maker,
        User $checker
    ): bool {
        $existing = JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('reference', $reference)
            ->whereIn('status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
            ->exists();

        if ($existing) {
            return false;
        }

        $draft = $this->journalPostingService->createDraft([
            'organization_id' => $organizationId,
            'entry_date' => $date,
            'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
            'reference' => $reference,
            'description' => $description,
            'lines' => $lines,
        ], $maker);

        JournalEntrySource::create([
            'organization_id' => $organizationId,
            'journal_entry_id' => $draft->id,
            'source_type' => JournalEntrySource::TYPE_RECONCILIATION_ADJUSTMENT,
            'source_id' => $draft->id,
            'leg_role' => JournalEntrySource::ROLE_PRIMARY,
        ]);

        $this->journalPostingService->post($draft, $checker);

        return true;
    }

    private function assertValidActors(int $organizationId, User $maker, User $checker): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Tenant aktif tidak cocok dengan organisasi #{$organizationId}.");
        }

        if ((int) $maker->id === (int) $checker->id) {
            throw new InvalidArgumentException('Remediasi P20.5 mewajibkan Maker !== Checker sesuai aturan DEC-002.');
        }

        if (! $maker->is_active || ! $checker->is_active) {
            throw new InvalidArgumentException('Maker dan Checker wajib berstatus aktif.');
        }
    }
}
