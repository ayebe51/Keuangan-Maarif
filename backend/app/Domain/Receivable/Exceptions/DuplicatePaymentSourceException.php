<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class DuplicatePaymentSourceException extends RuntimeException
{
    public function __construct(string $sourceType, int $sourceId)
    {
        parent::__construct("Sumber pembayaran {$sourceType} #{$sourceId} telah digunakan dan tidak boleh diduplikasi.");
    }
}
