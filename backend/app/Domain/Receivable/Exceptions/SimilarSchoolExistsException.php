<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class SimilarSchoolExistsException extends RuntimeException
{
    /**
     * @param  list<array<string, mixed>>  $similarSchools
     */
    public function __construct(
        string $message,
        public readonly array $similarSchools = []
    ) {
        parent::__construct($message);
    }
}
