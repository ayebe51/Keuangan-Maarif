<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\PaymentMethod;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\DuplicatePaymentSourceException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PaymentReceiptService
{
    public function __construct(
        protected PaymentReceiptNumberGenerator $numberGenerator,
        protected ReceivableSubjectValidator $subjectValidator
    ) {}

    /**
     * Registers a PaymentReceipt originating from an ingested BankTransaction (Phase 5).
     */
    public function registerFromBankTransaction(int $bankTransactionId, User $actor, array $extraData = []): PaymentReceipt
    {
        return DB::transaction(function () use ($bankTransactionId, $actor, $extraData) {
            $bankTx = BankTransaction::withoutGlobalScopes()
                ->where('id', $bankTransactionId)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $bankTx->organization_id;

            if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                throw new CrossTenantViolationException(
                    "BankTransaction #{$bankTx->id} belongs to organization {$orgId}, not active tenant ".TenantContext::getTenantId()
                );
            }

            if (! $bankTx->isCashIn()) {
                throw new InvalidArgumentException(
                    'Hanya transaksi uang masuk (Credit/Cash-In) yang dapat dicatat sebagai bukti penerimaan pembayaran.'
                );
            }

            // Check duplicate payment receipt from same bank transaction
            $existing = PaymentReceipt::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('bank_transaction_id', $bankTx->id)
                ->first();

            if ($existing) {
                throw new DuplicatePaymentSourceException('BankTransaction', $bankTx->id);
            }

            $date = Carbon::parse($bankTx->transaction_date);
            $receiptNumber = $this->numberGenerator->generate($orgId, $date);
            $amount = Money::of($bankTx->amount)->getAmount();

            // Counterparty resolution
            $counterpartyId = $extraData['counterparty_id'] ?? $bankTx->counterparty_id;
            $counterparty = null;
            if ($counterpartyId) {
                $counterparty = Counterparty::withoutGlobalScopes()->find($counterpartyId);
                if ($counterparty) {
                    $this->subjectValidator->validate($counterparty, $orgId);
                }
            }

            $status = $counterparty ? PaymentReceiptStatus::IDENTIFIED : PaymentReceiptStatus::RECEIVED;

            $receipt = PaymentReceipt::create([
                'organization_id' => $orgId,
                'receipt_number' => $receiptNumber,
                'bank_transaction_id' => $bankTx->id,
                'business_transaction_id' => $bankTx->business_transaction_id,
                'bank_account_id' => $bankTx->bank_account_id,
                'counterparty_id' => $counterparty?->id,
                'receipt_date' => $date->format('Y-m-d'),
                'amount' => $amount,
                'unallocated_amount' => $amount,
                'currency' => 'IDR',
                'payment_method' => PaymentMethod::BANK_TRANSFER,
                'status' => $status,
                'reference_number' => $bankTx->reference_number ?? $extraData['reference_number'] ?? null,
                'payer_name' => $bankTx->raw_counterparty_name ?? $extraData['payer_name'] ?? null,
                'payer_account' => $extraData['payer_account'] ?? null,
                'description' => $bankTx->description ?? $extraData['description'] ?? "Penerimaan pembayaran via Bank #{$bankTx->id}",
                'metadata' => [
                    'source' => 'bank_transaction',
                    'bank_transaction_id' => $bankTx->id,
                    'raw_counterparty_name' => $bankTx->raw_counterparty_name,
                ],
                'created_by' => $actor->id,
            ]);

            AuditService::log(
                action: 'PAYMENT_RECEIPT_REGISTERED',
                modelType: PaymentReceipt::class,
                modelId: $receipt->id,
                newValues: $receipt->toArray(),
                notes: "Bukti penerimaan {$receipt->receipt_number} dibuat dari BankTransaction #{$bankTx->id} nominal Rp {$amount}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $receipt;
        });
    }

    /**
     * Registers a manual PaymentReceipt (e.g. cash, direct check, or external payment).
     */
    public function registerManual(RegisterPaymentReceiptDTO $dto, User $actor): PaymentReceipt
    {
        return DB::transaction(function () use ($dto, $actor) {
            $orgId = $dto->organizationId;

            if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                throw new CrossTenantViolationException(
                    "Organization ID {$orgId} does not match active tenant ".TenantContext::getTenantId()
                );
            }

            // Validate Bank Account
            $bankAccount = BankAccount::withoutGlobalScopes()->find($dto->bankAccountId);
            if (! $bankAccount || (int) $bankAccount->organization_id !== $orgId) {
                throw new InvalidArgumentException("Rekening bank #{$dto->bankAccountId} tidak valid untuk organisasi ini.");
            }

            // Check duplicate bank_transaction_id if provided
            if ($dto->bankTransactionId) {
                $existing = PaymentReceipt::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('bank_transaction_id', $dto->bankTransactionId)
                    ->first();
                if ($existing) {
                    throw new DuplicatePaymentSourceException('BankTransaction', $dto->bankTransactionId);
                }
            }

            // Validate Counterparty if provided
            $counterparty = null;
            if ($dto->counterpartyId) {
                $counterparty = Counterparty::withoutGlobalScopes()->find($dto->counterpartyId);
                if (! $counterparty) {
                    throw new InvalidArgumentException("Lembaga / Counterparty #{$dto->counterpartyId} tidak ditemukan.");
                }
                $this->subjectValidator->validate($counterparty, $orgId);
            }

            $date = Carbon::parse($dto->receiptDate);
            $receiptNumber = $this->numberGenerator->generate($orgId, $date);
            $amount = Money::of($dto->amount)->getAmount();

            $status = $counterparty ? PaymentReceiptStatus::IDENTIFIED : PaymentReceiptStatus::RECEIVED;
            $method = PaymentMethod::tryFrom($dto->paymentMethod) ?? PaymentMethod::BANK_TRANSFER;

            $receipt = PaymentReceipt::create([
                'organization_id' => $orgId,
                'receipt_number' => $receiptNumber,
                'bank_transaction_id' => $dto->bankTransactionId,
                'business_transaction_id' => $dto->businessTransactionId,
                'bank_account_id' => $dto->bankAccountId,
                'counterparty_id' => $counterparty?->id,
                'receipt_date' => $date->format('Y-m-d'),
                'amount' => $amount,
                'unallocated_amount' => $amount,
                'currency' => 'IDR',
                'payment_method' => $method,
                'status' => $status,
                'reference_number' => $dto->referenceNumber,
                'payer_name' => $dto->payerName,
                'payer_account' => $dto->payerAccount,
                'description' => $dto->description ?? "Penerimaan pembayaran manual {$receiptNumber}",
                'metadata' => $dto->metadata,
                'created_by' => $actor->id,
            ]);

            AuditService::log(
                action: 'PAYMENT_RECEIPT_REGISTERED_MANUAL',
                modelType: PaymentReceipt::class,
                modelId: $receipt->id,
                newValues: $receipt->toArray(),
                notes: "Bukti penerimaan manual {$receipt->receipt_number} dicatat nominal Rp {$amount}",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $receipt;
        });
    }

    /**
     * Marks a PaymentReceipt as requiring review (e.g. ambiguous matching or amount mismatch).
     */
    public function markRequiresReview(PaymentReceipt $receipt, string $reason, User $actor): PaymentReceipt
    {
        return DB::transaction(function () use ($receipt, $reason, $actor) {
            $locked = PaymentReceipt::withoutGlobalScopes()
                ->where('id', $receipt->id)
                ->lockForUpdate()
                ->firstOrFail();

            $before = $locked->toArray();
            $locked->status = PaymentReceiptStatus::REQUIRES_REVIEW;
            $locked->review_reason = $reason;
            $locked->save();

            AuditService::log(
                action: 'PAYMENT_RECEIPT_REQUIRES_REVIEW',
                modelType: PaymentReceipt::class,
                modelId: $locked->id,
                oldValues: $before,
                newValues: $locked->toArray(),
                notes: "Bukti penerimaan {$locked->receipt_number} dialihkan ke antrean review: {$reason}",
                userId: $actor->id,
                organizationId: $locked->organization_id
            );

            return $locked;
        });
    }

    /**
     * Gets a single payment receipt by ID.
     */
    public function getReceipt(int $id, int $organizationId): PaymentReceipt
    {
        $receipt = PaymentReceipt::withoutGlobalScopes()
            ->with(['bankAccount', 'counterparty', 'bankTransaction', 'allocations.receivable', 'creator'])
            ->where('organization_id', $organizationId)
            ->where('id', $id)
            ->first();

        if (! $receipt) {
            throw new PaymentReceiptNotFoundException($id);
        }

        return $receipt;
    }

    /**
     * Lists payment receipts with filtering and pagination.
     */
    public function list(array $filters): LengthAwarePaginator
    {
        $query = PaymentReceipt::withoutGlobalScopes()
            ->with(['bankAccount', 'counterparty', 'creator']);

        if (! empty($filters['organization_id'])) {
            $query->where('organization_id', (int) $filters['organization_id']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['counterparty_id'])) {
            $query->where('counterparty_id', (int) $filters['counterparty_id']);
        }

        if (! empty($filters['bank_account_id'])) {
            $query->where('bank_account_id', (int) $filters['bank_account_id']);
        }

        if (! empty($filters['start_date'])) {
            $query->where('receipt_date', '>=', $filters['start_date']);
        }

        if (! empty($filters['end_date'])) {
            $query->where('receipt_date', '<=', $filters['end_date']);
        }

        $perPage = (int) ($filters['per_page'] ?? 15);

        return $query->orderByDesc('receipt_date')->orderByDesc('id')->paginate($perPage);
    }

    /**
     * Retrieves the Payment Receipt Review Queue (receipts requiring manual intervention).
     */
    public function getReviewQueue(int $organizationId): Collection
    {
        return PaymentReceipt::withoutGlobalScopes()
            ->with(['bankAccount', 'counterparty', 'bankTransaction'])
            ->where('organization_id', $organizationId)
            ->where('status', PaymentReceiptStatus::REQUIRES_REVIEW)
            ->orderBy('receipt_date')
            ->orderBy('id')
            ->get();
    }
}
