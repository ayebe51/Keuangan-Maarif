<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class CreditBalanceNotFoundException extends RuntimeException
{
    public function __construct(int $id)
    {
        parent::__construct("Saldo kredit #{$id} tidak ditemukan.");
    }
}
