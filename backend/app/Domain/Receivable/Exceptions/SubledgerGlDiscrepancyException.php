<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class SubledgerGlDiscrepancyException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $reconciliationReport
     */
    public function __construct(
        string $message,
        public readonly array $reconciliationReport = []
    ) {
        parent::__construct($message);
    }
}
