<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class EnrollmentSelfApprovalException extends RuntimeException
{
    public function __construct(string $message = 'Pembuat draf data siswa tidak boleh menyetujui datanya sendiri (Maker-Checker DEC-002).')
    {
        parent::__construct($message);
    }
}
