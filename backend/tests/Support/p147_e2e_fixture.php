<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Enums\BankImportStatus;
use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankRawSource;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Classification\Enums\ClassificationMethod;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Services\FundAllocationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\DTOs\InvoiceItemDTO;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Services\InvoiceService;
use App\Domain\Reconciliation\Services\ReconciliationMatchingEngine;
use App\Domain\Reconciliation\Services\ReconciliationSessionService;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PostgresTestCleanup;

$backendRoot = dirname(__DIR__, 2);
require $backendRoot.'/vendor/autoload.php';
$app = require $backendRoot.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$pgTestDb = (string) env('PG_TEST_DATABASE', 'maarif_keuangan_test');
Config::set('database.default', 'pgsql');
Config::set('database.connections.pgsql.database', $pgTestDb);
DB::purge('pgsql');
DB::reconnect('pgsql');

$conn = DB::connection('pgsql');
$currentDb = (string) ($conn->selectOne('SELECT current_database() AS db')->db ?? '');

if ($currentDb !== 'maarif_keuangan_test') {
    fwrite(STDERR, "Refusing E2E fixture operation on non-test DB '{$currentDb}'.\n");
    exit(1);
}

$action = $argv[1] ?? '';

if ($action === 'setup') {
    TenantContext::reset();
    app(RbacSeeder::class)->run();

    $suffix = bin2hex(random_bytes(4));
    TenantContext::setBypassScoping(true);

    $org = Organization::create([
        'code' => "P147-E2E-{$suffix}",
        'name' => "P147 E2E Test Org {$suffix}",
        'type' => 'cabang',
        'is_active' => true,
    ]);

    $makeUser = function (string $prefix, string $role, ?int $orgId) use ($suffix): User {
        $u = User::create([
            'organization_id' => $orgId,
            'name' => "E2E {$prefix}",
            'email' => "p147.{$prefix}.{$suffix}@test.local",
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $u->assignRole($role);

        return $u;
    };

    $superAdmin = $makeUser('superadmin', Role::SUPER_ADMIN, null);
    $admin = $makeUser('admin', Role::ACCOUNTING_ADMIN, $org->id);
    $operator = $makeUser('operator', Role::ACCOUNTING_OPERATOR, $org->id);
    $approver = $makeUser('approver', Role::APPROVER, $org->id);
    $reconciler = $makeUser('reconciler', Role::RECONCILER, $org->id);
    $viewer = $makeUser('viewer', Role::REPORT_VIEWER, $org->id);
    $auditor = $makeUser('auditor', Role::AUDITOR, $org->id);

    TenantContext::setTenantId((int) $org->id);

    $period = FiscalPeriod::create([
        'organization_id' => $org->id,
        'code' => '2026-07',
        'name' => 'Juli 2026 E2E Browser',
        'period_type' => 'monthly',
        'start_date' => '2026-07-01',
        'end_date' => '2026-07-31',
        'status' => FiscalPeriod::STATUS_OPEN,
        'is_current' => true,
    ]);

    $acc1110 = Account::create(['organization_id' => $org->id, 'code' => '1110', 'name' => 'Kas Tunai', 'account_type' => Account::TYPE_ASSET, 'normal_balance' => Account::BALANCE_DEBIT, 'is_postable' => true, 'is_active' => true]);
    $acc1120 = Account::create(['organization_id' => $org->id, 'code' => '1120', 'name' => 'Bank BRI Giro 308', 'account_type' => Account::TYPE_ASSET, 'normal_balance' => Account::BALANCE_DEBIT, 'is_postable' => true, 'is_active' => true]);
    $acc1130 = Account::create(['organization_id' => $org->id, 'code' => '1130', 'name' => 'Bank BRI Giro 304', 'account_type' => Account::TYPE_ASSET, 'normal_balance' => Account::BALANCE_DEBIT, 'is_postable' => true, 'is_active' => true]);
    $acc1210 = Account::create(['organization_id' => $org->id, 'code' => '1210', 'name' => 'Piutang Madrasah', 'account_type' => Account::TYPE_ASSET, 'normal_balance' => Account::BALANCE_DEBIT, 'is_postable' => true, 'is_active' => true]);
    $acc2110 = Account::create(['organization_id' => $org->id, 'code' => '2110', 'name' => 'Dana Abadi Terikat', 'account_type' => Account::TYPE_LIABILITY, 'normal_balance' => Account::BALANCE_CREDIT, 'is_postable' => true, 'is_active' => true]);
    $acc2200 = Account::create(['organization_id' => $org->id, 'code' => '2200', 'name' => 'Unapplied Cash / Titipan', 'account_type' => Account::TYPE_LIABILITY, 'normal_balance' => Account::BALANCE_CREDIT, 'is_postable' => true, 'is_active' => true]);
    $acc4100 = Account::create(['organization_id' => $org->id, 'code' => '4100', 'name' => 'Pendapatan Iuran Madrasah', 'account_type' => Account::TYPE_REVENUE, 'normal_balance' => Account::BALANCE_CREDIT, 'is_postable' => true, 'is_active' => true]);
    $acc5100 = Account::create(['organization_id' => $org->id, 'code' => '5100', 'name' => 'Beban Operasional', 'account_type' => Account::TYPE_EXPENSE, 'normal_balance' => Account::BALANCE_DEBIT, 'is_postable' => true, 'is_active' => true]);

    $kasTunai = BankAccount::create(['organization_id' => $org->id, 'account_id' => $acc1110->id, 'bank_name' => 'Kas Tunai', 'account_number' => "KAS-{$suffix}", 'account_name' => 'Kas Tunai E2E', 'type' => 'cash', 'is_active' => true]);
    $giro308 = BankAccount::create(['organization_id' => $org->id, 'account_id' => $acc1120->id, 'bank_name' => 'Bank BRI', 'account_number' => "308-{$suffix}", 'account_name' => 'BRI Giro 308 E2E', 'type' => 'giro', 'is_active' => true]);
    $giro304 = BankAccount::create(['organization_id' => $org->id, 'account_id' => $acc1130->id, 'bank_name' => 'Bank BRI', 'account_number' => "304-{$suffix}", 'account_name' => 'BRI Giro 304 E2E', 'type' => 'giro', 'is_active' => true]);

    $school = Counterparty::create(['organization_id' => $org->id, 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Darwata E2E', 'code' => "MI-E2E-{$suffix}"]);
    $fund = Fund::create(['organization_id' => $org->id, 'code' => 'DANA-ABADI', 'name' => 'Dana Abadi E2E', 'fund_type' => Fund::TYPE_RESTRICTED, 'account_id' => $acc2110->id, 'is_active' => true]);

    // Seed BankImport + RawSource + BankTransaction + Posted BusinessTransaction -> GL + Completed Reconciliation
    $import = BankImport::create([
        'organization_id' => $org->id,
        'bank_account_id' => $giro308->id,
        'imported_by' => $admin->id,
        'filename' => "e2e_seed_{$suffix}.csv",
        'file_hash' => hash('sha256', "e2e-seed-{$suffix}"),
        'format' => 'csv',
        'mapping_version' => 'bri_v1',
        'total_rows' => 1,
        'imported_rows' => 1,
        'status' => BankImportStatus::DONE,
    ]);

    $raw = BankRawSource::create([
        'organization_id' => $org->id,
        'bank_import_id' => $import->id,
        'bank_account_id' => $giro308->id,
        'source_file' => $import->filename,
        'source_sheet' => 'GIRO 308',
        'source_row' => 2,
        'raw_data' => ['Tanggal' => '2026-07-05', 'Keterangan' => 'SETORAN MI DARWATA E2E', 'Kredit' => '5000000.00'],
        'row_fingerprint' => hash('sha256', "raw-{$suffix}"),
        'status' => BankRawSource::STATUS_NORMALIZED,
    ]);

    $btx = BankTransaction::create([
        'organization_id' => $org->id,
        'bank_account_id' => $giro308->id,
        'bank_import_id' => $import->id,
        'raw_source_id' => $raw->id,
        'row_sequence' => 1,
        'transaction_date' => '2026-07-05',
        'value_date' => '2026-07-05',
        'direction' => BankTransactionDirection::IN,
        'amount' => '5000000.00',
        'balance_after' => '5000000.00',
        'description' => 'SETORAN MI DARWATA E2E',
        'reference_number' => "REF-E2E-{$suffix}",
        'counterparty_id' => $school->id,
        'fingerprint' => hash('sha256', "btx-{$suffix}"),
        'status' => BankTransactionStatus::UNMATCHED,
    ]);

    $bizTx = BusinessTransaction::create([
        'organization_id' => $org->id,
        'transaction_number' => "BT-E2E-{$suffix}",
        'bank_transaction_id' => $btx->id,
        'fiscal_period_id' => $period->id,
        'transaction_date' => '2026-07-05',
        'transaction_type' => 'DIRECT_INCOME',
        'direction' => 'IN',
        'amount' => '5000000.00',
        'counterparty_id' => $school->id,
        'target_account_id' => $acc4100->id,
        'classification_status' => ClassificationStatus::CLASSIFIED,
        'classification_method' => ClassificationMethod::MANUAL->value,
        'classification_confidence' => 1.00,
        'description' => 'Setoran Iuran MI Darwata E2E',
        'status' => 'draft',
    ]);
    $btx->update(['classification_status' => ClassificationStatus::CLASSIFIED, 'business_transaction_id' => $bizTx->id]);

    $jeDraft = JournalEntry::create([
        'organization_id' => $org->id,
        'fiscal_period_id' => $period->id,
        'business_transaction_id' => $bizTx->id,
        'entry_number' => "JE-E2E-{$suffix}",
        'entry_date' => '2026-07-05',
        'entry_type' => JournalEntry::TYPE_RECEIPT,
        'reference' => "REF-E2E-{$suffix}",
        'description' => 'Setoran Iuran MI Darwata E2E',
        'status' => JournalEntry::STATUS_DRAFT,
        'created_by' => $operator->id,
    ]);
    JournalLine::create(['organization_id' => $org->id, 'journal_entry_id' => $jeDraft->id, 'line_number' => 1, 'account_id' => $acc1120->id, 'debit' => '5000000.00', 'credit' => '0.00', 'bank_account_id' => $giro308->id, 'counterparty_id' => $school->id]);
    JournalLine::create(['organization_id' => $org->id, 'journal_entry_id' => $jeDraft->id, 'line_number' => 2, 'account_id' => $acc4100->id, 'debit' => '0.00', 'credit' => '5000000.00', 'counterparty_id' => $school->id]);
    JournalEntrySource::create(['organization_id' => $org->id, 'journal_entry_id' => $jeDraft->id, 'source_type' => JournalEntrySource::TYPE_BUSINESS_TRANSACTION, 'source_id' => $bizTx->id, 'business_transaction_id' => $bizTx->id, 'leg_role' => JournalEntrySource::ROLE_PRIMARY]);

    $postedJe = app(JournalPostingService::class)->post($jeDraft, $approver);
    $bizTx->update(['status' => 'posted', 'posted_journal_entry_id' => $postedJe->id, 'posted_at' => $postedJe->posted_at, 'posted_by' => $approver->id]);

    // Seed Active Fund Allocation & Issued Receivable & Completed Reconciliation
    $allocService = app(FundAllocationService::class);
    $falDraft = $allocService->createDraft([
        'organization_id' => $org->id,
        'fund_id' => $fund->id,
        'allocation_date' => '2026-07-06',
        'source_type' => 'cash_receipt',
        'bank_account_id' => $giro304->id,
        'allocated_amount' => '3000000.00',
        'description' => 'Alokasi Awal Dana Abadi E2E',
    ], $operator);
    $allocService->submit($falDraft->id, $operator);
    $allocService->approveAndPost($falDraft->id, $approver);

    $billingType = BillingType::create([
        'organization_id' => $org->id,
        'code' => "SPP-E2E-{$suffix}",
        'name' => 'Iuran SPP E2E',
        'category' => BillingCategory::ROUTINE->value,
        'billing_cycle' => BillingCycle::MONTHLY->value,
        'target_account_id' => $acc4100->id,
        'receivable_account_id' => $acc1210->id,
        'is_active' => true,
        'created_by' => $admin->id,
    ]);
    $invService = app(InvoiceService::class);
    $invDraft = $invService->createDraft(new CreateInvoiceDTO(
        organizationId: (int) $org->id,
        counterpartyId: (int) $school->id,
        receivableType: 'school_fee',
        issueDate: '2026-07-10',
        dueDate: '2026-07-31',
        billingPeriod: '2026-07',
        items: [new InvoiceItemDTO((int) $billingType->id, null, 'SPP Juli E2E', 1, '1500000.00')],
        bankAccountId: (int) $giro304->id
    ), $operator);
    $invSub = $invService->submitForApproval($invDraft, $operator);
    $invApp = $invService->approve($invSub, $approver);
    $invService->issue($invApp, $approver);

    $reconService = app(ReconciliationSessionService::class);
    $recon = $reconService->create([
        'bank_account_id' => $giro308->id,
        'fiscal_period_id' => $period->id,
        'statement_opening_balance' => '0.00',
    ], $reconciler);
    app(ReconciliationMatchingEngine::class)->runAutoMatch($recon->id, $reconciler);
    $reconService->submit($recon->id, $reconciler);
    $reconService->approveAndFinalize($recon->id, $approver);

    AuditService::log(
        action: 'P147_E2E_FIXTURE_SEEDED',
        modelType: Organization::class,
        modelId: $org->id,
        newValues: ['org_code' => $org->code],
        userId: $admin->id,
        organizationId: $org->id,
        notes: 'E2E P14.7 fixture ready'
    );

    TenantContext::reset();

    echo json_encode([
        'org_id' => $org->id,
        'org_code' => $org->code,
        'period_id' => $period->id,
        'bank_account_308_id' => $giro308->id,
        'acc_1110_id' => $acc1110->id,
        'acc_2110_id' => $acc2110->id,
        'acc_4100_id' => $acc4100->id,
        'superadmin_id' => $superAdmin->id,
        'users' => [
            'SUPER_ADMIN' => $superAdmin->email,
            'ACCOUNTING_ADMIN' => $admin->email,
            'ACCOUNTING_OPERATOR' => $operator->email,
            'APPROVER' => $approver->email,
            'RECONCILER' => $reconciler->email,
            'REPORT_VIEWER' => $viewer->email,
            'AUDITOR' => $auditor->email,
        ],
    ]);
    exit(0);
}

if ($action === 'teardown') {
    $orgId = (int) ($argv[2] ?? 0);
    $superAdminId = (int) ($argv[3] ?? 0);

    PostgresTestCleanup::withoutImmutabilityTriggers($conn, function () use ($conn, $orgId, $superAdminId) {
        if ($orgId > 0) {
            if (Schema::connection('pgsql')->hasTable('counterparty_credit_balances')) {
                $conn->table('counterparty_credit_balances')->where('organization_id', $orgId)->update(['source_allocation_id' => null]);
            }
            foreach ([
                'audit_logs',
                'reconciliation_events',
                'reconciliation_items',
                'reconciliation_match_groups',
                'reconciliations',
                'fund_returns',
                'fund_realizations',
                'fund_commitments',
                'fund_ledger_entries',
                'fund_allocations',
                'funds',
                'credit_balance_ledger_entries',
                'receivable_allocations',
                'counterparty_credit_balances',
                'receivable_ledger_entries',
                'payment_receipts',
                'invoice_items',
                'receivables',
                'tariff_versions',
                'billing_types',
                'classification_suggestions',
                'classification_rules',
                'journal_entry_sources',
                'journal_lines',
                'journal_entries',
                'journal_sequences',
                'business_transactions',
                'bank_transactions',
                'bank_raw_sources',
                'bank_imports',
                'bank_accounts',
                'counterparties',
                'accounts',
                'fiscal_periods',
            ] as $table) {
                if (Schema::connection('pgsql')->hasTable($table)) {
                    $conn->table($table)->where('organization_id', $orgId)->delete();
                }
            }
            $userIds = $conn->table('users')->where('organization_id', $orgId)->pluck('id')->all();
            if ($superAdminId > 0) {
                $userIds[] = $superAdminId;
            }
            $userIds = array_values(array_unique(array_filter($userIds)));
            if (! empty($userIds)) {
                $conn->table('audit_logs')->whereIn('user_id', $userIds)->delete();
                $conn->table('personal_access_tokens')->whereIn('tokenable_id', $userIds)->delete();
                $conn->table('model_has_roles')->whereIn('model_id', $userIds)->delete();
                $conn->table('model_has_permissions')->whereIn('model_id', $userIds)->delete();
                $conn->table('users')->whereIn('id', $userIds)->delete();
            }
            $conn->table('organizations')->where('id', $orgId)->delete();
        }
    });

    echo json_encode(['cleaned_org_id' => $orgId]);
    exit(0);
}

fwrite(STDERR, "Usage: php p147_e2e_fixture.php [setup|teardown <orgId> <superAdminId>]\n");
exit(1);
