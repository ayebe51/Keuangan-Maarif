<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class BatchIdempotencyConflictException extends RuntimeException
{
    public function __construct(
        public readonly string $idempotencyKey,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "Idempotency-Key '{$idempotencyKey}' sudah pernah digunakan dengan parameter alokasi batch yang berbeda."
        );
    }
}
