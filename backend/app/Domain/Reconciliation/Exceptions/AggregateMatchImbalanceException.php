<?php

namespace App\Domain\Reconciliation\Exceptions;

use RuntimeException;

class AggregateMatchImbalanceException extends RuntimeException
{
    public function __construct(
        public readonly string $bankTotal,
        public readonly string $ledgerTotal,
        string $message = ''
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : "Aggregate match L3 tidak seimbang: total sisi bank Rp {$bankTotal} berbeda dengan total sisi buku Rp {$ledgerTotal}."
        );
    }
}
