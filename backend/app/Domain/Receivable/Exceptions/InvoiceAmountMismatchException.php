<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvoiceAmountMismatchException extends RuntimeException
{
    public function __construct(string $message = 'Inkonsistensi nilai nominal: total rincian item tidak sesuai dengan total tagihan invoice.')
    {
        parent::__construct($message);
    }
}
