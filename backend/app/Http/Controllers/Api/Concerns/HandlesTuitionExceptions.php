<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Domain\Accounting\Exceptions\ClosedFiscalPeriodException;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Receivable\Exceptions\AcademicYearClosedException;
use App\Domain\Receivable\Exceptions\ClosedPeriodPaymentAllocationException;
use App\Domain\Receivable\Exceptions\CrossTenantPaymentAllocationException;
use App\Domain\Receivable\Exceptions\DuplicateSchoolIdentityException;
use App\Domain\Receivable\Exceptions\DuplicateTuitionBillingException;
use App\Domain\Receivable\Exceptions\EnrollmentSelfApprovalException;
use App\Domain\Receivable\Exceptions\ImmutableEnrollmentException;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\InsufficientOutstandingAmountException;
use App\Domain\Receivable\Exceptions\InsufficientReceiptBalanceException;
use App\Domain\Receivable\Exceptions\InvalidCreditBalanceUsageException;
use App\Domain\Receivable\Exceptions\InvalidTuitionImportException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\PaymentAlreadyAllocatedException;
use App\Domain\Receivable\Exceptions\PaymentAmountMismatchException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Exceptions\PaymentReceiptSelfApprovalException;
use App\Domain\Receivable\Exceptions\SimilarSchoolExistsException;
use App\Domain\Receivable\Exceptions\TuitionBatchSelfApprovalException;
use App\Domain\Report\Exceptions\UnsupportedExportFormatException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Throwable;

trait HandlesTuitionExceptions
{
    protected function renderTuitionException(Throwable $e): JsonResponse
    {
        if ($e instanceof CrossTenantViolationException || $e instanceof CrossTenantPaymentAllocationException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'CROSS_TENANT_VIOLATION'], 403);
        }

        if ($e instanceof ModelNotFoundException || $e instanceof PaymentReceiptNotFoundException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'NOT_FOUND'], 404);
        }

        if ($e instanceof DuplicateTuitionBillingException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'DUPLICATE_TUITION_BILLING'], 409);
        }

        if ($e instanceof SimilarSchoolExistsException) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => 'SIMILAR_SCHOOL_EXISTS',
                'requires_duplicate_confirmation' => true,
                'similar_schools' => $e->similarSchools,
            ], 422);
        }

        if ($e instanceof DuplicateSchoolIdentityException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'DUPLICATE_SCHOOL_IDENTITY'], 422);
        }

        if ($e instanceof AcademicYearClosedException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'ACADEMIC_YEAR_CLOSED'], 422);
        }

        if ($e instanceof EnrollmentSelfApprovalException
            || $e instanceof TuitionBatchSelfApprovalException
            || $e instanceof PaymentReceiptSelfApprovalException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'MAKER_CHECKER_SELF_APPROVAL'], 422);
        }

        if ($e instanceof ImmutableEnrollmentException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'IMMUTABLE_ENROLLMENT'], 422);
        }

        if ($e instanceof InvalidTuitionImportException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'INVALID_TUITION_IMPORT'], 422);
        }

        if ($e instanceof ClosedFiscalPeriodException
            || $e instanceof ClosedPeriodPaymentAllocationException
            || $e instanceof InactiveActorException
            || $e instanceof InsufficientOutstandingAmountException
            || $e instanceof InsufficientReceiptBalanceException
            || $e instanceof InvalidCreditBalanceUsageException
            || $e instanceof InvoiceNotEligibleForPaymentException
            || $e instanceof PaymentAlreadyAllocatedException
            || $e instanceof PaymentAmountMismatchException
            || $e instanceof UnsupportedExportFormatException
            || $e instanceof InvalidArgumentException) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'VALIDATION_OR_DOMAIN_ERROR'], 422);
        }

        throw $e;
    }
}
