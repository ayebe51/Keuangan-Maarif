<?php

namespace App\Domain\Reconciliation\Exceptions;

use RuntimeException;

class ReconciliationImbalanceException extends RuntimeException
{
    public function __construct(
        public readonly string $reconciliationNumber,
        public readonly string $unexplainedDifference,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "Rekonsiliasi {$reconciliationNumber} tidak dapat difinalisasi: masih terdapat selisih tak terjelaskan sebesar Rp {$unexplainedDifference}."
        );
    }
}
