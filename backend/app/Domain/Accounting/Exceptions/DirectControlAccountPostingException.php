<?php

namespace App\Domain\Accounting\Exceptions;

use RuntimeException;

class DirectControlAccountPostingException extends RuntimeException
{
    public function __construct(
        public readonly int $accountId,
        public readonly string $accountCode,
        public readonly string $requiredModule,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "Posting jurnal manual langsung ke akun kontrol '{$accountCode}' diblokir. Gunakan workflow subledger resmi ({$requiredModule}) agar GL dan subledger tetap sinkron."
        );
    }
}
