<?php

namespace App\Domain\Fund\Exceptions;

use Exception;

class FundAccountImmutableException extends Exception
{
    public function __construct(
        public readonly string $fundCode,
        string $message = ''
    ) {
        parent::__construct(
            $message ?: "Akun pengendali GL untuk Fund '{$fundCode}' tidak dapat diubah karena sudah memiliki riwayat alokasi atau jurnal."
        );
    }
}
