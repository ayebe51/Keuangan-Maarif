<?php

use App\Domain\Accounting\Exceptions\AlreadyPostedException;
use App\Domain\Accounting\Exceptions\AlreadyReversedException;
use App\Domain\Accounting\Exceptions\AmbiguousTransferPairingException;
use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Accounting\Exceptions\DirectControlAccountPostingException;
use App\Domain\Accounting\Exceptions\ImmutableJournalException;
use App\Domain\Accounting\Exceptions\InvalidBankTransferContextException;
use App\Domain\Accounting\Exceptions\InvalidTransferPairingException;
use App\Domain\Accounting\Exceptions\InvalidWorkflowStateException;
use App\Domain\Accounting\Exceptions\NonPostableAccountException;
use App\Domain\Accounting\Exceptions\OpeningBalanceConfigurationException;
use App\Domain\Accounting\Exceptions\SegregationOfDutiesException;
use App\Domain\Accounting\Exceptions\UnbalancedJournalException;
use App\Domain\Accounting\Exceptions\UnpairedTransferException;
use App\Domain\Bank\Exceptions\BankTransactionNotFoundException;
use App\Domain\Bank\Exceptions\DuplicateImportException;
use App\Domain\Bank\Exceptions\InvalidBankStatementFormatException;
use App\Domain\Bank\Exceptions\UnsupportedBankFormatException;
use App\Domain\Fund\Exceptions\AllocationFullSettlementRequiredException;
use App\Domain\Fund\Exceptions\DirectFundControlAccountPostingException;
use App\Domain\Fund\Exceptions\ExcessiveFundReturnException;
use App\Domain\Fund\Exceptions\FundAccountImmutableException;
use App\Domain\Fund\Exceptions\FundCommitmentExceededException;
use App\Domain\Fund\Exceptions\FundGlDiscrepancyException;
use App\Domain\Fund\Exceptions\FundHasActiveBalanceException;
use App\Domain\Fund\Exceptions\FundSelfApprovalException;
use App\Domain\Fund\Exceptions\ImmutableFundLedgerException;
use App\Domain\Fund\Exceptions\InvalidFundControlAccountException;
use App\Domain\Fund\Exceptions\InvalidFundWorkflowStateException;
use App\Domain\Fund\Exceptions\NegativeFundBalanceException;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Payroll\Exceptions\ImmutablePayrollStateException;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollGlDiscrepancyException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Exceptions\UnauthorizedAttendanceScanException;
use App\Domain\Receivable\Exceptions\BatchIdempotencyConflictException;
use App\Domain\Reconciliation\Exceptions\AggregateMatchImbalanceException;
use App\Domain\Reconciliation\Exceptions\AlreadyReconciledTransactionException;
use App\Domain\Reconciliation\Exceptions\BankReconciliationPeriodCloseException;
use App\Domain\Reconciliation\Exceptions\DuplicateBankReconciliationException;
use App\Domain\Reconciliation\Exceptions\ImmutableReconciliationException;
use App\Domain\Reconciliation\Exceptions\InvalidReconciliationWorkflowException;
use App\Domain\Reconciliation\Exceptions\ReconciliationImbalanceException;
use App\Domain\Reconciliation\Exceptions\ReconciliationSelfApprovalException;
use App\Domain\Report\Exceptions\InvalidReportFilterException;
use App\Domain\Report\Exceptions\UnsupportedExportFormatException;
use App\Http\Middleware\AuditMiddleware;
use App\Http\Middleware\EnsurePwaDevice;
use App\Http\Middleware\RequireTenantMiddleware;
use App\Http\Middleware\ResolveTenantMiddleware;
use App\Http\Middleware\SecurityHeadersMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $trustedProxies = env('TRUSTED_PROXIES');
        if (is_string($trustedProxies) && trim($trustedProxies) !== '') {
            $trimmed = trim($trustedProxies);
            $middleware->trustProxies(
                at: $trimmed === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $trimmed))))
            );
        }

        $middleware->alias([
            'tenant.resolve' => ResolveTenantMiddleware::class,
            'tenant.require' => RequireTenantMiddleware::class,
            'pwa.device' => EnsurePwaDevice::class,
            'audit.trail' => AuditMiddleware::class,
            'security.headers' => SecurityHeadersMiddleware::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);

        $middleware->append(SecurityHeadersMiddleware::class);

        $middleware->api(append: [
            AuditMiddleware::class,
            ResolveTenantMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (CrossTenantViolationException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'CROSS_TENANT_VIOLATION',
            ], 403);
        });

        $exceptions->render(function (SegregationOfDutiesException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'SEGREGATION_OF_DUTIES_VIOLATION',
            ], 403);
        });

        $exceptions->render(function (ImmutableJournalException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'IMMUTABLE_JOURNAL_VIOLATION',
            ], 403);
        });

        $exceptions->render(function (UnbalancedJournalException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'UNBALANCED_JOURNAL',
            ], 422);
        });

        $exceptions->render(function (UnpairedTransferException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'UNPAIRED_TRANSFER',
                'business_transaction_id' => $e->businessTransactionId,
                'pairing_status' => $e->pairingStatus,
            ], 422);
        });

        $exceptions->render(function (AmbiguousTransferPairingException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'AMBIGUOUS_TRANSFER_PAIRING',
                'business_transaction_id' => $e->businessTransactionId,
                'candidate_ids' => $e->candidateIds,
            ], 422);
        });

        $exceptions->render(function (InvalidTransferPairingException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'INVALID_TRANSFER_PAIRING',
                'source_transaction_id' => $e->sourceTransactionId,
                'destination_transaction_id' => $e->destinationTransactionId,
            ], 422);
        });

        $exceptions->render(function (InvalidBankTransferContextException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'INVALID_BANK_TRANSFER_CONTEXT',
            ], 422);
        });

        $exceptions->render(function (ClosedFiscalPeriodException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'CLOSED_FISCAL_PERIOD',
            ], 422);
        });

        $exceptions->render(function (NonPostableAccountException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'NON_POSTABLE_ACCOUNT',
            ], 422);
        });

        $exceptions->render(function (AlreadyReversedException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'ALREADY_REVERSED',
            ], 422);
        });

        $exceptions->render(function (AlreadyPostedException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'ALREADY_POSTED',
            ], 422);
        });

        $exceptions->render(function (InvalidWorkflowStateException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'INVALID_WORKFLOW_STATE',
            ], 422);
        });

        $exceptions->render(function (OpeningBalanceConfigurationException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'OPENING_BALANCE_CONFIG_ERROR',
            ], 422);
        });

        $exceptions->render(function (NegativeFundBalanceException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'NEGATIVE_FUND_BALANCE',
                'fund_code' => $e->fundCode,
                'attempted_amount' => $e->attemptedAmount,
                'available_amount' => $e->availableAmount,
            ], 422);
        });

        $exceptions->render(function (FundAccountImmutableException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'FUND_ACCOUNT_IMMUTABLE',
                'fund_code' => $e->fundCode,
            ], 422);
        });

        $exceptions->render(function (FundHasActiveBalanceException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'FUND_HAS_ACTIVE_BALANCE',
                'fund_code' => $e->fundCode,
                'committed_amount' => $e->committedAmount,
                'available_amount' => $e->availableAmount,
            ], 422);
        });

        $exceptions->render(function (InvalidFundControlAccountException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'INVALID_FUND_CONTROL_ACCOUNT',
                'account_code' => $e->accountCode,
            ], 422);
        });

        $exceptions->render(function (InvalidFundWorkflowStateException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'INVALID_FUND_WORKFLOW_STATE',
            ], 422);
        });

        $exceptions->render(function (AllocationFullSettlementRequiredException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'ALLOCATION_FULL_SETTLEMENT_REQUIRED',
                'recipient_code' => $e->recipientCode,
                'invoice_number' => $e->invoiceNumber,
                'outstanding_amount' => $e->outstandingAmount,
            ], 422);
        });

        $exceptions->render(function (FundSelfApprovalException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'FUND_SELF_APPROVAL_VIOLATION',
                'actor_id' => $e->actorId,
                'document_number' => $e->documentNumber,
            ], 403);
        });

        $exceptions->render(function (FundCommitmentExceededException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'FUND_COMMITMENT_EXCEEDED',
                'commitment_number' => $e->commitmentNumber,
                'attempted_amount' => $e->attemptedAmount,
                'remaining_amount' => $e->remainingAmount,
            ], 422);
        });

        $exceptions->render(function (ExcessiveFundReturnException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'EXCESSIVE_FUND_RETURN',
                'realization_number' => $e->realizationNumber,
                'attempted_amount' => $e->attemptedAmount,
                'returnable_amount' => $e->returnableAmount,
            ], 422);
        });

        $exceptions->render(function (ImmutableFundLedgerException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'IMMUTABLE_FUND_LEDGER_VIOLATION',
            ], 403);
        });

        $exceptions->render(function (FundGlDiscrepancyException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'FUND_GL_DISCREPANCY',
                'reconciliation_report' => $e->reconciliationReport,
            ], 422);
        });

        $exceptions->render(function (DirectFundControlAccountPostingException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'DIRECT_FUND_CONTROL_ACCOUNT_POSTING_BLOCKED',
                'account_id' => $e->accountId,
                'account_code' => $e->accountCode,
            ], 422);
        });

        $exceptions->render(function (DirectControlAccountPostingException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'DIRECT_CONTROL_ACCOUNT_POSTING_BLOCKED',
                'account_id' => $e->accountId,
                'account_code' => $e->accountCode,
                'required_module' => $e->requiredModule,
            ], 422);
        });

        $exceptions->render(function (BatchIdempotencyConflictException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'IDEMPOTENCY_CONFLICT',
                'idempotency_key' => $e->idempotencyKey,
            ], 409);
        });

        $exceptions->render(function (ReconciliationImbalanceException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'RECONCILIATION_IMBALANCE',
                'reconciliation_number' => $e->reconciliationNumber,
                'unexplained_difference' => $e->unexplainedDifference,
            ], 422);
        });

        $exceptions->render(function (ReconciliationSelfApprovalException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'RECONCILIATION_SELF_APPROVAL_VIOLATION',
                'actor_id' => $e->actorId,
                'document_number' => $e->documentNumber,
            ], 403);
        });

        $exceptions->render(function (DuplicateBankReconciliationException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'DUPLICATE_BANK_RECONCILIATION',
                'bank_account_id' => $e->bankAccountId,
                'fiscal_period_id' => $e->fiscalPeriodId,
            ], 409);
        });

        $exceptions->render(function (AlreadyReconciledTransactionException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'ALREADY_RECONCILED_TRANSACTION',
                'source_type' => $e->sourceType,
                'source_id' => $e->sourceId,
            ], 422);
        });

        $exceptions->render(function (ImmutableReconciliationException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'IMMUTABLE_RECONCILIATION_VIOLATION',
                'target' => $e->target,
            ], 403);
        });

        $exceptions->render(function (InvalidReconciliationWorkflowException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'INVALID_RECONCILIATION_WORKFLOW',
            ], 422);
        });

        $exceptions->render(function (AggregateMatchImbalanceException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'AGGREGATE_MATCH_IMBALANCE',
                'bank_total' => $e->bankTotal,
                'ledger_total' => $e->ledgerTotal,
            ], 422);
        });

        $exceptions->render(function (BankReconciliationPeriodCloseException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'BANK_RECONCILIATION_PERIOD_CLOSE_BLOCKED',
                'blocking_details' => $e->blockingDetails,
            ], 422);
        });

        $exceptions->render(function (BankTransactionNotFoundException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'BANK_TRANSACTION_NOT_FOUND',
                'bank_transaction_id' => $e->bankTransactionId,
            ], 404);
        });

        $exceptions->render(function (DuplicateImportException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'DUPLICATE_IMPORT',
                'filename' => $e->filename,
                'file_hash' => $e->fileHash,
                'bank_account_id' => $e->bankAccountId,
            ], 409);
        });

        $exceptions->render(function (InvalidBankStatementFormatException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'INVALID_BANK_STATEMENT_FORMAT',
                'filename' => $e->filename,
                'details' => $e->details,
            ], 422);
        });

        $exceptions->render(function (UnsupportedBankFormatException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'UNSUPPORTED_BANK_FORMAT',
                'format' => $e->format,
            ], 415);
        });

        $exceptions->render(function (InvalidReportFilterException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'INVALID_REPORT_FILTER',
            ], 422);
        });

        $exceptions->render(function (UnsupportedExportFormatException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'UNSUPPORTED_EXPORT_FORMAT',
                'format' => $e->format,
            ], 422);
        });

        $exceptions->render(function (PayrollSelfApprovalException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'PAYROLL_SELF_APPROVAL_PROHIBITED',
            ], 403);
        });

        $exceptions->render(function (UnauthorizedAttendanceScanException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->reasonCode,
            ], 403);
        });

        $exceptions->render(function (ImmutablePayrollStateException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'IMMUTABLE_PAYROLL_STATE',
            ], 403);
        });

        $exceptions->render(function (InvalidPayrollWorkflowException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'INVALID_PAYROLL_WORKFLOW',
            ], 422);
        });

        $exceptions->render(function (PayrollGlDiscrepancyException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'PAYROLL_GL_DISCREPANCY_PERIOD_CLOSE_BLOCKED',
                'reconciliation' => $e->reconciliationReport,
            ], 422);
        });
    })->create();
