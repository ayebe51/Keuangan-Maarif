<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class TariffComponentMismatchException extends RuntimeException
{
    public function __construct(string $message = 'Jumlah total rincian komponen tarif (BCMath) harus sama persis dengan nominal tarif.')
    {
        parent::__construct($message);
    }
}
