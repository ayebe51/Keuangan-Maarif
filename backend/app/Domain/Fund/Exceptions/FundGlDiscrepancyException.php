<?php

namespace App\Domain\Fund\Exceptions;

use RuntimeException;

class FundGlDiscrepancyException extends RuntimeException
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
