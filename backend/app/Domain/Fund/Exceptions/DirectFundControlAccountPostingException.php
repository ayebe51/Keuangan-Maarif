<?php

namespace App\Domain\Fund\Exceptions;

use RuntimeException;

class DirectFundControlAccountPostingException extends RuntimeException
{
    public function __construct(
        public readonly int $accountId,
        public readonly string $accountCode,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "Posting jurnal manual langsung ke akun pengendali dana '{$accountCode}' diblokir (AD-F05). Gunakan modul Alokasi, Realisasi, atau Pengembalian Dana agar GL dan Fund Subledger tetap sinkron."
        );
    }
}
