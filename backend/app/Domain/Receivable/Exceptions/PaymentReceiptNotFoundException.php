<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class PaymentReceiptNotFoundException extends RuntimeException
{
    public function __construct(int $id)
    {
        parent::__construct("Bukti penerimaan pembayaran #{$id} tidak ditemukan.");
    }
}
