<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class WaiverSelfApprovalException extends RuntimeException
{
    public function __construct(int $userId)
    {
        parent::__construct(
            "Prinsip Segregation of Duties (Maker-Checker): Pengguna #{$userId} yang mengusulkan pembebasan piutang dilarang menyetujui atau menolak usulannya sendiri."
        );
    }
}
