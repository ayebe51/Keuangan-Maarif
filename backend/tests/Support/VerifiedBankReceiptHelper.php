<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Services\PaymentReceiptService;
use App\Models\User;

/**
 * Test-only helper for creating a verified Cash-In BankTransaction + PaymentReceipt
 * compliant with DEC-P214-02 (bank_transfer must be backed by a verified Cash-In BankTransaction).
 */
final class VerifiedBankReceiptHelper
{
    private static int $sequence = 0;

    public static function createVerifiedBankTx(
        int $organizationId,
        int $bankAccountId,
        string $amount,
        string $transactionDate,
        ?int $counterpartyId = null,
        ?string $description = null,
        ?string $payerName = null,
        ?string $referenceNumber = null,
    ): BankTransaction {
        self::$sequence++;
        $fingerprint = 'test-bt-'.self::$sequence.'-'.bin2hex(random_bytes(8));

        return BankTransaction::create([
            'organization_id' => $organizationId,
            'bank_account_id' => $bankAccountId,
            'transaction_date' => $transactionDate,
            'value_date' => $transactionDate,
            'direction' => BankTransactionDirection::IN,
            'amount' => $amount,
            'fingerprint' => $fingerprint,
            'status' => BankTransactionStatus::UNMATCHED,
            'description' => $description ?? "Verified Bank Transfer Rp {$amount}",
            'reference_number' => $referenceNumber,
            'raw_counterparty_name' => $payerName,
            'counterparty_id' => $counterpartyId,
        ]);
    }

    public static function registerVerifiedTransfer(
        PaymentReceiptService $receiptService,
        int $organizationId,
        int $bankAccountId,
        string $amount,
        string $receiptDate,
        User $actor,
        ?int $counterpartyId = null,
        ?string $description = null,
        ?string $payerName = null,
        ?string $referenceNumber = null,
    ): PaymentReceipt {
        $bankTx = self::createVerifiedBankTx(
            organizationId: $organizationId,
            bankAccountId: $bankAccountId,
            amount: $amount,
            transactionDate: $receiptDate,
            counterpartyId: $counterpartyId,
            description: $description,
            payerName: $payerName,
            referenceNumber: $referenceNumber,
        );

        return $receiptService->registerManual(RegisterPaymentReceiptDTO::fromArray([
            'organization_id' => $organizationId,
            'bank_account_id' => $bankAccountId,
            'bank_transaction_id' => $bankTx->id,
            'receipt_date' => $receiptDate,
            'amount' => $amount,
            'counterparty_id' => $counterpartyId,
            'payment_method' => 'bank_transfer',
            'reference_number' => $referenceNumber,
            'payer_name' => $payerName,
            'description' => $description,
        ]), $actor);
    }
}
