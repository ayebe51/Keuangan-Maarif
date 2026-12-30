<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvalidInvoiceStatusTransitionException extends RuntimeException
{
    public function __construct(string $message = 'Transisi status invoice tidak diizinkan.')
    {
        parent::__construct($message);
    }
}
