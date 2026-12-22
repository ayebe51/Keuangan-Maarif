<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class TariffNotApprovedException extends RuntimeException
{
    public function __construct(string $message = 'Tarif tidak dapat diaktifkan karena belum disetujui (status bukan APPROVED).')
    {
        parent::__construct($message);
    }
}
