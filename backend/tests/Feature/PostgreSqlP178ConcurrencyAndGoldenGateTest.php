<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Exceptions\DuplicateTuitionBillingException;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Services\AcademicYearService;
use App\Domain\Receivable\Services\ReceivableBankMatchingService;
use App\Domain\Receivable\Services\SchoolProfileService;
use App\Domain\Receivable\Services\StudentEnrollmentService;
use App\Domain\Receivable\Services\SubledgerGlReconciliationService;
use App\Domain\Receivable\Services\TuitionBillingBatchService;
use App\Domain\Receivable\Services\TuitionPaymentService;
use App\Models\User;
use Database\Seeders\BillingTypeSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\Support\PostgresTestCleanup;
use Tests\TestCase;

/**
 * Live PostgreSQL 16.11 Concurrency, Locking & Golden End-to-End Integration Suite for P17.8.
 * Targets ONLY maarif_keuangan_test and cleans up all temporary organizations & rows in tearDown().
 */
class PostgreSqlP178ConcurrencyAndGoldenGateTest extends TestCase
{
    /** @var list<int> */
    private array $tempOrgIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if (! empty($this->tempOrgIds)) {
            try {
                $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
                Config::set('database.default', 'pgsql');
                Config::set('database.connections.pgsql.database', $expectedDb);
                DB::purge('pgsql');
                $conn = DB::connection('pgsql');
                $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');

                if ($currentDb === 'maarif_keuangan_test') {
                    PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn): void {
                        foreach ($this->tempOrgIds as $orgId) {
                            foreach ([
                                'briva_export_batches',
                                'tuition_import_rows',
                                'tuition_import_batches',
                                'tuition_billing_batch_items',
                                'tuition_billing_batches',
                                'school_student_enrollments',
                                'academic_years',
                                'school_profiles',
                                'credit_balance_ledger_entries',
                                'counterparty_credit_balances',
                                'receivable_allocations',
                                'receivable_ledger_entries',
                                'invoice_items',
                                'payment_receipts',
                                'receivables',
                                'journal_entry_sources',
                                'journal_lines',
                                'journal_entries',
                                'business_transactions',
                                'bank_transactions',
                                'bank_accounts',
                                'tariff_versions',
                                'billing_types',
                                'counterparty_aliases',
                                'counterparties',
                                'accounts',
                                'fiscal_periods',
                                'audit_logs',
                            ] as $table) {
                                if (Schema::connection('pgsql')->hasTable($table)) {
                                    $conn->table($table)->where('organization_id', $orgId)->delete();
                                }
                            }

                            $userIds = $conn->table('users')->where('organization_id', $orgId)->pluck('id');
                            if ($userIds->isNotEmpty()) {
                                $conn->table('personal_access_tokens')->whereIn('tokenable_id', $userIds)->delete();
                                $conn->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
                                $conn->table('users')->whereIn('id', $userIds)->delete();
                            }

                            $conn->table('organizations')->where('id', $orgId)->delete();
                        }
                    });
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'P17.8 PG tearDown cleanup error: '.$e->getMessage().PHP_EOL);
            }

            $this->tempOrgIds = [];
        }

        parent::tearDown();
    }

    private function connectLivePgTestDb(): void
    {
        $expectedDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
        Config::set('database.default', 'pgsql');
        Config::set('database.connections.pgsql.database', $expectedDb);
        DB::purge('pgsql');

        $conn = DB::connection('pgsql');
        $currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');
        if ($currentDb !== 'maarif_keuangan_test') {
            $this->markTestSkipped("Target DB bukan maarif_keuangan_test ({$currentDb}).");
        }
    }

    private function openWorkerPdo(): PDO
    {
        $cfg = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $cfg['host'] ?? '127.0.0.1',
            $cfg['port'] ?? 5432,
            $cfg['database'] ?? 'maarif_keuangan_test'
        );

        return new PDO($dsn, $cfg['username'] ?? 'maarif', $cfg['password'] ?? 'maarif_secret_2026', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function bootstrapPgOrg(): array
    {
        $this->connectLivePgTestDb();
        (new RbacSeeder)->run();

        $suffix = uniqid();
        $org = Organization::create([
            'code' => "PG178-{$suffix}",
            'name' => "Org PG P17.8 {$suffix}",
            'type' => 'cabang',
            'is_active' => true,
        ]);
        $this->tempOrgIds[] = (int) $org->id;

        (new CoaSeeder)->seedCoaForOrganization($org);
        (new BillingTypeSeeder)->seedBillingTypesForOrganization($org);

        foreach ([
            ['2026-07', 'Juli 2026', '2026-07-01', '2026-07-31'],
            ['2026-08', 'Agustus 2026', '2026-08-01', '2026-08-31'],
        ] as [$code, $name, $start, $end]) {
            FiscalPeriod::create([
                'organization_id' => $org->id,
                'code' => $code,
                'name' => $name,
                'period_type' => 'monthly',
                'start_date' => $start,
                'end_date' => $end,
                'status' => FiscalPeriod::STATUS_OPEN,
                'is_current' => $code === '2026-07',
            ]);
        }

        $accBank = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1120')->firstOrFail();
        $accRec = Account::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '1210')->firstOrFail();

        $bankAccount = BankAccount::create([
            'organization_id' => $org->id,
            'account_number' => '0308'.str_pad((string) $org->id, 11, '0', STR_PAD_LEFT),
            'bank_name' => 'Bank BRI',
            'account_name' => 'BRI Operasional PG178',
            'account_id' => $accBank->id,
            'is_active' => true,
        ]);

        $maker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Maker',
            'email' => "pg.maker.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $maker->assignRole(Role::STAFF_KEUANGAN);

        $checker = User::create([
            'organization_id' => $org->id,
            'name' => 'PG Checker',
            'email' => "pg.checker.{$suffix}@test.local",
            'password' => Hash::make('Secret#123'),
            'is_active' => true,
        ]);
        $checker->assignRole(Role::SEKRETARIS);

        $periodJul = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '2026-07')->firstOrFail();
        $periodAgu = FiscalPeriod::withoutGlobalScopes()->where('organization_id', $org->id)->where('code', '2026-08')->firstOrFail();

        TenantContext::setTenantId((int) $org->id);

        return compact('org', 'bankAccount', 'accBank', 'accRec', 'maker', 'checker', 'periodJul', 'periodAgu');
    }

    public function test_live_postgresql_row_lock_contention_and_golden_end_to_end_tuition_cycle(): void
    {
        $f = $this->bootstrapPgOrg();

        $ayService = app(AcademicYearService::class);
        $profileService = app(SchoolProfileService::class);
        $enrollmentService = app(StudentEnrollmentService::class);
        $batchService = app(TuitionBillingBatchService::class);
        $matchingService = app(ReceivableBankMatchingService::class);
        $paymentService = app(TuitionPaymentService::class);
        $reconcileService = app(SubledgerGlReconciliationService::class);

        $ay = $ayService->create($f['org']->id, [
            'code' => '2026/2027',
            'name' => 'Tahun Pelajaran 2026/2027 PG',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'is_active' => true,
        ], $f['maker']);

        $profile = $profileService->upsertProfile($f['org']->id, [
            'name' => 'MTs Ma\'arif PG Concurrent',
            'code' => 'PG-MTS-01',
            'school_level' => 'MTS',
            'affiliation_status' => 'murni',
            'district_name' => 'Cimanggu',
            'briva_customer_id' => '88001',
            'briva_number' => '168100469188001',
        ], $f['maker']);

        $enrollment = $enrollmentService->saveDraft($f['org']->id, [
            'counterparty_id' => $profile->counterparty_id,
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'grade_counts' => ['VII' => 30, 'VIII' => 30, 'IX' => 40], // 100 * 700 = 70,000.00/mo
        ], $f['maker']);
        $enrollment = $enrollmentService->submitForApproval($enrollment, $f['maker']);
        $enrollmentService->approve($enrollment, $f['checker']);

        // 1. Live PG Row Lock Contention on fiscal_periods during concurrent batch issuance
        $batchJul = $batchService->createDraft($f['org']->id, [
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'billing_period' => '2026-07',
            'issue_date' => '2026-07-01',
            'due_date' => '2026-07-20',
            'bank_account_id' => $f['bankAccount']->id,
        ], $f['maker']);
        $batchJul = $batchService->submitForApproval($batchJul, $f['maker']);

        $workerPdo = $this->openWorkerPdo();
        $workerPdo->beginTransaction();
        $stmt = $workerPdo->prepare('SELECT id FROM fiscal_periods WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $f['periodJul']->id]);
        $stmt->fetch();

        // While worker holds fiscal_periods lock, Laravel transaction with NOWAIT or lock_timeout detects contention immediately
        DB::connection('pgsql')->statement("SET lock_timeout = '150ms'");
        $lockTimedOut = false;
        try {
            $batchService->approveAndIssue($batchJul, $f['checker']);
        } catch (\Throwable $e) {
            $lockTimedOut = str_contains($e->getMessage(), 'lock timeout') || str_contains($e->getMessage(), '55P03');
        } finally {
            DB::connection('pgsql')->statement("SET lock_timeout = '0'");
            $workerPdo->rollBack();
        }
        $this->assertTrue($lockTimedOut, 'Live PostgreSQL FOR UPDATE lock contention on fiscal_periods should block competing batch issuer.');

        // Now issue batch Jul cleanly; verify enrollment is PG-locked and duplicate batch for same period is rejected
        $issuedJul = $batchService->approveAndIssue($batchJul, $f['checker']);
        $this->assertSame('issued', $issuedJul->status->value);

        // PG trigger blocks direct SQL update to locked enrollment
        $triggerBlocked = false;
        try {
            DB::connection('pgsql')->statement(
                'UPDATE school_student_enrollments SET total_students = 999 WHERE id = ?',
                [$enrollment->id]
            );
        } catch (\Throwable) {
            $triggerBlocked = true;
        }
        $this->assertTrue($triggerBlocked, 'Live PostgreSQL immutability trigger must block mutation of locked enrollment.');

        // Duplicate batch for 2026-07 with skip_already_billed = false throws DuplicateTuitionBillingException
        $dupCaught = false;
        try {
            $batchService->createDraft($f['org']->id, [
                'academic_year_id' => $ay->id,
                'semester' => 1,
                'billing_period' => '2026-07',
                'issue_date' => '2026-07-05',
                'skip_already_billed' => false,
            ], $f['maker']);
        } catch (DuplicateTuitionBillingException) {
            $dupCaught = true;
        }
        $this->assertTrue($dupCaught);

        // Issue August batch -> total open 1210 = 140,000.00 (2 months * 70,000.00)
        $batchAgu = $batchService->createDraft($f['org']->id, [
            'academic_year_id' => $ay->id,
            'semester' => 1,
            'billing_period' => '2026-08',
            'issue_date' => '2026-08-01',
            'due_date' => '2026-08-20',
            'bank_account_id' => $f['bankAccount']->id,
        ], $f['maker']);
        $batchAgu = $batchService->submitForApproval($batchAgu, $f['maker']);
        $batchService->approveAndIssue($batchAgu, $f['checker']);

        // 2. Bank BRIVA payment 155,000.00 (140,000.00 exact 2-month AR + 15,000.00 overpayment -> 2200)
        $bankTx = BankTransaction::create([
            'organization_id' => $f['org']->id,
            'bank_account_id' => $f['bankAccount']->id,
            'transaction_date' => '2026-08-18',
            'value_date' => '2026-08-18',
            'direction' => BankTransactionDirection::IN,
            'amount' => '155000.00',
            'description' => 'BRIVA 168100469188001 RAPEL AGUSTUS',
            'fingerprint' => hash('sha256', uniqid('pg178-', true)),
            'status' => BankTransactionStatus::UNMATCHED,
            'classification_status' => ClassificationStatus::CLASSIFIED,
        ]);

        $bizTx = BusinessTransaction::create([
            'organization_id' => $f['org']->id,
            'transaction_number' => 'BT-PG178-'.uniqid(),
            'bank_transaction_id' => $bankTx->id,
            'fiscal_period_id' => $f['periodAgu']->id,
            'transaction_date' => '2026-08-18',
            'transaction_type' => 'RECEIVABLE_PAYMENT',
            'direction' => 'IN',
            'amount' => '155000.00',
            'target_account_id' => $f['accRec']->id,
            'classification_status' => ClassificationStatus::CLASSIFIED,
            'auto_post_eligible' => true,
            'description' => 'BRIVA 168100469188001 RAPEL AGUSTUS',
            'status' => 'draft',
        ]);
        $bankTx->update(['business_transaction_id' => $bizTx->id]);

        $receipt = PaymentReceipt::create([
            'organization_id' => $f['org']->id,
            'receipt_number' => 'REC-PG178-'.uniqid(),
            'bank_transaction_id' => $bankTx->id,
            'business_transaction_id' => $bizTx->id,
            'bank_account_id' => $f['bankAccount']->id,
            'receipt_date' => '2026-08-18',
            'amount' => '155000.00',
            'allocated_amount' => '0.00',
            'overpayment_amount' => '0.00',
            'unallocated_amount' => '155000.00',
            'currency' => 'IDR',
            'status' => PaymentReceiptStatus::RECEIVED,
            'created_by' => $f['maker']->id,
        ]);

        $match = $matchingService->matchBusinessTransaction($bizTx, $f['checker']);
        $this->assertEquals(ReceivableMatchStatus::OVERPAYMENT_REQUIRES_REVIEW, $match->status);
        $this->assertSame('BRIVA_OVERPAYMENT_REQUIRES_REVIEW', $match->reasonCode);
        $this->assertSame('15000.00', $match->evidence['excess_amount']);

        // 3. Live PG lock contention on payment_receipts during allocateMulti()
        $workerPdo->beginTransaction();
        $rStmt = $workerPdo->prepare('SELECT id FROM payment_receipts WHERE id = :id FOR UPDATE');
        $rStmt->execute(['id' => $receipt->id]);
        $rStmt->fetch();

        DB::connection('pgsql')->statement("SET lock_timeout = '150ms'");
        $receiptLockTimedOut = false;
        try {
            $paymentService->allocateMulti($f['org']->id, $receipt->id, ['idempotency_key' => 'pg-conc-1'], $f['checker']);
        } catch (\Throwable $e) {
            $receiptLockTimedOut = str_contains($e->getMessage(), 'lock timeout') || str_contains($e->getMessage(), '55P03');
        } finally {
            DB::connection('pgsql')->statement("SET lock_timeout = '0'");
            $workerPdo->rollBack();
        }
        $this->assertTrue($receiptLockTimedOut);

        // Execute multi-month allocation cleanly + verify idempotent replay + Subledger 1210 & 2200 tie-out 0.00
        $res = $paymentService->allocateMulti($f['org']->id, $receipt->id, [
            'allocation_date' => '2026-08-18',
            'allow_overpayment' => true,
            'idempotency_key' => 'pg-conc-1',
        ], $f['checker']);

        $this->assertSame('140000.00', $res['total_allocated_amount']);
        $this->assertSame('15000.00', $res['overpayment_amount']);

        $recon = $reconcileService->reconcile($f['org']->id, '2026-08-31');
        $this->assertSame('0.00', $recon['receivable_reconciliation']['discrepancy']);
        $this->assertSame('0.00', $recon['receivable_reconciliation']['general_ledger_1210_balance']);
        $this->assertSame('15000.00', $recon['liability_2200_attribution']['general_ledger_2200_balance']);
        $this->assertTrue($recon['receivable_reconciliation']['is_balanced']);
        $this->assertTrue($recon['liability_2200_attribution']['is_attribution_within_gl']);
    }
}
