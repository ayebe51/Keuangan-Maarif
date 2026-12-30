<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvalidInvoiceItemQuantityException extends RuntimeException
{
    public function __construct(string $message = 'Kuantitas item tagihan harus berupa bilangan bulat positif (> 0).')
    {
        parent::__construct($message);
    }
}
