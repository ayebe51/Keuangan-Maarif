<?php

namespace App\Domain\Reconciliation\Exceptions;

use RuntimeException;

class AlreadyReconciledTransactionException extends RuntimeException
{
    public function __construct(
        public readonly string $sourceType,
        public readonly int $sourceId,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "Sumber {$sourceType} #{$sourceId} sudah tercocokkan pada item rekonsiliasi aktif."
        );
    }
}
