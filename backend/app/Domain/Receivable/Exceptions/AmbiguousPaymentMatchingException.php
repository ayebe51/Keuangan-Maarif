<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class AmbiguousPaymentMatchingException extends RuntimeException
{
    public function __construct(string $receiptNumber, int $candidateCount, string $reason = '')
    {
        parent::__construct("Pencocokan ambigu untuk pembayaran {$receiptNumber}: ditemukan {$candidateCount} kandidat invoice. {$reason} Transaksi dialihkan ke antrean peninjauan manual (Review Queue).");
    }
}
