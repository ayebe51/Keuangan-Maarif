<?php

namespace App\Domain\Payroll\Exceptions;

use RuntimeException;

class InvalidPayrollWorkflowException extends RuntimeException
{
    public function __construct(string $message)
    {
        parent::__construct($message);
    }
}
