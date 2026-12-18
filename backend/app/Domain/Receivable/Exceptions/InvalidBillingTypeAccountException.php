<?php

namespace App\Domain\Receivable\Exceptions;

use DomainException;

class InvalidBillingTypeAccountException extends DomainException
{
    public function __construct(string $accountTypeRole, string $reason)
    {
        parent::__construct("Pemetaan akun untuk '{$accountTypeRole}' tidak valid: {$reason}");
    }
}
