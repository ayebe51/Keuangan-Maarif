<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class UnappliedCashAlreadyAllocatedException extends RuntimeException
{
    public function __construct(int $businessTransactionId)
    {
        parent::__construct("Transaksi Unapplied Cash #{$businessTransactionId} telah diselesaikan atau dialokasikan sebelumnya.");
    }
}
