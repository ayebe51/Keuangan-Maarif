<?php

namespace App\Domain\Report\Exceptions;

use RuntimeException;

class InvalidReportFilterException extends RuntimeException
{
    public function __construct(string $message)
    {
        parent::__construct($message);
    }
}
