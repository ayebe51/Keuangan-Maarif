<?php

namespace App\Domain\Reconciliation\Exceptions;

use RuntimeException;

class DuplicateBankReconciliationException extends RuntimeException
{
    public function __construct(
        public readonly int $bankAccountId,
        public readonly int $fiscalPeriodId,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "Sudah terdapat sesi rekonsiliasi aktif atau selesai untuk BankAccount #{$bankAccountId} pada FiscalPeriod #{$fiscalPeriodId}."
        );
    }
}
