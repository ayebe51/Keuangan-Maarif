<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvoiceNotEligibleForPaymentException extends RuntimeException
{
    public function __construct(string $invoiceNumber, string $reason)
    {
        parent::__construct("Tagihan {$invoiceNumber} tidak memenuhi syarat untuk alokasi pembayaran: {$reason}");
    }
}
