<?php

namespace App\Domain\Fund\Exceptions;

use Exception;

class ImmutableFundLedgerException extends Exception
{
    public function __construct(
        string $message = 'Tabel buku pembantu dana (fund_ledger_entries) bersifat append-only dan immutable; operasi UPDATE atau DELETE dilarang.'
    ) {
        parent::__construct($message);
    }
}
