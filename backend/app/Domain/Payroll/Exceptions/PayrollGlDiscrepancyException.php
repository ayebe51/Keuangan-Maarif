<?php

namespace App\Domain\Payroll\Exceptions;

use RuntimeException;

class PayrollGlDiscrepancyException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly array $reconciliationReport = []
    ) {
        parent::__construct($message);
    }
}
