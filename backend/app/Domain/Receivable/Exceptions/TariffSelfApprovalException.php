<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class TariffSelfApprovalException extends RuntimeException
{
    public function __construct(string $message = 'Prinsip Maker-Checker dilanggar: Pembuat draf tarif tidak boleh menyetujui tarif yang dibuatnya sendiri.')
    {
        parent::__construct($message);
    }
}
