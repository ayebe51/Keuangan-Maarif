<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class ImmutableEnrollmentException extends RuntimeException
{
    public function __construct(string $message = 'Data siswa yang sudah terkunci karena tagihan terbit tidak dapat diubah.')
    {
        parent::__construct($message);
    }
}
