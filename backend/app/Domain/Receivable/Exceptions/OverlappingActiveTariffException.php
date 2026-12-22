<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class OverlappingActiveTariffException extends RuntimeException
{
    public function __construct(string $message = 'Terdapat versi tarif aktif yang bertumpukan (overlap) pada rentang tanggal yang sama.')
    {
        parent::__construct($message);
    }
}
