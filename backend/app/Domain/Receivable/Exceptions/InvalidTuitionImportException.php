<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvalidTuitionImportException extends RuntimeException
{
    public function __construct(string $message)
    {
        parent::__construct($message);
    }
}
