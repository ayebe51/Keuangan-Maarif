<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class CrossTenantPaymentAllocationException extends RuntimeException
{
    public function __construct(string $message = 'Alokasi pembayaran lintas organisasi dilarang keras.')
    {
        parent::__construct($message);
    }
}
