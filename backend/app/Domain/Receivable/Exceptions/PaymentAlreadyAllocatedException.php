<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class PaymentAlreadyAllocatedException extends RuntimeException
{
    public function __construct(string $receiptNumber)
    {
        parent::__construct("Bukti penerimaan pembayaran {$receiptNumber} telah dialokasikan penuh dan tidak memiliki sisa saldo.");
    }
}
