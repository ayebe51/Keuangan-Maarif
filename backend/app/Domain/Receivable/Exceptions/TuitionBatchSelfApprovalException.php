<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class TuitionBatchSelfApprovalException extends RuntimeException
{
    public function __construct(string $message = 'Pembuat batch tagihan iuran siswa tidak boleh menyetujui/menerbitkan batch miliknya sendiri (DEC-002).')
    {
        parent::__construct($message);
    }
}
