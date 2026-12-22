<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvalidTariffEffectiveRangeException extends RuntimeException
{
    public function __construct(string $message = 'Rentang tanggal berlaku tidak valid: effective_to tidak boleh lebih awal dari effective_from.')
    {
        parent::__construct($message);
    }
}
