<?php

namespace App\Domain\Reconciliation\Exceptions;

use RuntimeException;

class ReconciliationSelfApprovalException extends RuntimeException
{
    public function __construct(
        public readonly int $actorId,
        public readonly string $documentNumber,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "Pelanggaran Maker-Checker (DEC-002): aktor #{$actorId} tidak diperbolehkan menyetujui rekonsiliasi/exception '{$documentNumber}' yang dibuat atau diajukan sendiri."
        );
    }
}
