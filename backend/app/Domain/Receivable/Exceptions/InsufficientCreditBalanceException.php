<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class InsufficientCreditBalanceException extends RuntimeException
{
    public function __construct(string $requestedAmount, string $availableAmount, string $creditNumber = '')
    {
        $prefix = $creditNumber ? "Saldo kredit {$creditNumber}: " : '';
        parent::__construct(
            "{$prefix}Nominal penggunaan kredit yang diminta (Rp {$requestedAmount}) melebihi saldo kredit tersedia (Rp {$availableAmount})."
        );
    }
}
