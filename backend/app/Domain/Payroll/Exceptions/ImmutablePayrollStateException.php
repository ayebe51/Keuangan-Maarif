<?php

namespace App\Domain\Payroll\Exceptions;

use RuntimeException;

class ImmutablePayrollStateException extends RuntimeException
{
    public function __construct(string $message = 'Rekaman absensi atau honor yang sudah disahkan/diposting bersifat immutable.')
    {
        parent::__construct($message);
    }
}
