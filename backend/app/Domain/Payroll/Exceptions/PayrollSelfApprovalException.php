<?php

namespace App\Domain\Payroll\Exceptions;

use RuntimeException;

class PayrollSelfApprovalException extends RuntimeException
{
    public function __construct(string $message = 'Pembuat draf honor/absensi tidak boleh menyetujui pengajuannya sendiri (Maker-Checker DEC-002).')
    {
        parent::__construct($message);
    }
}
