<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InsufficientReceiptBalanceException extends RuntimeException
{
    public function __construct(string $requestedAmount, string $availableAmount, string $receiptNumber = '')
    {
        $prefix = $receiptNumber ? "Bukti penerimaan {$receiptNumber}: " : '';
        parent::__construct(
            "{$prefix}Nominal alokasi yang diminta (Rp {$requestedAmount}) melebihi sisa saldo dana tersedia (Rp {$availableAmount})."
        );
    }
}
