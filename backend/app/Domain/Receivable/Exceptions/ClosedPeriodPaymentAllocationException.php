<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class ClosedPeriodPaymentAllocationException extends RuntimeException
{
    public function __construct(string $date, string $reason = '')
    {
        parent::__construct("Periode akuntansi untuk tanggal {$date} telah ditutup atau dikunci: {$reason}");
    }
}
