<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class EmptyInvoiceItemsException extends RuntimeException
{
    public function __construct(string $message = 'Invoice wajib memiliki minimal satu baris item tagihan yang sah sebelum diajukan atau disetujui.')
    {
        parent::__construct($message);
    }
}
