<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class TariffAmbiguityException extends RuntimeException
{
    public function __construct(string $message = 'Resolusi tarif ambigu: ditemukan lebih dari satu tarif aktif yang cocok pada tanggal dan kriteria yang sama.')
    {
        parent::__construct($message);
    }
}
