<?php

namespace App\Domain\Reconciliation\Exceptions;

use RuntimeException;

class BankReconciliationPeriodCloseException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $blockingDetails
     */
    public function __construct(
        string $message,
        public readonly array $blockingDetails = []
    ) {
        parent::__construct($message);
    }
}
