<?php

namespace App\Domain\Receivable\Exceptions;

use RuntimeException;

class PaymentAmountMismatchException extends RuntimeException
{
    public function __construct(string $paymentAmount, string $invoiceAmount, string $context = '')
    {
        $msg = "Nominal pembayaran (Rp {$paymentAmount}) tidak cocok dengan kewajiban tagihan (Rp {$invoiceAmount}). ".
            'Pada Subfase P8.4, hanya pelunasan pas 100% (Exact Settlement) yang diizinkan. '.
            'Pembayaran parsial / berlebih memerlukan penanganan P8.5.';
        if ($context) {
            $msg .= " Catatan: {$context}";
        }
        parent::__construct($msg);
    }
}
