<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvalidTariffStatusTransitionException extends RuntimeException
{
    public function __construct(string $message = 'Transisi status tarif tidak diizinkan.')
    {
        parent::__construct($message);
    }
}
