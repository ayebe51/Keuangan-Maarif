<?php

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalDraftGenerator;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Report\Enums\ReportType;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\VerifiedBankReceiptHelper;
use Tests\TestCase;

class P146FullBackendE2ELifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $operator;

    private User $approver;

    private User $reconciler;

    private User $viewer;

    private User $auditor;

    private BankAccount $kasTunai;

    private BankAccount $giro308;

    private BankAccount $giro304;

    private Account $acc1110;

    private Account $acc1120;

    private Account $acc1210;

    private Account $acc2110;

    private Account $acc2200;

    private Account $acc4100;

    private Account $acc5100;

    private Counterparty $school;

    private Fund $fundAbadi;

    /** @var array<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();

        $this->admin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->operator = User::where('email', 'operator@maarif-cilacap.org')->firstOrFail();
        $this->approver = User::where('email', 'approver@maarif-cilacap.org')->firstOrFail();
        $this->reconciler = User::where('email', 'reconciler@maarif-cilacap.org')->firstOrFail();
        $this->auditor = User::where('email', 'auditor@maarif-cilacap.org')->firstOrFail();

        $this->viewer = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Viewer E2E P14.6',
            'email' => 'viewer.p146@maarif-cilacap.org',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $this->viewer->assignRole(Role::REPORT_VIEWER);

        TenantContext::setTenantId($this->org->id);

        $this->kasTunai = BankAccount::where('account_number', 'KAS-TUNAI-01')->firstOrFail();
        $this->giro308 = BankAccount::where('account_number', '010601003863308')->firstOrFail();
        $this->giro304 = BankAccount::where('account_number', '010601002332304')->firstOrFail();

        $this->acc1110 = Account::where('code', '1110')->firstOrFail();
        $this->acc1120 = Account::where('code', '1120')->firstOrFail();
        $this->acc1210 = Account::where('code', '1210')->firstOrFail();
        $this->acc2110 = Account::where('code', '2110')->firstOrFail();
        $this->acc2200 = Account::where('code', '2200')->firstOrFail();
        $this->acc4100 = Account::where('code', '4100')->firstOrFail();
        $this->acc5100 = Account::where('code', '5100')->firstOrFail();

        $this->school = Counterparty::where('role', Counterparty::ROLE_SCHOOL)->firstOrFail();
        $this->fundAbadi = Fund::where('code', 'DANA-ABADI')->firstOrFail();

        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        TenantContext::reset();
        parent::tearDown();
    }

    private function loginViaHttp(string $email, string $password = 'password123'): string
    {
        $this->app['auth']->forgetGuards();
        $res = $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => $password,
        ]);
        $res->assertStatus(200);

        return (string) $res->json('token');
    }

    private function httpGet(string $token, string $uri, array $extraHeaders = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson($uri, array_merge([
            'Authorization' => "Bearer {$token}",
            'X-Organization-ID' => (string) $this->org->id,
        ], $extraHeaders));
    }

    private function httpPost(string $token, string $uri, array $payload = [], array $extraHeaders = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson($uri, $payload, array_merge([
            'Authorization' => "Bearer {$token}",
            'X-Organization-ID' => (string) $this->org->id,
        ], $extraHeaders));
    }

    public function test_e2e_p14_full_ten_module_http_business_lifecycle_and_sec_p14_19(): void
    {
        // =========================================================================
        // 1. E2E-P14-01: Auth Login via /api/v1/auth/login & /auth/me
        // =========================================================================
        $adminToken = $this->loginViaHttp($this->admin->email);
        $operatorToken = $this->loginViaHttp($this->operator->email);
        $approverToken = $this->loginViaHttp($this->approver->email);
        $reconcilerToken = $this->loginViaHttp($this->reconciler->email);
        $viewerToken = $this->loginViaHttp($this->viewer->email, 'password123');
        $auditorToken = $this->loginViaHttp($this->auditor->email);

        $this->httpGet($adminToken, '/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('user.email', $this->admin->email);

        // Ensure open 2026-07 fiscal period via API
        $periodRes = $this->httpPost($adminToken, '/api/v1/fiscal-periods', [
            'code' => '2026-07',
            'name' => 'Juli 2026 E2E',
            'period_type' => 'monthly',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'is_current' => true,
        ]);
        if ($periodRes->getStatusCode() === 201) {
            $periodId = (int) $periodRes->json('data.id');
        } else {
            $periodId = (int) FiscalPeriod::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('code', '2026-07')->value('id');
        }
        $this->assertGreaterThan(0, $periodId);

        // =========================================================================
        // 2. SEC-P14-19: Control Account Isolation (AD-F05 21xx, 2200, 1210)
        // =========================================================================
        $this->httpPost($operatorToken, '/api/v1/journal-entries', [
            'entry_date' => '2026-07-04',
            'entry_type' => 'adjustment',
            'description' => 'Bypass AD-F05 ke 2110',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => 100000, 'credit' => 0, 'bank_account_id' => $this->kasTunai->id],
                ['account_id' => $this->acc2110->id, 'debit' => 0, 'credit' => 100000],
            ],
        ])->assertStatus(422);

        $this->httpPost($adminToken, '/api/v1/funds', [
            'code' => 'FUND-BAD-2200',
            'name' => 'Dana Ilegal 2200',
            'fund_type' => 'restricted',
            'account_id' => $this->acc2200->id,
        ])->assertStatus(422);

        $this->httpPost($adminToken, '/api/v1/funds', [
            'code' => 'FUND-BAD-1210',
            'name' => 'Dana Ilegal 1210',
            'fund_type' => 'restricted',
            'account_id' => $this->acc1210->id,
        ])->assertStatus(422);

        // =========================================================================
        // 3. E2E-P14-03: Bank Import CSV & Bank Transactions Listing
        // =========================================================================
        $csvPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p146_e2e_'.uniqid().'.csv';
        file_put_contents($csvPath, implode("\n", [
            'Tanggal;Keterangan;Debet;Kredit;Saldo',
            '2026-07-05;Setoran Iuran MI Darwata;;5.000.000,00;5.000.000,00',
            '2026-07-06;Biaya ATK Kantor Pusat;1.000.000,00;;4.000.000,00',
        ]));
        $this->tempFiles[] = $csvPath;

        $importRes = $this->httpPost($adminToken, '/api/v1/bank-imports', [
            'file' => new UploadedFile($csvPath, 'giro_308_juli.csv', 'text/csv', null, true),
            'bank_account_id' => $this->giro308->id,
        ]);
        $importRes->assertStatus(201)->assertJsonPath('data.imported_rows', 2);

        // Re-upload rejected 409 DUPLICATE_IMPORT
        $this->httpPost($adminToken, '/api/v1/bank-imports', [
            'file' => new UploadedFile($csvPath, 'giro_308_juli.csv', 'text/csv', null, true),
            'bank_account_id' => $this->giro308->id,
        ])->assertStatus(409)->assertJsonPath('error', 'DUPLICATE_IMPORT');

        $btxListRes = $this->httpGet($adminToken, "/api/v1/bank-transactions?bank_account_id={$this->giro308->id}");
        $btxListRes->assertStatus(200);
        $btxRows = $btxListRes->json('data');
        $this->assertCount(2, $btxRows);

        $inBtx = collect($btxRows)->firstWhere('direction', 'IN');
        $outBtx = collect($btxRows)->firstWhere('direction', 'OUT');
        $this->assertNotNull($inBtx);
        $this->assertNotNull($outBtx);

        // =========================================================================
        // 4. E2E-P14-04: Classification Rules -> Classify Batch -> Auto-Post -> Manual Journal & Reversal
        // =========================================================================
        $this->httpPost($operatorToken, '/api/v1/classification-rules', [
            'name' => 'Rule Setoran Iuran E2E',
            'priority' => 20,
            'is_active' => true,
            'rule_type' => 'KEYWORD',
            'direction' => 'IN',
            'pattern' => 'SETORAN IURAN MI DARWATA',
            'pattern_type' => 'contains',
            'transaction_type' => 'DIRECT_INCOME',
            'target_account_id' => $this->acc4100->id,
            'counterparty_id' => $this->school->id,
            'auto_post' => true,
            'confidence' => 1.00,
        ])->assertStatus(201);

        $this->httpPost($operatorToken, '/api/v1/classification-rules', [
            'name' => 'Rule Biaya ATK E2E',
            'priority' => 21,
            'is_active' => true,
            'rule_type' => 'KEYWORD',
            'direction' => 'OUT',
            'pattern' => 'BIAYA ATK KANTOR PUSAT',
            'pattern_type' => 'contains',
            'transaction_type' => 'OPERATING_EXPENSE',
            'target_account_id' => $this->acc5100->id,
            'auto_post' => true,
            'confidence' => 1.00,
        ])->assertStatus(201);

        $this->httpPost($operatorToken, '/api/v1/transactions/classify-batch', [
            'bank_transaction_ids' => [$inBtx['id'], $outBtx['id']],
        ])->assertStatus(200);

        $btListRes = $this->httpGet($adminToken, '/api/v1/business-transactions');
        $btListRes->assertStatus(200);
        $btInRow = collect($btListRes->json('data'))->firstWhere('bank_transaction_id', $inBtx['id']);
        $btOutRow = collect($btListRes->json('data'))->firstWhere('bank_transaction_id', $outBtx['id']);
        $this->assertNotNull($btInRow);
        $this->assertNotNull($btOutRow);
        $btInId = (int) $btInRow['id'];
        $btOutId = (int) $btOutRow['id'];

        $draftGen = app(JournalDraftGenerator::class);
        TenantContext::setTenantId($this->org->id);
        $draftGen->generate(BusinessTransaction::findOrFail($btInId), $this->operator);
        $draftGen->generate(BusinessTransaction::findOrFail($btOutId), $this->operator);
        TenantContext::reset();

        $this->httpPost($operatorToken, "/api/v1/business-transactions/{$btInId}/approve-and-post")->assertStatus(403);
        $this->httpPost($approverToken, "/api/v1/business-transactions/{$btInId}/approve-and-post")->assertStatus(200);
        $this->httpPost($approverToken, "/api/v1/business-transactions/{$btOutId}/approve-and-post")->assertStatus(200);

        // Manual Journal (using Kas Tunai 1110 so Giro 308 stays clean 1:1 with CSV for recon) + Reversal
        $jeCreateRes = $this->httpPost($operatorToken, '/api/v1/journal-entries', [
            'entry_date' => '2026-07-07',
            'entry_type' => 'receipt',
            'reference' => 'E2E-KAS-01',
            'description' => 'Penerimaan Kas Tunai E2E untuk di-reverse',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => 250000, 'credit' => 0, 'bank_account_id' => $this->kasTunai->id],
                ['account_id' => $this->acc4100->id, 'debit' => 0, 'credit' => 250000],
            ],
        ]);
        $jeCreateRes->assertStatus(201);
        $manualJeId = (int) $jeCreateRes->json('data.id');

        // Self-post blocked (403); Checker Approver posts (200); Admin reverses (200)
        $this->httpPost($operatorToken, "/api/v1/journal-entries/{$manualJeId}/post")->assertStatus(403);
        $this->httpPost($approverToken, "/api/v1/journal-entries/{$manualJeId}/post")->assertStatus(200);
        $this->httpPost($adminToken, "/api/v1/journal-entries/{$manualJeId}/reverse", [
            'reason' => 'Reversal koreksi uji E2E P14.6',
            'reversal_date' => '2026-07-08',
        ])->assertStatus(200);

        // Create one extra draft journal for post-close rejection test at Step 9
        $postCloseDraftRes = $this->httpPost($operatorToken, '/api/v1/journal-entries', [
            'entry_date' => '2026-07-28',
            'entry_type' => 'adjustment',
            'description' => 'Draft test tutup periode',
            'lines' => [
                ['account_id' => $this->acc1110->id, 'debit' => 50000, 'credit' => 0, 'bank_account_id' => $this->kasTunai->id],
                ['account_id' => $this->acc4100->id, 'debit' => 0, 'credit' => 50000],
            ],
        ]);
        $postCloseDraftRes->assertStatus(201);
        $postCloseDraftId = (int) $postCloseDraftRes->json('data.id');

        // =========================================================================
        // 5. E2E-P14-05: Receivable AR (1210) + Overpayment -> Credit Balance (2200)
        // =========================================================================
        $btCreate = $this->httpPost($adminToken, '/api/v1/billing-types', [
            'code' => 'SPP-E2E-P146',
            'name' => 'Iuran SPP E2E P146',
            'category' => 'routine',
            'billing_cycle' => 'monthly',
            'target_account_id' => $this->acc4100->id,
            'receivable_account_id' => $this->acc1210->id,
            'is_active' => true,
        ]);
        $btCreate->assertStatus(201);
        $billingTypeId = (int) $btCreate->json('data.id');

        $tariffCreate = $this->httpPost($operatorToken, '/api/v1/tariffs', [
            'billing_type_id' => $billingTypeId,
            'school_level' => 'MI',
            'amount' => 1000000,
            'effective_from' => '2026-07-01',
            'sk_reference' => 'SK-TARIF-E2E-146',
        ]);
        $tariffCreate->assertStatus(201);
        $tariffId = (int) $tariffCreate->json('data.id');
        $this->httpPost($operatorToken, "/api/v1/tariffs/{$tariffId}/submit")->assertStatus(200);
        $this->httpPost($approverToken, "/api/v1/tariffs/{$tariffId}/approve")->assertStatus(200);
        $this->httpPost($approverToken, "/api/v1/tariffs/{$tariffId}/activate")->assertStatus(200);

        $invRes = $this->httpPost($operatorToken, '/api/v1/receivables', [
            'counterparty_id' => $this->school->id,
            'bank_account_id' => $this->giro304->id,
            'receivable_type' => 'school_fee',
            'billing_period' => '2026-07',
            'issue_date' => '2026-07-10',
            'due_date' => '2026-07-31',
            'description' => 'Tagihan SPP Juli E2E',
            'items' => [
                [
                    'billing_type_id' => $billingTypeId,
                    'tariff_version_id' => $tariffId,
                    'item_name' => 'SPP Juli MI Darwata',
                    'quantity' => 1,
                    'unit_price' => 1000000,
                ],
            ],
        ]);
        $invRes->assertStatus(201);
        $invoiceId = (int) $invRes->json('data.id');
        $this->httpPost($operatorToken, "/api/v1/receivables/{$invoiceId}/submit")->assertStatus(200);
        $this->httpPost($approverToken, "/api/v1/receivables/{$invoiceId}/approve")->assertStatus(200);
        $this->httpPost($approverToken, "/api/v1/receivables/{$invoiceId}/issue")->assertStatus(200);

        $verifiedBankTx146 = VerifiedBankReceiptHelper::createVerifiedBankTx(
            $this->org->id,
            $this->giro304->id,
            '1250000.00',
            '2026-07-12',
            $this->school->id,
            'Transfer Pelunasan + Overpayment E2E P146',
            $this->school->name,
            'PAY-E2E-146'
        );

        $receiptRes = $this->httpPost($operatorToken, '/api/v1/payment-receipts', [
            'bank_transaction_id' => $verifiedBankTx146->id,
            'counterparty_id' => $this->school->id,
            'payer_name' => $this->school->name,
        ]);
        $receiptRes->assertStatus(201);
        $receiptId = (int) $receiptRes->json('data.id');

        // Self-allocation by same Maker (operator) is blocked (403); Checker (admin) succeeds
        $this->httpPost($operatorToken, '/api/v1/receivable-allocations/overpayment', [
            'payment_receipt_id' => $receiptId,
            'invoice_id' => $invoiceId,
            'allocation_date' => '2026-07-12',
        ], ['Idempotency-Key' => 'idem-e2e-p146-over-self'])->assertStatus(403);

        $allocOverRes = $this->httpPost($adminToken, '/api/v1/receivable-allocations/overpayment', [
            'payment_receipt_id' => $receiptId,
            'invoice_id' => $invoiceId,
            'allocation_date' => '2026-07-12',
            'notes' => 'Pelunasan + kelebihan Rp 250rb ke Unapplied Cash 2200',
        ], ['Idempotency-Key' => 'idem-e2e-p146-over']);
        $allocOverRes->assertStatus(201);

        $this->httpGet($viewerToken, '/api/v1/reports/subledger-reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('data.reconciliation_status', 'BALANCED');

        // =========================================================================
        // 6. E2E-P14-06: Fund Allocation -> Commitment -> Realization -> LPJ Return
        // =========================================================================
        $falCreate = $this->httpPost($operatorToken, '/api/v1/fund-allocations', [
            'fund_id' => $this->fundAbadi->id,
            'allocation_date' => '2026-07-13',
            'source_type' => 'cash_receipt',
            'bank_account_id' => $this->giro304->id,
            'allocated_amount' => '3000000.00',
            'description' => 'Alokasi Dana Abadi E2E P146',
        ], ['Idempotency-Key' => 'idem-e2e-p146-fal']);
        $falCreate->assertStatus(201);
        $falId = (int) $falCreate->json('data.id');
        $this->httpPost($operatorToken, "/api/v1/fund-allocations/{$falId}/submit")->assertStatus(200);
        $this->httpPost($approverToken, "/api/v1/fund-allocations/{$falId}/approve")->assertStatus(200);

        $fcmCreate = $this->httpPost($operatorToken, '/api/v1/fund-commitments', [
            'fund_allocation_id' => $falId,
            'commitment_date' => '2026-07-14',
            'counterparty_id' => $this->school->id,
            'committed_amount' => '1000000.00',
            'description' => 'Komitmen Dana Abadi E2E P146',
        ]);
        $fcmCreate->assertStatus(201);
        $fcmId = (int) $fcmCreate->json('data.id');
        $this->httpPost($approverToken, "/api/v1/fund-commitments/{$fcmId}/approve")->assertStatus(200);

        $frlCreate = $this->httpPost($operatorToken, '/api/v1/fund-realizations', [
            'fund_allocation_id' => $falId,
            'fund_commitment_id' => $fcmId,
            'from_committed' => true,
            'realization_date' => '2026-07-15',
            'bank_account_id' => $this->giro304->id,
            'counterparty_id' => $this->school->id,
            'amount' => '1000000.00',
            'description' => 'Realisasi Komitmen Dana Abadi E2E P146',
        ], ['Idempotency-Key' => 'idem-e2e-p146-frl']);
        $frlCreate->assertStatus(201);
        $frlId = (int) $frlCreate->json('data.id');
        $this->httpPost($operatorToken, "/api/v1/fund-realizations/{$frlId}/submit")->assertStatus(200);
        $this->httpPost($approverToken, "/api/v1/fund-realizations/{$frlId}/approve")->assertStatus(200);

        $frtCreate = $this->httpPost($operatorToken, '/api/v1/fund-returns', [
            'fund_realization_id' => $frlId,
            'return_date' => '2026-07-16',
            'bank_account_id' => $this->giro304->id,
            'counterparty_id' => $this->school->id,
            'amount' => '200000.00',
            'reason' => 'Pengembalian sisa LPJ E2E P146',
        ], ['Idempotency-Key' => 'idem-e2e-p146-frt']);
        $frtCreate->assertStatus(201);
        $frtId = (int) $frtCreate->json('data.id');
        $this->httpPost($operatorToken, "/api/v1/fund-returns/{$frtId}/submit")->assertStatus(200);
        $this->httpPost($approverToken, "/api/v1/fund-returns/{$frtId}/approve")->assertStatus(200);

        $this->httpGet($viewerToken, '/api/v1/reports/fund-gl-reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('reconciliation_status', 'BALANCED');

        // =========================================================================
        // 7. E2E-P14-07: Bank Reconciliation (Auto-Match -> Submit -> Approve)
        // =========================================================================
        $reconCreate = $this->httpPost($reconcilerToken, '/api/v1/reconciliations', [
            'bank_account_id' => $this->giro308->id,
            'fiscal_period_id' => $periodId,
            'reconciliation_date' => '2026-07-31',
            'statement_opening_balance' => '0.00',
            'notes' => 'Rekonsiliasi Giro 308 E2E P14.6',
        ], ['Idempotency-Key' => 'idem-e2e-p146-rec']);
        $reconCreate->assertStatus(201);
        $reconId = (int) $reconCreate->json('data.id');

        $autoMatchRes = $this->httpPost($reconcilerToken, "/api/v1/reconciliations/{$reconId}/auto-match");
        $autoMatchRes->assertStatus(200)->assertJsonPath('data.unexplained_difference', '0.00');

        $this->httpPost($reconcilerToken, "/api/v1/reconciliations/{$reconId}/submit")->assertStatus(200);
        $this->httpPost($approverToken, "/api/v1/reconciliations/{$reconId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'completed');

        // =========================================================================
        // 8. E2E-P14-08 & E2E-P14-09: 12 Reports + Drill-Down + XLSX/PDF Exports
        // =========================================================================
        $reportEndpoints = [
            '/api/v1/reports/dashboard',
            '/api/v1/reports/bank-book',
            '/api/v1/reports/general-journal',
            '/api/v1/reports/general-ledger',
            '/api/v1/reports/trial-balance',
            '/api/v1/reports/receivables',
            '/api/v1/reports/receivable-aging',
            '/api/v1/reports/fund-allocations',
            '/api/v1/reports/bank-reconciliations',
            '/api/v1/reports/balance-sheet',
            '/api/v1/reports/cash-flow',
            '/api/v1/reports/real-cash-breakdown',
        ];
        foreach ($reportEndpoints as $ep) {
            $r = $this->httpGet($viewerToken, "{$ep}?fiscal_period_id={$periodId}");
            $r->assertStatus(200);
            $this->assertStringNotContainsStringIgnoringCase('RINCIAN'.' '.'MAKMUR', $r->getContent());
        }

        $bs = $this->httpGet($viewerToken, "/api/v1/reports/balance-sheet?fiscal_period_id={$periodId}");
        $bs->assertJsonPath('summary.is_balanced', true);
        $cf = $this->httpGet($viewerToken, "/api/v1/reports/cash-flow?fiscal_period_id={$periodId}");
        $cf->assertJsonPath('summary.is_reconciled_to_gl', true);

        // Forensic Drill-Down: Account (1120 Giro 308) & Posted Journal Entry
        $this->httpGet($viewerToken, "/api/v1/reports/drill-down?fiscal_period_id={$periodId}&target_type=account&target_id={$this->acc1120->id}")
            ->assertStatus(200)
            ->assertJsonPath('account.ending_balance', '4000000.00');

        $postedJe = JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('business_transaction_id', $btInId)
            ->firstOrFail();

        $this->httpGet($viewerToken, "/api/v1/reports/drill-down?fiscal_period_id={$periodId}&target_type=journal_entry&target_id={$postedJe->id}")
            ->assertStatus(200)
            ->assertJsonPath('journal_entry.is_balanced', true);

        // Export Permission Gate (Operator lacks report.export -> 403)
        $this->httpGet($operatorToken, "/api/v1/reports/balance-sheet/export?format=pdf&fiscal_period_id={$periodId}")
            ->assertStatus(403);

        // Valid XLSX + PDF Exports (Viewer has report.export -> 200)
        $this->app['auth']->forgetGuards();
        $xlsxRes = $this->get('/api/v1/reports/'.ReportType::BALANCE_SHEET->value."/export?format=xlsx&fiscal_period_id={$periodId}", [
            'Authorization' => "Bearer {$viewerToken}",
            'X-Organization-ID' => (string) $this->org->id,
        ]);
        $xlsxRes->assertStatus(200);
        $xlsxBytes = $xlsxRes->getContent();
        $this->assertStringStartsWith('PK', $xlsxBytes);

        $tmpXlsx = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p146_export_'.uniqid().'.xlsx';
        file_put_contents($tmpXlsx, $xlsxBytes);
        $this->tempFiles[] = $tmpXlsx;
        $sheetRows = IOFactory::load($tmpXlsx)->getActiveSheet()->toArray();
        $this->assertNotEmpty($sheetRows);

        $this->app['auth']->forgetGuards();
        $pdfRes = $this->get('/api/v1/reports/'.ReportType::BALANCE_SHEET->value."/export?format=pdf&fiscal_period_id={$periodId}", [
            'Authorization' => "Bearer {$viewerToken}",
            'X-Organization-ID' => (string) $this->org->id,
        ]);
        $pdfRes->assertStatus(200);
        $this->assertStringStartsWith('%PDF-1.', $pdfRes->getContent());

        // =========================================================================
        // 9. E2E-P14-10: Correlation ID, Audit Trail, Period Close & Post-Close Lock
        // =========================================================================
        $corrId = 'p146-corr-trace-001';
        $auditList = $this->httpGet($auditorToken, '/api/v1/audit-logs?per_page=10', [
            'X-Correlation-ID' => $corrId,
        ]);
        $auditList->assertStatus(200)->assertHeader('X-Correlation-ID', $corrId);
        $auditItems = $auditList->json('data');
        $this->assertNotEmpty($auditItems);
        $firstAuditId = (int) $auditItems[0]['id'];
        $this->httpGet($auditorToken, "/api/v1/audit-logs/{$firstAuditId}")->assertStatus(200);

        // Close Fiscal Period 2026-07 -> 200 & Post-close mutation rejected 422
        $closeRes = $this->httpPost($adminToken, "/api/v1/fiscal-periods/{$periodId}/close");
        $closeRes->assertStatus(200)->assertJsonPath('data.status', 'closed');

        $this->httpPost($approverToken, "/api/v1/journal-entries/{$postCloseDraftId}/post")
            ->assertStatus(422);

        // Logout & verify token immediately revoked (401)
        $this->httpPost($adminToken, '/api/v1/auth/logout')->assertStatus(200);
        $this->httpGet($adminToken, '/api/v1/auth/me')->assertStatus(401);
    }
}
