<?php

namespace App\Domain\Fund\Exceptions;

use Exception;

class FundSelfApprovalException extends Exception
{
    public function __construct(
        public readonly int $actorId,
        public readonly string $documentNumber = '',
        string $message = ''
    ) {
        parent::__construct(
            $message ?: "Pelanggaran Segregation of Duties (DEC-002): User #{$actorId} tidak diperbolehkan menyetujui atau menolak dokumen dana {$documentNumber} yang dibuatnya sendiri."
        );
    }
}
