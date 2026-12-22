<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class NoApplicableTariffException extends RuntimeException
{
    public function __construct(string $message = 'Tidak ditemukan tarif aktif yang berlaku untuk jenis tagihan dan tanggal yang diminta.')
    {
        parent::__construct($message);
    }
}
