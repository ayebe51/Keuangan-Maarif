<?php

namespace App\Domain\Fund\Exceptions;

use DomainException;

class AllocationFullSettlementRequiredException extends DomainException
{
    public function __construct(
        public readonly string $recipientCode,
        public readonly string $invoiceNumber,
        public readonly string $outstandingAmount,
        ?string $message = null
    ) {
        parent::__construct(
            $message ?? "Pencairan hak penerima internal '{$recipientCode}' tertahan oleh Full-Settlement Gate karena tagihan {$invoiceNumber} belum LUNAS (sisa Rp {$outstandingAmount})."
        );
    }
}
