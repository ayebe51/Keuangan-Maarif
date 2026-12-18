<?php

namespace App\Domain\Receivable\Exceptions;

use DomainException;

class InvalidReceivableSubjectException extends DomainException
{
    public function __construct(string $message = 'Subjek tagihan tidak valid. Subjek tagihan wajib bertipe sekolah/lembaga binaan (ROLE_SCHOOL).')
    {
        parent::__construct($message);
    }
}
