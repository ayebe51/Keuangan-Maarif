<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class DuplicateInvoiceNumberException extends RuntimeException
{
    public function __construct(string $invoiceNumber, int $organizationId)
    {
        parent::__construct("Nomor invoice '{$invoiceNumber}' telah terdaftar pada organisasi #{$organizationId}. Duplikasi nomor tidak diizinkan.");
    }
}
