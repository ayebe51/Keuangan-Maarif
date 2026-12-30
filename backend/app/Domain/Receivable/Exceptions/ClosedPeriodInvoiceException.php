<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class ClosedPeriodInvoiceException extends RuntimeException
{
    public function __construct(string $message = 'Tidak dapat memproses invoice pada periode fiskal yang telah ditutup atau terkunci.')
    {
        parent::__construct($message);
    }
}
