<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class WaiverNotFoundException extends RuntimeException
{
    public function __construct(int $waiverId)
    {
        parent::__construct("Usulan pembebasan piutang (Waiver) #{$waiverId} tidak ditemukan.");
    }
}
