<?php

namespace App\Domain\Fund\Exceptions;

use Exception;

class ExcessiveFundReturnException extends Exception
{
    public function __construct(
        public readonly string $realizationNumber,
        public readonly string $attemptedAmount,
        public readonly string $returnableAmount,
        string $message = ''
    ) {
        parent::__construct(
            $message ?: "Pengembalian dana sebesar Rp {$attemptedAmount} melebihi batas pengembalian yang sah untuk realisasi {$realizationNumber} (maksimal Rp {$returnableAmount})."
        );
    }
}
