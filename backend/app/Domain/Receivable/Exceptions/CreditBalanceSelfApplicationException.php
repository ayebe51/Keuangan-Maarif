<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class CreditBalanceSelfApplicationException extends RuntimeException
{
    public function __construct(int $userId)
    {
        parent::__construct(
            "Prinsip Segregation of Duties (Maker-Checker): Pengguna #{$userId} yang membentuk saldo kredit dilarang mengaplikasikan saldo kredit tersebut sendiri."
        );
    }
}
