<?php

declare(strict_types=1);

namespace App\Domain\Bank\Exceptions;

use RuntimeException;

class BankTransactionNotFoundException extends RuntimeException
{
    public function __construct(public readonly int $bankTransactionId)
    {
        parent::__construct("Mutasi bank #{$bankTransactionId} tidak ditemukan.");
    }
}
