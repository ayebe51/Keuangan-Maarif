<?php

namespace App\Domain\Reconciliation\Exceptions;

use RuntimeException;

class ImmutableReconciliationException extends RuntimeException
{
    public function __construct(
        public readonly string $target,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "Rekonsiliasi / event '{$target}' bersifat immutable dan tidak dapat dimodifikasi atau dihapus."
        );
    }
}
