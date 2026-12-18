<?php

namespace App\Domain\Receivable\Exceptions;

use DomainException;

class DuplicateBillingTypeCodeException extends DomainException
{
    public function __construct(string $code, int $organizationId)
    {
        parent::__construct("Kode jenis tagihan '{$code}' sudah terdaftar pada organisasi #{$organizationId}.");
    }
}
