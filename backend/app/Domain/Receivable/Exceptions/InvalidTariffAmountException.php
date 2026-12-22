<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvalidTariffAmountException extends RuntimeException
{
    public function __construct(string $message = 'Nominal tarif tidak valid. Nominal harus lebih besar atau sama dengan 0.00.')
    {
        parent::__construct($message);
    }
}
