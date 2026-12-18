<?php

namespace App\Domain\Receivable\Exceptions;

use DomainException;

class InactiveReceivableSubjectException extends DomainException
{
    public function __construct(string $message = 'Subjek tagihan tidak aktif atau telah dinonaktifkan.')
    {
        parent::__construct($message);
    }
}
