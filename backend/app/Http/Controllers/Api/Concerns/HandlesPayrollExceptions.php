<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Payroll\Exceptions\ImmutablePayrollStateException;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollGlDiscrepancyException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Exceptions\UnauthorizedAttendanceScanException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Throwable;

trait HandlesPayrollExceptions
{
    protected function renderPayrollException(Throwable $e): JsonResponse
    {
        if ($e instanceof CrossTenantViolationException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'CROSS_TENANT_VIOLATION'], 403);
        }

        if ($e instanceof PayrollSelfApprovalException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'PAYROLL_SELF_APPROVAL_PROHIBITED'], 403);
        }

        if ($e instanceof UnauthorizedAttendanceScanException) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->reasonCode], 403);
        }

        if ($e instanceof ImmutablePayrollStateException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'IMMUTABLE_PAYROLL_STATE'], 403);
        }

        if ($e instanceof ModelNotFoundException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'NOT_FOUND'], 404);
        }

        if ($e instanceof PayrollGlDiscrepancyException) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'PAYROLL_GL_DISCREPANCY_PERIOD_CLOSE_BLOCKED',
                'reconciliation' => $e->reconciliationReport,
            ], 422);
        }

        if ($e instanceof InvalidPayrollWorkflowException
            || $e instanceof ClosedFiscalPeriodException
            || $e instanceof InvalidArgumentException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'INVALID_PAYROLL_WORKFLOW'], 422);
        }

        throw $e;
    }
}
