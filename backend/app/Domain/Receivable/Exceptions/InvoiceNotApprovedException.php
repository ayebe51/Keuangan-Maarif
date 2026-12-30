<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvoiceNotApprovedException extends RuntimeException
{
    public function __construct(string $message = 'Invoice tidak dapat diterbitkan resmi karena belum disetujui (status bukan APPROVED).')
    {
        parent::__construct($message);
    }
}
