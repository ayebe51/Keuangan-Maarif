<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AllocationPolicyController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BankAccountController;
use App\Http\Controllers\Api\BankImportController;
use App\Http\Controllers\Api\BankTransactionController;
use App\Http\Controllers\Api\BillingTypeController;
use App\Http\Controllers\Api\BusinessTransactionController;
use App\Http\Controllers\Api\BusinessTransactionPostingController;
use App\Http\Controllers\Api\CatalogProductController;
use App\Http\Controllers\Api\ClassificationRuleController;
use App\Http\Controllers\Api\CounterpartyController;
use App\Http\Controllers\Api\CreditBalanceController;
use App\Http\Controllers\Api\FiscalPeriodController;
use App\Http\Controllers\Api\FundAllocationController;
use App\Http\Controllers\Api\FundCommitmentController;
use App\Http\Controllers\Api\FundController;
use App\Http\Controllers\Api\FundRealizationController;
use App\Http\Controllers\Api\FundReportController;
use App\Http\Controllers\Api\FundReturnController;
use App\Http\Controllers\Api\JournalEntryController;
use App\Http\Controllers\Api\OpeningBalanceController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\PaymentAllocationController;
use App\Http\Controllers\Api\PaymentReceiptController;
use App\Http\Controllers\Api\PayrollAttendanceController;
use App\Http\Controllers\Api\PayrollDeviceAndLocationController;
use App\Http\Controllers\Api\PayrollDisbursementController;
use App\Http\Controllers\Api\PayrollMasterController;
use App\Http\Controllers\Api\PayrollRunController;
use App\Http\Controllers\Api\ProgramController;
use App\Http\Controllers\Api\PwaAttendanceController;
use App\Http\Controllers\Api\ReceivableAgingController;
use App\Http\Controllers\Api\ReceivableController;
use App\Http\Controllers\Api\ReceivableWaiverController;
use App\Http\Controllers\Api\ReconciliationController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SystemHealthController;
use App\Http\Controllers\Api\TariffController;
use App\Http\Controllers\Api\TransactionCategoryController;
use App\Http\Controllers\Api\TransactionClassificationController;
use App\Http\Controllers\Api\TuitionBillingController;
use App\Http\Controllers\Api\TuitionEnrollmentController;
use App\Http\Controllers\Api\TuitionImportController;
use App\Http\Controllers\Api\TuitionMasterController;
use App\Http\Controllers\Api\TuitionPaymentAndReportController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Public routes
    Route::get('/health', [SystemHealthController::class, 'liveness'])->name('health.liveness');
    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:auth-login')
        ->name('auth.login');

    // Phase 19 (Public PWA Scanner without user login; device-token authenticated)
    Route::prefix('pwa-attendance')->name('pwa-attendance.')->group(function () {
        Route::get('/context', [PwaAttendanceController::class, 'context'])
            ->middleware('throttle:60,1')
            ->name('context');
        Route::post('/challenge', [PwaAttendanceController::class, 'challenge'])
            ->middleware(['pwa.device', 'throttle:60,1'])
            ->name('challenge');
        Route::post('/scan', [PwaAttendanceController::class, 'scan'])
            ->middleware(['pwa.device', 'throttle:batch-mutation'])
            ->name('scan');
    });

    // Protected routes (Sanctum)
    Route::middleware('auth:sanctum')->group(function () {
        // System Health & Readiness Telemetry (SUPER_ADMIN or audit.view)
        Route::get('/admin/system-health', [SystemHealthController::class, 'systemHealth'])->name('admin.system-health');
        // Auth endpoints
        Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::post('/auth/change-password', [AuthController::class, 'changePassword'])
            ->middleware('throttle:auth-login')
            ->name('auth.change-password');
        Route::post('/auth/switch-organization', [AuthController::class, 'switchOrganization'])->name('auth.switch-organization');

        // Organization Management
        Route::apiResource('organizations', OrganizationController::class);

        // User Management
        Route::apiResource('users', UserController::class);

        // Tenant-Scoped Accounting Module
        Route::middleware(['tenant.require'])->group(function () {
            // Audit Trail (Read-only, audit.view gated)
            Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
            Route::get('/audit-logs/{id}', [AuditLogController::class, 'show'])->name('audit-logs.show');

            // Fiscal Periods
            Route::get('/fiscal-periods', [FiscalPeriodController::class, 'index'])->name('fiscal-periods.index');
            Route::post('/fiscal-periods', [FiscalPeriodController::class, 'store'])->name('fiscal-periods.store');
            Route::post('/fiscal-periods/{id}/close', [FiscalPeriodController::class, 'close'])->name('fiscal-periods.close');
            Route::post('/fiscal-periods/{id}/reopen', [FiscalPeriodController::class, 'reopen'])->name('fiscal-periods.reopen');

            // Chart of Accounts (COA)
            Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
            Route::get('/accounts/tree', [AccountController::class, 'tree'])->name('accounts.tree');
            Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
            Route::put('/accounts/{id}', [AccountController::class, 'update'])->name('accounts.update');
            Route::get('/accounts/mappings', [AccountController::class, 'mappings'])->name('accounts.mappings');
            Route::post('/accounts/mappings', [AccountController::class, 'storeMapping'])->name('accounts.store-mapping');

            // Journal Entries
            Route::get('/journal-entries', [JournalEntryController::class, 'index'])->name('journal-entries.index');
            Route::get('/journal-entries/{id}', [JournalEntryController::class, 'show'])->name('journal-entries.show');
            Route::post('/journal-entries', [JournalEntryController::class, 'store'])->name('journal-entries.store');
            Route::post('/journal-entries/{id}/post', [JournalEntryController::class, 'post'])->name('journal-entries.post');
            Route::post('/journal-entries/{id}/reverse', [JournalEntryController::class, 'reverse'])->name('journal-entries.reverse');

            // Opening Balances
            Route::get('/opening-balances', [OpeningBalanceController::class, 'index'])->name('opening-balances.index');
            Route::post('/opening-balances', [OpeningBalanceController::class, 'store'])->name('opening-balances.store');
            Route::post('/opening-balances/{id}/process', [OpeningBalanceController::class, 'process'])
                ->middleware('throttle:batch-mutation')
                ->name('opening-balances.process');

            // Master Data: Bank Accounts
            Route::apiResource('bank-accounts', BankAccountController::class);

            // Master Data: Counterparties & Aliases
            Route::post('/counterparties/resolve', [CounterpartyController::class, 'resolve'])->name('counterparties.resolve');
            Route::get('/counterparties/resolve', [CounterpartyController::class, 'resolve']);
            Route::post('/counterparties/{id}/aliases', [CounterpartyController::class, 'addAlias'])->name('counterparties.add-alias');
            Route::delete('/counterparties/{id}/aliases/{aliasId}', [CounterpartyController::class, 'removeAlias'])->name('counterparties.remove-alias');
            Route::apiResource('counterparties', CounterpartyController::class);

            // P22.1 Canonical Master Madrasah & Academic Years (DEC-P22-003 Option A)
            Route::prefix('master-data')->name('master-data.')->group(function () {
                Route::get('/schools/check-duplicates', [TuitionMasterController::class, 'schoolsCheckDuplicates'])->name('schools.check-duplicates');
                Route::get('/schools', [TuitionMasterController::class, 'schoolsIndex'])->name('schools.index');
                Route::post('/schools', [TuitionMasterController::class, 'schoolsStore'])->name('schools.store');
                Route::put('/schools/{counterpartyId}', [TuitionMasterController::class, 'schoolsUpdate'])->name('schools.update');
                Route::get('/schools/{counterpartyId}/aliases', [TuitionMasterController::class, 'schoolAliasesIndex'])->name('schools.aliases.index');
                Route::post('/schools/{counterpartyId}/aliases', [TuitionMasterController::class, 'schoolAliasesStore'])->name('schools.aliases.store');
                Route::delete('/schools/{counterpartyId}/aliases/{aliasId}', [TuitionMasterController::class, 'schoolAliasesDestroy'])->name('schools.aliases.destroy');

                Route::get('/academic-years', [TuitionMasterController::class, 'academicYearsIndex'])->name('academic-years.index');
                Route::post('/academic-years', [TuitionMasterController::class, 'academicYearsStore'])->name('academic-years.store');
                Route::post('/academic-years/{id}/activate', [TuitionMasterController::class, 'academicYearsActivate'])->name('academic-years.activate');
                Route::post('/academic-years/{id}/close', [TuitionMasterController::class, 'academicYearsClose'])->name('academic-years.close');
            });

            // Master Data: Transaction Categories
            Route::apiResource('transaction-categories', TransactionCategoryController::class);

            // Master Data: Funds (Phase 9 Hardened; 4 legacy Phase 4 mutation routes decommissioned with 410 Gone under TD-F03)
            Route::get('/funds/{id}/summary', [FundController::class, 'summary'])->name('funds.summary');
            Route::get('/funds/{id}/ledger', [FundController::class, 'ledger'])->name('funds.ledger');
            Route::post('/funds/{id}/close', [FundController::class, 'close'])->name('funds.close');
            Route::post('/funds/{id}/allocate', [FundController::class, 'allocate'])->name('funds.allocate');
            Route::post('/funds/allocations/{allocationId}/commit', [FundController::class, 'commit'])->name('funds.commit');
            Route::post('/funds/allocations/{allocationId}/disburse', [FundController::class, 'disburse'])->name('funds.disburse');
            Route::post('/funds/allocations/{allocationId}/return', [FundController::class, 'returnFunds'])->name('funds.return');
            Route::apiResource('funds', FundController::class);

            // Phase 9: GL-Integrated Fund Allocations (P9.2)
            Route::post('/fund-allocations/{id}/submit', [FundAllocationController::class, 'submit'])->name('fund-allocations.submit');
            Route::post('/fund-allocations/{id}/approve', [FundAllocationController::class, 'approve'])->name('fund-allocations.approve');
            Route::post('/fund-allocations/{id}/reject', [FundAllocationController::class, 'reject'])->name('fund-allocations.reject');
            Route::post('/fund-allocations/{id}/cancel', [FundAllocationController::class, 'cancel'])->name('fund-allocations.cancel');
            Route::post('/fund-allocations/{id}/reverse', [FundAllocationController::class, 'reverse'])->name('fund-allocations.reverse');
            Route::apiResource('fund-allocations', FundAllocationController::class)->only(['index', 'store', 'show']);

            // Phase 9: Non-GL Fund Commitments / Encumbrance (P9.3)
            Route::post('/fund-commitments/{id}/approve', [FundCommitmentController::class, 'approve'])->name('fund-commitments.approve');
            Route::post('/fund-commitments/{id}/release', [FundCommitmentController::class, 'release'])->name('fund-commitments.release');
            Route::post('/fund-commitments/{id}/cancel', [FundCommitmentController::class, 'cancel'])->name('fund-commitments.cancel');
            Route::apiResource('fund-commitments', FundCommitmentController::class)->only(['index', 'store', 'show']);

            // Phase 9: GL-Integrated Fund Realizations / Disbursements (P9.4 & P9.6)
            Route::post('/fund-realizations/match-bank', [FundRealizationController::class, 'matchBank'])->name('fund-realizations.match-bank');
            Route::post('/fund-realizations/{id}/submit', [FundRealizationController::class, 'submit'])->name('fund-realizations.submit');
            Route::post('/fund-realizations/{id}/approve', [FundRealizationController::class, 'approve'])->name('fund-realizations.approve');
            Route::post('/fund-realizations/{id}/reject', [FundRealizationController::class, 'reject'])->name('fund-realizations.reject');
            Route::post('/fund-realizations/{id}/cancel', [FundRealizationController::class, 'cancel'])->name('fund-realizations.cancel');
            Route::post('/fund-realizations/{id}/reverse', [FundRealizationController::class, 'reverse'])->name('fund-realizations.reverse');
            Route::apiResource('fund-realizations', FundRealizationController::class)->only(['index', 'store', 'show']);

            // Phase 9: GL-Integrated Fund Returns / LPJ Sisa Dana (P9.5)
            Route::post('/fund-returns/{id}/submit', [FundReturnController::class, 'submit'])->name('fund-returns.submit');
            Route::post('/fund-returns/{id}/approve', [FundReturnController::class, 'approve'])->name('fund-returns.approve');
            Route::post('/fund-returns/{id}/reject', [FundReturnController::class, 'reject'])->name('fund-returns.reject');
            Route::post('/fund-returns/{id}/cancel', [FundReturnController::class, 'cancel'])->name('fund-returns.cancel');
            Route::post('/fund-returns/{id}/reverse', [FundReturnController::class, 'reverse'])->name('fund-returns.reverse');
            Route::apiResource('fund-returns', FundReturnController::class)->only(['index', 'store', 'show']);

            // Phase 20.6: Allocation Policy Engine & Entitlement Settlement Gate API
            Route::get('/allocation-policies', [AllocationPolicyController::class, 'index'])->name('allocation-policies.index');
            Route::post('/allocation-policies', [AllocationPolicyController::class, 'store'])->name('allocation-policies.store');
            Route::get('/allocation-policies/{id}', [AllocationPolicyController::class, 'show'])->name('allocation-policies.show');
            Route::post('/allocation-policies/{id}/submit', [AllocationPolicyController::class, 'submit'])->name('allocation-policies.submit');
            Route::post('/allocation-policies/{id}/approve', [AllocationPolicyController::class, 'approve'])->name('allocation-policies.approve');
            Route::post('/allocation-policies/{id}/reject', [AllocationPolicyController::class, 'reject'])->name('allocation-policies.reject');
            Route::post('/allocation-policies/{id}/preview-calculation', [AllocationPolicyController::class, 'previewCalculation'])->name('allocation-policies.preview-calculation');
            Route::post('/allocation-policies/{id}/accrue-entitlements', [AllocationPolicyController::class, 'accrueEntitlements'])->name('allocation-policies.accrue-entitlements');
            Route::get('/allocation-entitlements', [AllocationPolicyController::class, 'entitlementsIndex'])->name('allocation-entitlements.index');

            // Phase 9: Fund Subledger-to-GL Reconciliation & Dimensional Fund Position (P9.7)
            Route::get('/reports/fund-gl-reconciliation', [FundReportController::class, 'glReconciliation'])->name('reports.fund-gl-reconciliation');
            Route::get('/reports/fund-position', [FundReportController::class, 'position'])->name('reports.fund-position');

            // Phase 11: Official Financial Reporting, Unified Drill-Down & Export Engine (P11.7)
            Route::get('/reports/dashboard', [ReportController::class, 'dashboard'])->name('reports.dashboard');
            Route::get('/reports/bank-book', [ReportController::class, 'bankBook'])->name('reports.bank-book');
            Route::get('/reports/general-journal', [ReportController::class, 'generalJournal'])->name('reports.general-journal');
            Route::get('/reports/general-ledger', [ReportController::class, 'generalLedger'])->name('reports.general-ledger');
            Route::get('/reports/trial-balance', [ReportController::class, 'trialBalance'])->name('reports.trial-balance');
            Route::get('/reports/receivables', [ReportController::class, 'receivables'])->name('reports.receivables');
            Route::get('/reports/fund-allocations', [ReportController::class, 'fundAllocations'])->name('reports.fund-allocations');
            Route::get('/reports/bank-reconciliations', [ReportController::class, 'bankReconciliations'])->name('reports.bank-reconciliations');
            Route::get('/reports/balance-sheet', [ReportController::class, 'balanceSheet'])->name('reports.balance-sheet');
            Route::get('/reports/cash-flow', [ReportController::class, 'cashFlow'])->name('reports.cash-flow');
            Route::get('/reports/real-cash-breakdown', [ReportController::class, 'realCashBreakdown'])->name('reports.real-cash-breakdown');
            Route::get('/reports/activity-statement', [ReportController::class, 'activityStatement'])->name('reports.activity-statement');
            Route::get('/reports/drill-down', [ReportController::class, 'drillDown'])->name('reports.drill-down');
            Route::get('/reports/{reportType}/export', [ReportController::class, 'export'])
                ->middleware('throttle:report-export')
                ->name('reports.export');

            // Master Data: Programs
            Route::apiResource('programs', ProgramController::class);

            // Phase 8: Master Data - Billing Types (P8.1)
            Route::post('/billing-types/{id}/toggle-active', [BillingTypeController::class, 'toggleActive'])->name('billing-types.toggle-active');
            Route::apiResource('billing-types', BillingTypeController::class);

            // Phase 22.2: Katalog Produk & Layanan (P1-02)
            Route::post('/catalog-products/{id}/toggle-active', [CatalogProductController::class, 'toggleActive'])->name('catalog-products.toggle-active');
            Route::apiResource('catalog-products', CatalogProductController::class)->except(['destroy']);

            // Phase 8: Billing Rules & Tariff Management (P8.2)
            Route::get('/tariffs/resolve', [TariffController::class, 'resolve'])->name('tariffs.resolve');
            Route::get('/billing-types/{billingTypeId}/tariffs', [TariffController::class, 'history'])->name('billing-types.tariffs.history');
            Route::post('/tariffs/{id}/submit', [TariffController::class, 'submit'])->name('tariffs.submit');
            Route::post('/tariffs/{id}/approve', [TariffController::class, 'approve'])->name('tariffs.approve');
            Route::post('/tariffs/{id}/activate', [TariffController::class, 'activate'])->name('tariffs.activate');
            Route::post('/tariffs/{id}/expire', [TariffController::class, 'expire'])->name('tariffs.expire');
            Route::post('/tariffs/{id}/cancel', [TariffController::class, 'cancel'])->name('tariffs.cancel');
            Route::apiResource('tariffs', TariffController::class);

            // Phase 8: Invoicing & Receivable Subledger (P8.3)
            Route::get('/counterparties/{counterpartyId}/receivable-ledger', [ReceivableController::class, 'counterpartyLedger'])->name('counterparties.receivable-ledger');
            Route::get('/receivables/{id}/ledger', [ReceivableController::class, 'ledger'])->name('receivables.ledger');
            Route::post('/receivables/{id}/submit', [ReceivableController::class, 'submit'])->name('receivables.submit');
            Route::post('/receivables/{id}/approve', [ReceivableController::class, 'approve'])->name('receivables.approve');
            Route::post('/receivables/{id}/issue', [ReceivableController::class, 'issue'])->name('receivables.issue');
            Route::post('/receivables/{id}/cancel', [ReceivableController::class, 'cancel'])->name('receivables.cancel');
            Route::apiResource('receivables', ReceivableController::class);

            // Phase 8: Payment Receipt & Allocation Engine (P8.4)
            Route::get('/payment-receipts/review-queue', [PaymentReceiptController::class, 'reviewQueue'])->name('payment-receipts.review-queue');
            Route::get('/payment-receipts/unapplied-summary', [CreditBalanceController::class, 'unappliedSummary'])->name('payment-receipts.unapplied-summary');
            Route::post('/payment-receipts/{id}/link-bank-transaction', [PaymentReceiptController::class, 'linkBankTransaction'])->name('payment-receipts.link-bank-transaction');
            Route::post('/payment-receipts/{id}/mark-review', [PaymentReceiptController::class, 'markReview'])->name('payment-receipts.mark-review');
            Route::get('/payment-receipts/{id}/resolve-candidates', [PaymentReceiptController::class, 'resolveCandidates'])->name('payment-receipts.resolve-candidates');
            Route::get('/payment-receipts/{id}/allocations', [PaymentAllocationController::class, 'receiptHistory'])->name('payment-receipts.allocations');
            Route::post('/payment-receipts/{id}/resolve-unapplied', [CreditBalanceController::class, 'resolveUnappliedReceipt'])->name('payment-receipts.resolve-unapplied');
            Route::apiResource('payment-receipts', PaymentReceiptController::class)->only(['index', 'store', 'show']);

            Route::post('/receivable-allocations/auto-match', [PaymentAllocationController::class, 'autoMatch'])->name('receivable-allocations.auto-match');
            Route::post('/receivable-allocations/multi', [PaymentAllocationController::class, 'storeMulti'])->name('receivable-allocations.multi');
            Route::post('/receivable-allocations/partial', [PaymentAllocationController::class, 'storePartial'])->name('receivable-allocations.partial');
            Route::post('/receivable-allocations/overpayment', [PaymentAllocationController::class, 'storeOverpayment'])->name('receivable-allocations.overpayment');
            Route::post('/receivable-allocations/{id}/reverse', [PaymentAllocationController::class, 'reverse'])->name('receivable-allocations.reverse');
            Route::apiResource('receivable-allocations', PaymentAllocationController::class)->only(['index', 'store', 'show']);

            Route::get('/receivables/{id}/allocations', [PaymentAllocationController::class, 'invoiceHistory'])->name('receivables.allocations');

            // Phase 8: Credit Balances & Unapplied Cash Allocation (P8.5 — CR-P8-001)
            Route::post('/credit-balances/apply', [CreditBalanceController::class, 'apply'])->name('credit-balances.apply');
            Route::post('/credit-balances/{id}/approve', [CreditBalanceController::class, 'approve'])->name('credit-balances.approve');
            Route::post('/credit-balances/{id}/reverse', [CreditBalanceController::class, 'reverse'])->name('credit-balances.reverse');
            Route::get('/credit-balances', [CreditBalanceController::class, 'index'])->name('credit-balances.index');
            Route::get('/credit-balances/{id}', [CreditBalanceController::class, 'show'])->name('credit-balances.show');
            Route::post('/unapplied-cash/allocate-to-receivable', [CreditBalanceController::class, 'allocateUnappliedToReceivable'])->name('unapplied-cash.allocate-to-receivable');
            Route::get('/counterparties/{counterpartyId}/credit-balances', [CreditBalanceController::class, 'counterpartySummary'])->name('counterparties.credit-balances');

            // Phase 8: AR Aging, Counterparty Balance, Subledger-to-GL Reconciliation & Waivers (P8.7)
            Route::get('/reports/receivable-aging', [ReceivableAgingController::class, 'summary'])->name('reports.receivable-aging');
            Route::get('/reports/receivable-aging/detail', [ReceivableAgingController::class, 'detail'])->name('reports.receivable-aging.detail');
            Route::get('/counterparties/{counterpartyId}/receivable-balance', [ReceivableAgingController::class, 'counterpartyBalance'])->name('counterparties.receivable-balance');
            Route::get('/reports/subledger-reconciliation', [ReceivableAgingController::class, 'subledgerReconciliation'])->name('reports.subledger-reconciliation');
            Route::get('/receivables/{id}/waivers', [ReceivableWaiverController::class, 'index'])->name('receivables.waivers.index');
            Route::post('/receivables/{id}/waivers', [ReceivableWaiverController::class, 'store'])->name('receivables.waivers.store');
            Route::post('/receivable-waivers/{id}/approve', [ReceivableWaiverController::class, 'approve'])->name('receivable-waivers.approve');
            Route::post('/receivable-waivers/{id}/reject', [ReceivableWaiverController::class, 'reject'])->name('receivable-waivers.reject');

            // Phase 17: Student Tuition & BRI Smart Billing (BRIVA) Module
            Route::prefix('tuition')->name('tuition.')->group(function () {
                // Master Madrasah & Academic Years (backward-compatible aliases to P22.1 canonical master)
                Route::get('/schools/check-duplicates', [TuitionMasterController::class, 'schoolsCheckDuplicates'])->name('schools.check-duplicates');
                Route::get('/schools', [TuitionMasterController::class, 'schoolsIndex'])->name('schools.index');
                Route::post('/schools', [TuitionMasterController::class, 'schoolsStore'])->name('schools.store');
                Route::get('/schools/export-briva', [TuitionBillingController::class, 'exportBrivaCustomers'])
                    ->middleware('throttle:report-export')
                    ->name('schools.export-briva');
                Route::put('/schools/{counterpartyId}', [TuitionMasterController::class, 'schoolsUpdate'])->name('schools.update');
                Route::get('/schools/{counterpartyId}/aliases', [TuitionMasterController::class, 'schoolAliasesIndex'])->name('schools.aliases.index');
                Route::post('/schools/{counterpartyId}/aliases', [TuitionMasterController::class, 'schoolAliasesStore'])->name('schools.aliases.store');
                Route::delete('/schools/{counterpartyId}/aliases/{aliasId}', [TuitionMasterController::class, 'schoolAliasesDestroy'])->name('schools.aliases.destroy');
                Route::get('/academic-years', [TuitionMasterController::class, 'academicYearsIndex'])->name('academic-years.index');
                Route::post('/academic-years', [TuitionMasterController::class, 'academicYearsStore'])->name('academic-years.store');
                Route::post('/academic-years/{id}/activate', [TuitionMasterController::class, 'academicYearsActivate'])->name('academic-years.activate');
                Route::post('/academic-years/{id}/close', [TuitionMasterController::class, 'academicYearsClose'])->name('academic-years.close');

                // Student Enrollments per Semester (Maker-Checker)
                Route::get('/enrollments', [TuitionEnrollmentController::class, 'index'])->name('enrollments.index');
                Route::post('/enrollments', [TuitionEnrollmentController::class, 'store'])->name('enrollments.store');
                Route::post('/enrollments/bulk-approve', [TuitionEnrollmentController::class, 'bulkApprove'])
                    ->middleware('throttle:batch-mutation')
                    ->name('enrollments.bulk-approve');
                Route::post('/enrollments/{id}/submit', [TuitionEnrollmentController::class, 'submit'])->name('enrollments.submit');
                Route::post('/enrollments/{id}/approve', [TuitionEnrollmentController::class, 'approve'])->name('enrollments.approve');

                // Excel/CSV Staging Import
                Route::post('/imports/preview', [TuitionImportController::class, 'preview'])
                    ->middleware('throttle:bank-import')
                    ->name('imports.preview');
                Route::get('/imports/{batchId}', [TuitionImportController::class, 'show'])->name('imports.show');
                Route::post('/imports/{batchId}/commit', [TuitionImportController::class, 'commit'])
                    ->middleware('throttle:batch-mutation')
                    ->name('imports.commit');

                // Tuition Billing Batches & BRIVA Export
                Route::get('/billing-batches', [TuitionBillingController::class, 'index'])->name('billing-batches.index');
                Route::post('/billing-batches/preview', [TuitionBillingController::class, 'preview'])->name('billing-batches.preview');
                Route::post('/billing-batches', [TuitionBillingController::class, 'store'])
                    ->middleware('throttle:batch-mutation')
                    ->name('billing-batches.store');
                Route::get('/billing-batches/{id}', [TuitionBillingController::class, 'show'])->name('billing-batches.show');
                Route::post('/billing-batches/{id}/submit', [TuitionBillingController::class, 'submit'])->name('billing-batches.submit');
                Route::post('/billing-batches/{id}/approve-issue', [TuitionBillingController::class, 'approveAndIssue'])
                    ->middleware('throttle:batch-mutation')
                    ->name('billing-batches.approve-issue');
                Route::post('/billing-batches/{id}/cancel', [TuitionBillingController::class, 'cancel'])->name('billing-batches.cancel');
                Route::get('/billing-batches/{id}/export-briva', [TuitionBillingController::class, 'exportBriva'])
                    ->middleware('throttle:report-export')
                    ->name('billing-batches.export-briva');

                // Multi-Month Allocation & Matrix Reports
                Route::post('/payments/preview-allocation', [TuitionPaymentAndReportController::class, 'previewAllocation'])->name('payments.preview-allocation');
                Route::post('/payments/allocate-multi', [TuitionPaymentAndReportController::class, 'allocateMulti'])
                    ->middleware('throttle:batch-mutation')
                    ->name('payments.allocate-multi');
                Route::get('/reports/matrix', [TuitionPaymentAndReportController::class, 'matrix'])->name('reports.matrix');
                Route::get('/reports/matrix/export', [TuitionPaymentAndReportController::class, 'exportMatrix'])
                    ->middleware('throttle:report-export')
                    ->name('reports.matrix.export');
            });

            // Phase 18: Staff Attendance & Honorarium Module
            Route::prefix('payroll')->name('payroll.')->group(function () {
                // Master Staff, Components, Schemes & Assignments
                Route::get('/staff', [PayrollMasterController::class, 'staffIndex'])->name('staff.index');
                Route::post('/staff', [PayrollMasterController::class, 'staffStore'])->name('staff.store');
                Route::put('/staff/{staffId}', [PayrollMasterController::class, 'staffUpdate'])->name('staff.update');

                Route::get('/components', [PayrollMasterController::class, 'componentsIndex'])->name('components.index');
                Route::post('/components', [PayrollMasterController::class, 'componentsStore'])->name('components.store');
                Route::put('/components/{componentId}', [PayrollMasterController::class, 'componentsUpdate'])->name('components.update');

                Route::get('/schemes', [PayrollMasterController::class, 'schemesIndex'])->name('schemes.index');
                Route::post('/schemes', [PayrollMasterController::class, 'schemesStore'])->name('schemes.store');
                Route::post('/schemes/{schemeId}/submit', [PayrollMasterController::class, 'schemesSubmit'])->name('schemes.submit');
                Route::post('/schemes/{schemeId}/approve', [PayrollMasterController::class, 'schemesApprove'])->name('schemes.approve');
                Route::post('/schemes/{schemeId}/reject', [PayrollMasterController::class, 'schemesReject'])->name('schemes.reject');

                Route::get('/assignments', [PayrollMasterController::class, 'assignmentsIndex'])->name('assignments.index');
                Route::post('/assignments', [PayrollMasterController::class, 'assignmentsStore'])->name('assignments.store');
                Route::post('/assignments/{assignmentId}/approve', [PayrollMasterController::class, 'assignmentsApprove'])->name('assignments.approve');

                // Attendance Periods, Daily Records & Machine Import
                Route::get('/attendance/periods', [PayrollAttendanceController::class, 'periodsIndex'])->name('attendance.periods.index');
                Route::post('/attendance/periods', [PayrollAttendanceController::class, 'periodsStore'])->name('attendance.periods.store');
                Route::get('/attendance/periods/{periodId}/records', [PayrollAttendanceController::class, 'recordsIndex'])->name('attendance.periods.records');
                Route::post('/attendance/periods/{periodId}/bulk-upsert', [PayrollAttendanceController::class, 'recordsBulkUpsert'])
                    ->middleware('throttle:batch-mutation')
                    ->name('attendance.periods.bulk-upsert');
                Route::post('/attendance/periods/{periodId}/import', [PayrollAttendanceController::class, 'recordsImport'])
                    ->middleware('throttle:bank-import')
                    ->name('attendance.periods.import');
                Route::post('/attendance/periods/{periodId}/submit', [PayrollAttendanceController::class, 'periodsSubmit'])->name('attendance.periods.submit');
                Route::post('/attendance/periods/{periodId}/approve', [PayrollAttendanceController::class, 'periodsApprove'])->name('attendance.periods.approve');
                Route::post('/attendance/periods/{periodId}/reopen', [PayrollAttendanceController::class, 'periodsReopen'])->name('attendance.periods.reopen');

                // Payroll Runs & Slip Downloads
                Route::get('/runs', [PayrollRunController::class, 'index'])->name('runs.index');
                Route::post('/runs', [PayrollRunController::class, 'store'])
                    ->middleware('throttle:batch-mutation')
                    ->name('runs.store');
                Route::get('/runs/{runId}', [PayrollRunController::class, 'show'])->name('runs.show');
                Route::post('/runs/{runId}/approve-and-post', [PayrollRunController::class, 'approveAndPost'])
                    ->middleware('throttle:batch-mutation')
                    ->name('runs.approve-and-post');
                Route::post('/runs/{runId}/cancel', [PayrollRunController::class, 'cancel'])->name('runs.cancel');
                Route::get('/runs/{runId}/items/{itemId}/slip-pdf', [PayrollRunController::class, 'exportSlipPdf'])
                    ->middleware('throttle:report-export')
                    ->name('runs.items.slip-pdf');
                Route::get('/runs/{runId}/slips-pdf', [PayrollRunController::class, 'exportBatchSlipsPdf'])
                    ->middleware('throttle:report-export')
                    ->name('runs.slips-pdf');

                // Self-Service Slips (OD-P18-05)
                Route::get('/my-slips', [PayrollRunController::class, 'mySlips'])->name('my-slips.index');
                Route::get('/my-slips/{itemId}/pdf', [PayrollRunController::class, 'mySlipPdf'])
                    ->middleware('throttle:report-export')
                    ->name('my-slips.pdf');

                // Disbursements, Reconciliation 2300 & Bank Link
                Route::get('/disbursements', [PayrollDisbursementController::class, 'index'])->name('disbursements.index');
                Route::post('/disbursements', [PayrollDisbursementController::class, 'store'])
                    ->middleware('throttle:batch-mutation')
                    ->name('disbursements.store');
                Route::post('/disbursements/{disbursementId}/approve-and-post', [PayrollDisbursementController::class, 'approveAndPost'])
                    ->middleware('throttle:batch-mutation')
                    ->name('disbursements.approve-and-post');
                Route::post('/disbursements/{disbursementId}/link-bank-transaction', [PayrollDisbursementController::class, 'linkBankTransaction'])
                    ->name('disbursements.link-bank-transaction');
                Route::get('/disbursements/{disbursementId}/export-xlsx', [PayrollDisbursementController::class, 'exportDisbursementXlsx'])
                    ->middleware('throttle:report-export')
                    ->name('disbursements.export-xlsx');
                Route::get('/reconciliation', [PayrollDisbursementController::class, 'reconciliation'])->name('reconciliation');

                // Phase 19: Locations (Geofencing), Shifts WIB, QR Badges, Devices & Scan Logs
                Route::get('/locations', [PayrollDeviceAndLocationController::class, 'locationsIndex'])->name('locations.index');
                Route::post('/locations', [PayrollDeviceAndLocationController::class, 'locationsStore'])->name('locations.store');
                Route::post('/locations/{locationId}/submit', [PayrollDeviceAndLocationController::class, 'locationsSubmit'])->name('locations.submit');
                Route::post('/locations/{locationId}/approve', [PayrollDeviceAndLocationController::class, 'locationsApprove'])->name('locations.approve');
                Route::post('/locations/{locationId}/reject', [PayrollDeviceAndLocationController::class, 'locationsReject'])->name('locations.reject');
                Route::post('/locations/{locationId}/deactivate', [PayrollDeviceAndLocationController::class, 'locationsDeactivate'])->name('locations.deactivate');

                Route::get('/shifts', [PayrollDeviceAndLocationController::class, 'shiftsIndex'])->name('shifts.index');
                Route::post('/shifts', [PayrollDeviceAndLocationController::class, 'shiftsStore'])->name('shifts.store');

                Route::get('/badges', [PayrollDeviceAndLocationController::class, 'badgesIndex'])->name('badges.index');
                Route::post('/badges/issue', [PayrollDeviceAndLocationController::class, 'badgesIssue'])->name('badges.issue');
                Route::post('/badges/{badgeId}/revoke', [PayrollDeviceAndLocationController::class, 'badgesRevoke'])->name('badges.revoke');
                Route::get('/badges/{badgeId}/card-pdf', [PayrollDeviceAndLocationController::class, 'badgesCardPdf'])
                    ->middleware('throttle:report-export')
                    ->name('badges.card-pdf');

                Route::get('/devices', [PayrollDeviceAndLocationController::class, 'devicesIndex'])->name('devices.index');
                Route::post('/devices', [PayrollDeviceAndLocationController::class, 'devicesStore'])->name('devices.store');
                Route::post('/devices/{deviceId}/approve', [PayrollDeviceAndLocationController::class, 'devicesApprove'])->name('devices.approve');
                Route::post('/devices/{deviceId}/reject', [PayrollDeviceAndLocationController::class, 'devicesReject'])->name('devices.reject');
                Route::post('/devices/{deviceId}/revoke', [PayrollDeviceAndLocationController::class, 'devicesRevoke'])->name('devices.revoke');

                Route::get('/scan-events', [PayrollDeviceAndLocationController::class, 'scanEventsIndex'])->name('scan-events.index');
                Route::get('/scan-events/{eventId}/snapshot', [PayrollDeviceAndLocationController::class, 'scanEventSnapshot'])->name('scan-events.snapshot');
            });

            // Phase 19: Authenticated Personal Scan History (Privacy Mode)
            Route::prefix('pwa-attendance')->name('pwa-attendance.')->group(function () {
                Route::get('/my-history', [PwaAttendanceController::class, 'myHistory'])->name('my-history');
            });

            // Phase 5: Bank Ingestion & Statement Import Engine
            Route::post('/bank-imports', [BankImportController::class, 'store'])
                ->middleware('throttle:bank-import')
                ->name('bank-imports.store');
            Route::get('/bank-imports', [BankImportController::class, 'index'])->name('bank-imports.index');
            Route::get('/bank-imports/{id}', [BankImportController::class, 'show'])->name('bank-imports.show');
            Route::get('/bank-imports/{id}/raw-sources', [BankImportController::class, 'rawSources'])->name('bank-imports.raw-sources');
            Route::get('/bank-imports/{id}/exceptions', [BankImportController::class, 'exceptions'])->name('bank-imports.exceptions');

            // Phase 5: Normalized Bank Transactions & Phase 20.7 1-to-N Splits
            Route::get('/bank-transactions', [BankTransactionController::class, 'index'])->name('bank-transactions.index');
            Route::get('/bank-transactions/{id}', [BankTransactionController::class, 'show'])->name('bank-transactions.show');
            Route::get('/bank-transactions/{id}/splits', [BankTransactionController::class, 'splits'])->name('bank-transactions.splits.index');
            Route::post('/bank-transactions/{id}/splits', [BankTransactionController::class, 'createSplits'])->name('bank-transactions.splits.store');
            Route::post('/bank-transactions/{id}/splits/approve-post', [BankTransactionController::class, 'approveSplits'])->name('bank-transactions.splits.approve-post');
            Route::delete('/bank-transactions/{id}/splits', [BankTransactionController::class, 'cancelSplits'])->name('bank-transactions.splits.cancel');

            // Phase 10: Bank Reconciliation & Statement-to-Ledger Control (P10.6)
            Route::get('/reconciliations', [ReconciliationController::class, 'index'])->name('reconciliations.index');
            Route::post('/reconciliations', [ReconciliationController::class, 'store'])->name('reconciliations.store');
            Route::get('/reconciliations/{id}', [ReconciliationController::class, 'show'])->name('reconciliations.show');
            Route::post('/reconciliations/{id}/refresh-balances', [ReconciliationController::class, 'refreshBalances'])->name('reconciliations.refresh-balances');
            Route::post('/reconciliations/{id}/auto-match', [ReconciliationController::class, 'autoMatch'])->name('reconciliations.auto-match');
            Route::get('/reconciliations/{id}/unmatched', [ReconciliationController::class, 'unmatched'])->name('reconciliations.unmatched');
            Route::post('/reconciliations/{id}/items/manual-match', [ReconciliationController::class, 'manualMatch'])->name('reconciliations.items.manual-match');
            Route::post('/reconciliations/{id}/items/aggregate-match', [ReconciliationController::class, 'aggregateMatch'])->name('reconciliations.items.aggregate-match');
            Route::post('/reconciliations/{id}/items/groups/{groupId}/confirm', [ReconciliationController::class, 'confirmGroup'])->name('reconciliations.items.groups.confirm');
            Route::post('/reconciliations/{id}/items/{itemId}/confirm', [ReconciliationController::class, 'confirmItem'])->name('reconciliations.items.confirm');
            Route::post('/reconciliations/{id}/items/{itemId}/approve-manual', [ReconciliationController::class, 'approveManualMatch'])->name('reconciliations.items.approve-manual');
            Route::post('/reconciliations/{id}/items/{itemId}/reject-manual', [ReconciliationController::class, 'rejectManualMatch'])->name('reconciliations.items.reject-manual');
            Route::delete('/reconciliations/{id}/items/{itemId}', [ReconciliationController::class, 'unmatchItem'])->name('reconciliations.items.unmatch');
            Route::post('/reconciliations/{id}/exceptions', [ReconciliationController::class, 'storeException'])->name('reconciliations.exceptions.store');
            Route::post('/reconciliations/{id}/exceptions/{itemId}/approve', [ReconciliationController::class, 'approveException'])->name('reconciliations.exceptions.approve');
            Route::post('/reconciliations/{id}/exceptions/{itemId}/reject', [ReconciliationController::class, 'rejectException'])->name('reconciliations.exceptions.reject');
            Route::post('/reconciliations/{id}/exceptions/{itemId}/post-adjustment', [ReconciliationController::class, 'postAdjustment'])->name('reconciliations.exceptions.post-adjustment');
            Route::post('/reconciliations/{id}/submit', [ReconciliationController::class, 'submit'])->name('reconciliations.submit');
            Route::post('/reconciliations/{id}/approve', [ReconciliationController::class, 'approve'])->name('reconciliations.approve');
            Route::post('/reconciliations/{id}/reject', [ReconciliationController::class, 'reject'])->name('reconciliations.reject');
            Route::post('/reconciliations/{id}/reopen', [ReconciliationController::class, 'reopen'])->name('reconciliations.reopen');
            Route::post('/reconciliations/{id}/cancel', [ReconciliationController::class, 'cancel'])->name('reconciliations.cancel');
            Route::get('/reconciliations/{id}/report', [ReconciliationController::class, 'report'])->name('reconciliations.report');

            // Phase 6: Classification Rules Engine
            Route::post('/classification-rules/reorder', [ClassificationRuleController::class, 'reorder'])->name('classification-rules.reorder');
            Route::apiResource('classification-rules', ClassificationRuleController::class);

            // Phase 6: Transaction Classification Pipeline & Review Queue
            Route::post('/transactions/classify-batch', [TransactionClassificationController::class, 'classifyBatch'])
                ->middleware('throttle:batch-mutation')
                ->name('transactions.classify-batch');
            Route::post('/transactions/{id}/classify', [TransactionClassificationController::class, 'classifySingle'])->name('transactions.classify');
            Route::get('/transactions/unclassified', [TransactionClassificationController::class, 'getUnclassified'])->name('transactions.unclassified');
            Route::get('/transactions/suggestions', [TransactionClassificationController::class, 'getSuggestions'])->name('transactions.suggestions');
            Route::post('/transactions/suggestions/{id}/apply', [TransactionClassificationController::class, 'applySuggestion'])->name('transactions.apply-suggestion');
            Route::post('/transactions/suggestions/{id}/reject', [TransactionClassificationController::class, 'rejectSuggestion'])->name('transactions.reject-suggestion');
            Route::post('/transactions/{id}/manual-classify', [TransactionClassificationController::class, 'manualClassify'])->name('transactions.manual-classify');

            // Phase 6: Business Transactions
            Route::get('/business-transactions', [BusinessTransactionController::class, 'index'])->name('business-transactions.index');

            // Phase 7: Business Transaction Posting Workflow (Human Approval Path & Auto-Post Engine)
            Route::get('/business-transactions/pending-posting', [BusinessTransactionPostingController::class, 'pendingPosting'])->name('business-transactions.pending-posting');
            Route::get('/business-transactions/posting-exceptions', [BusinessTransactionPostingController::class, 'postingExceptions'])->name('business-transactions.posting-exceptions');
            Route::get('/business-transactions/transfer-queue', [BusinessTransactionPostingController::class, 'transferReviewQueue'])->name('business-transactions.transfer-queue');
            Route::get('/business-transactions/unapplied-cash-queue', [BusinessTransactionPostingController::class, 'unappliedCashQueue'])->name('business-transactions.unapplied-cash-queue');
            Route::post('/business-transactions/auto-post-batch', [BusinessTransactionPostingController::class, 'autoPostBatch'])
                ->middleware('throttle:batch-mutation')
                ->name('business-transactions.auto-post-batch');
            Route::post('/business-transactions/detect-transfer-pairs', [BusinessTransactionPostingController::class, 'detectTransferPairs'])->name('business-transactions.detect-transfer-pairs');
            Route::get('/business-transactions/{id}', [BusinessTransactionController::class, 'show'])->name('business-transactions.show');
            Route::post('/business-transactions/{id}/approve-and-post', [BusinessTransactionPostingController::class, 'approveAndPost'])->name('business-transactions.approve-and-post');
            Route::post('/business-transactions/{id}/reject', [BusinessTransactionPostingController::class, 'reject'])->name('business-transactions.reject');
            Route::post('/business-transactions/{id}/reverse', [BusinessTransactionPostingController::class, 'reverse'])->name('business-transactions.reverse');
            Route::post('/business-transactions/{id}/pair-transfer', [BusinessTransactionPostingController::class, 'pairTransfer'])->name('business-transactions.pair-transfer');
            Route::post('/business-transactions/{id}/unpair-transfer', [BusinessTransactionPostingController::class, 'unpairTransfer'])->name('business-transactions.unpair-transfer');
            Route::post('/business-transactions/{id}/resolve-unapplied-cash', [BusinessTransactionPostingController::class, 'resolveUnappliedCash'])->name('business-transactions.resolve-unapplied-cash');
        });
    });
});
