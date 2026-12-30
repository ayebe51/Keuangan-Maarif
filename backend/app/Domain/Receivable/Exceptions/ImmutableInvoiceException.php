<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class ImmutableInvoiceException extends RuntimeException
{
    public function __construct(string $message = 'Invoice yang telah berstatus ISSUED bersifat immutable dan tidak dapat diubah rinciannya.')
    {
        parent::__construct($message);
    }
}
