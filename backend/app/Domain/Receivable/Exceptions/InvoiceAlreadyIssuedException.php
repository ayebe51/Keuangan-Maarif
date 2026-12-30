<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvoiceAlreadyIssuedException extends RuntimeException
{
    public function __construct(string $message = 'Invoice telah berstatus ISSUED dan tidak dapat diterbitkan ulang.')
    {
        parent::__construct($message);
    }
}
