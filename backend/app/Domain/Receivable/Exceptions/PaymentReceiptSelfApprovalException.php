<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class PaymentReceiptSelfApprovalException extends RuntimeException
{
    public function __construct(int $userId)
    {
        parent::__construct("Prinsip Segregation of Duties (Maker-Checker): Pengguna #{$userId} yang mencatat penerimaan dilarang mengalokasikan dan memposting jurnal pelunasan sendiri.");
    }
}
