<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Exceptions;

use InvalidArgumentException;

/**
 * Domain exception for invalid BankTransaction-to-PaymentReceipt linking attempts (DEC-P214R-01..03).
 * Extends InvalidArgumentException for full backward compatibility while providing a structured error code.
 */
class InvalidBankTransactionLinkException extends InvalidArgumentException
{
    public const CODE_INVALID_DIRECTION = 'BANK_LINK_INVALID_DIRECTION';

    public const CODE_INVALID_BANK_TX_STATUS = 'BANK_LINK_INVALID_BANK_TRANSACTION_STATUS';

    public const CODE_INVALID_PAYMENT_METHOD = 'BANK_LINK_INVALID_PAYMENT_METHOD';

    public const CODE_INVALID_RECEIPT_STATE = 'BANK_LINK_INVALID_RECEIPT_STATE';

    public const CODE_ALREADY_LINKED = 'BANK_LINK_RECEIPT_ALREADY_LINKED';

    public const CODE_ALREADY_ALLOCATED = 'BANK_LINK_RECEIPT_ALREADY_ALLOCATED';

    public const CODE_MISSING_COUNTERPARTY = 'BANK_LINK_MISSING_COUNTERPARTY';

    public const CODE_COUNTERPARTY_MISMATCH = 'BANK_LINK_COUNTERPARTY_MISMATCH';

    public const CODE_BANK_ACCOUNT_MISMATCH = 'BANK_LINK_BANK_ACCOUNT_MISMATCH';

    public const CODE_AMOUNT_MISMATCH = 'BANK_LINK_AMOUNT_MISMATCH';

    public const CODE_INVALID_AMOUNT = 'BANK_LINK_INVALID_AMOUNT';

    public function __construct(
        public readonly string $errorCode,
        string $message
    ) {
        parent::__construct($message);
    }
}
