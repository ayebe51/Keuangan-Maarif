<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InsufficientOutstandingAmountException extends RuntimeException
{
    public function __construct(string $requestedAmount, string $outstandingAmount, string $invoiceNumber = '')
    {
        $prefix = $invoiceNumber ? "Tagihan {$invoiceNumber}: " : '';
        parent::__construct(
            "{$prefix}Nominal alokasi (Rp {$requestedAmount}) melebihi sisa piutang tagihan (Rp {$outstandingAmount}). Saldo piutang dilarang bernilai negatif."
        );
    }
}
