<?php

namespace App\Domain\Fund\Exceptions;

use Exception;

class FundCommitmentExceededException extends Exception
{
    public function __construct(
        public readonly string $commitmentNumber,
        public readonly string $attemptedAmount,
        public readonly string $remainingAmount,
        string $message = ''
    ) {
        parent::__construct(
            $message ?: "Nominal ({$attemptedAmount}) melebihi sisa komitmen dana {$commitmentNumber} yang masih tersedia ({$remainingAmount})."
        );
    }
}
