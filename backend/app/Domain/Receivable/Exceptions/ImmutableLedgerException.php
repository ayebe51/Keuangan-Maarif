<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class ImmutableLedgerException extends RuntimeException
{
    public function __construct(string $ledgerName = 'subledger')
    {
        parent::__construct(
            "Entri {$ledgerName} bersifat append-only (immutable) dan dilarang diubah atau dihapus. Gunakan entri pembalik (reversal)."
        );
    }
}
