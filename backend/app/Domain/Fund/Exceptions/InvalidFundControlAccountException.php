<?php

namespace App\Domain\Fund\Exceptions;

use Exception;

class InvalidFundControlAccountException extends Exception
{
    public function __construct(
        public readonly string $accountCode,
        string $message = ''
    ) {
        parent::__construct(
            $message ?: "Akun '{$accountCode}' tidak sah digunakan sebagai akun pengendali Fund."
        );
    }
}
