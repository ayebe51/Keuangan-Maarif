<?php

namespace App\Domain\Payroll\Exceptions;

use RuntimeException;

class UnauthorizedAttendanceScanException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reasonCode = 'UNAUTHORIZED_SCAN'
    ) {
        parent::__construct($message);
    }
}
