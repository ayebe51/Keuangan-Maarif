<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InvoiceSelfApprovalException extends RuntimeException
{
    public function __construct(string $message = 'Prinsip Maker-Checker: Pembuat draf tagihan tidak boleh menyetujui atau mengesahkan invoice miliknya sendiri.')
    {
        parent::__construct($message);
    }
}
