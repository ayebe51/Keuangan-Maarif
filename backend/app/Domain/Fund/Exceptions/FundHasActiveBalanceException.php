<?php

namespace App\Domain\Fund\Exceptions;

use Exception;

class FundHasActiveBalanceException extends Exception
{
    public function __construct(
        public readonly string $fundCode,
        public readonly string $committedAmount = '0.00',
        public readonly string $availableAmount = '0.00',
        string $message = ''
    ) {
        parent::__construct(
            $message ?: "Fund '{$fundCode}' masih memiliki saldo aktif atau riwayat transaksi (committed: {$committedAmount}, available: {$availableAmount}) dan tidak dapat dihapus atau ditutup."
        );
    }
}
