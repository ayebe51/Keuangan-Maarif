<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Enums\BankTransactionStatus;
use App\Domain\Bank\Exceptions\BankTransactionNotFoundException;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\RegisterPaymentReceiptDTO;
use App\Domain\Receivable\Enums\PaymentMethod;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\DuplicatePaymentSourceException;
use App\Domain\Receivable\Exceptions\InvalidBankTransactionLinkException;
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

            $method = PaymentMethod::tryFrom($dto->paymentMethod) ?? PaymentMethod::BANK_TRANSFER;

            if ($method === PaymentMethod::CASH && $bankAccount->type !== BankAccount::TYPE_CASH) {
                throw new InvalidArgumentException(
                    "Pembayaran metode Tunai (cash) wajib menggunakan rekening kas aktif (type 'cash' / Kas Tunai 1110), bukan rekening '{$bankAccount->account_name}'."
                );
            }

            $date = Carbon::parse($dto->receiptDate);
            $amount = Money::of($dto->amount)->getAmount();
            $linkedBankTx = null;

            // Check & verify bank_transaction_id if provided
            if ($dto->bankTransactionId) {
                $linkedBankTx = BankTransaction::withoutGlobalScopes()
                    ->where('id', $dto->bankTransactionId)
                    ->lockForUpdate()
                    ->first();

                if (! $linkedBankTx || (int) $linkedBankTx->organization_id !== $orgId) {
                    throw new CrossTenantViolationException(
                        "BankTransaction #{$dto->bankTransactionId} tidak ditemukan atau bukan milik organisasi #{$orgId}."
                    );
                }

                if (! $linkedBankTx->isCashIn()) {
                    throw new InvalidArgumentException(
                        'Hanya transaksi mutasi bank masuk (Cash-In) yang dapat digunakan sebagai bukti penerimaan pembayaran.'
                    );
                }

                if ((int) $linkedBankTx->bank_account_id !== (int) $bankAccount->id) {
                    throw new InvalidArgumentException(
                        "Rekening bank pada mutasi #{$linkedBankTx->id} tidak cocok dengan rekening penerima yang dipilih."
                    );
                }

                $bankTxAmount = Money::of($linkedBankTx->amount)->getAmount();
                if (bccomp($amount, $bankTxAmount, 2) !== 0) {
                    throw new InvalidArgumentException(
                        "Nominal penerimaan (Rp {$amount}) harus persis sama dengan nominal mutasi bank (Rp {$bankTxAmount}) (DEC-P214-02)."
                    );
                }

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

            $receiptNumber = $this->numberGenerator->generate($orgId, $date);

            // DEC-P214-02: Non-cash transfer claim without verified Cash-In BankTransaction is parked in REQUIRES_REVIEW
            // and strictly blocked from invoice allocation until linked to an authoritative BankTransaction.
            $isUnverifiedTransferClaim = ($method !== PaymentMethod::CASH && $linkedBankTx === null);
            $status = $isUnverifiedTransferClaim
                ? PaymentReceiptStatus::REQUIRES_REVIEW
                : ($counterparty ? PaymentReceiptStatus::IDENTIFIED : PaymentReceiptStatus::RECEIVED);
            $reviewReason = $isUnverifiedTransferClaim
                ? 'UNVERIFIED_BANK_TRANSFER: Belum terhubung ke mutasi bank Cash-In (DEC-P214-02).'
                : null;

            $receipt = PaymentReceipt::create([
                'organization_id' => $orgId,
                'receipt_number' => $receiptNumber,
                'bank_transaction_id' => $linkedBankTx?->id,
                'business_transaction_id' => $dto->businessTransactionId ?? $linkedBankTx?->business_transaction_id,
                'bank_account_id' => $dto->bankAccountId,
                'counterparty_id' => $counterparty?->id,
                'receipt_date' => $linkedBankTx ? Carbon::parse($linkedBankTx->transaction_date)->format('Y-m-d') : $date->format('Y-m-d'),
                'amount' => $amount,
                'unallocated_amount' => $amount,
                'currency' => 'IDR',
                'payment_method' => $method,
                'status' => $status,
                'reference_number' => $dto->referenceNumber ?? $linkedBankTx?->reference_number,
                'payer_name' => $dto->payerName ?? $linkedBankTx?->raw_counterparty_name,
                'payer_account' => $dto->payerAccount,
                'description' => $dto->description ?? "Penerimaan pembayaran manual {$receiptNumber}",
                'review_reason' => $reviewReason,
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
     * Links an unallocated transfer-claim PaymentReceipt to a verified Cash-In BankTransaction
     * (DEC-P214-02, DEC-P214R-01, DEC-P214R-02, DEC-P214R-03).
     *
     * Enforces before any mutation:
     * - Tenant/organization isolation on BankTransaction, PaymentReceipt, BankAccount, and Counterparty
     * - BankTransaction must be Cash-In (direction = IN) and not EXCLUDED
     * - PaymentReceipt must be payment_method = bank_transfer, status = requires_review, unlinked, and unallocated
     * - Single-use BankTransaction (409 DuplicatePaymentSourceException if already linked to another receipt)
     * - Strict relational counterparty match (both non-null, identical counterparty_id within same organization)
     * - Exact bank_account_id match (prevents arbitrary account mutation)
     * - Exact BCMath 2-decimal amount match (zero automatic overwrite of receipt.amount or unallocated_amount)
     */
    public function linkBankTransaction(int $receiptId, int $bankTransactionId, User $actor): PaymentReceipt
    {
        return DB::transaction(function () use ($receiptId, $bankTransactionId, $actor) {
            // Canonical Lock Order: bank_transactions -> payment_receipts (matches registerFromBankTransaction)
            $bankTx = BankTransaction::withoutGlobalScopes()
                ->where('id', $bankTransactionId)
                ->lockForUpdate()
                ->first();

            if (! $bankTx) {
                throw new BankTransactionNotFoundException($bankTransactionId);
            }

            $orgId = (int) $bankTx->organization_id;

            if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                throw new CrossTenantViolationException(
                    "BankTransaction #{$bankTx->id} belongs to organization {$orgId}, not active tenant ".TenantContext::getTenantId()
                );
            }

            $receipt = PaymentReceipt::withoutGlobalScopes()
                ->where('id', $receiptId)
                ->lockForUpdate()
                ->first();

            if (! $receipt) {
                throw new PaymentReceiptNotFoundException($receiptId);
            }

            if ((int) $receipt->organization_id !== $orgId) {
                throw new CrossTenantViolationException(
                    "PaymentReceipt #{$receipt->id} berada di organisasi #{$receipt->organization_id}, bukan #{$orgId}."
                );
            }

            // D-01: BankTransaction direction & status eligibility
            if (! $bankTx->isCashIn()) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_INVALID_DIRECTION,
                    'Hanya transaksi mutasi bank masuk (Cash-In) yang dapat dihubungkan ke bukti penerimaan pembayaran.'
                );
            }

            if ($bankTx->status === BankTransactionStatus::EXCLUDED) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_INVALID_BANK_TX_STATUS,
                    "Mutasi bank #{$bankTx->id} berstatus EXCLUDED dan tidak dapat dihubungkan sebagai sumber pembayaran."
                );
            }

            // D-02 (DEC-P214R-03): Payment method & receipt state integrity (never mutate cash 1110 or settled/linked receipts)
            if ($receipt->payment_method !== PaymentMethod::BANK_TRANSFER) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_INVALID_PAYMENT_METHOD,
                    "Bukti penerimaan {$receipt->receipt_number} menggunakan metode '{$receipt->payment_method->value}' dan tidak dapat dihubungkan ke mutasi bank. Hanya klaim 'bank_transfer' yang diizinkan (DEC-P214R-03)."
                );
            }

            if (bccomp((string) ($receipt->allocated_amount ?? '0.00'), '0.00', 2) > 0
                || bccomp((string) ($receipt->overpayment_amount ?? '0.00'), '0.00', 2) > 0) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_ALREADY_ALLOCATED,
                    "Bukti penerimaan {$receipt->receipt_number} sudah memiliki alokasi dan tidak dapat diubah sumber mutasi banknya."
                );
            }

            if ($receipt->bank_transaction_id !== null) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_ALREADY_LINKED,
                    "Bukti penerimaan {$receipt->receipt_number} sudah terhubung ke mutasi bank #{$receipt->bank_transaction_id} dan tidak dapat ditautkan ulang."
                );
            }

            if ($receipt->status !== PaymentReceiptStatus::REQUIRES_REVIEW) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_INVALID_RECEIPT_STATE,
                    "Bukti penerimaan {$receipt->receipt_number} berstatus '{$receipt->status->value}'. Hanya klaim transfer berstatus 'requires_review' yang dapat dihubungkan ke mutasi bank."
                );
            }

            // Single-use BankTransaction guard (409 Conflict)
            $duplicate = PaymentReceipt::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('bank_transaction_id', $bankTx->id)
                ->where('id', '!=', $receipt->id)
                ->first();

            if ($duplicate) {
                throw new DuplicatePaymentSourceException('BankTransaction', $bankTx->id);
            }

            // D-01 (DEC-P214R-02): Strict relational counterparty ownership & exact match
            if ($receipt->counterparty_id === null) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_MISSING_COUNTERPARTY,
                    "Bukti penerimaan {$receipt->receipt_number} belum memiliki identitas madrasah/counterparty yang dapat diverifikasi."
                );
            }

            if ($bankTx->counterparty_id === null) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_MISSING_COUNTERPARTY,
                    "Mutasi bank #{$bankTx->id} belum memiliki relasi counterparty/madrasah yang terverifikasi (DEC-P214R-02)."
                );
            }

            if ((int) $bankTx->counterparty_id !== (int) $receipt->counterparty_id) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_COUNTERPARTY_MISMATCH,
                    "Mutasi bank #{$bankTx->id} milik counterparty #{$bankTx->counterparty_id}, tidak cocok dengan bukti penerimaan {$receipt->receipt_number} milik counterparty #{$receipt->counterparty_id} (DEC-P214R-02)."
                );
            }

            $counterparty = Counterparty::withoutGlobalScopes()->find((int) $receipt->counterparty_id);
            if (! $counterparty || (int) $counterparty->organization_id !== $orgId) {
                throw new CrossTenantViolationException(
                    "Counterparty #{$receipt->counterparty_id} tidak valid atau bukan milik organisasi #{$orgId}."
                );
            }

            // D-02: Bank account ownership & match (prevent arbitrary bank_account_id mutation)
            $bankAccount = BankAccount::withoutGlobalScopes()->find((int) $bankTx->bank_account_id);
            if (! $bankAccount || (int) $bankAccount->organization_id !== $orgId) {
                throw new CrossTenantViolationException(
                    "Rekening bank #{$bankTx->bank_account_id} pada mutasi bank bukan milik organisasi #{$orgId}."
                );
            }

            if ((int) $bankTx->bank_account_id !== (int) $receipt->bank_account_id) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_BANK_ACCOUNT_MISMATCH,
                    "Rekening bank pada mutasi #{$bankTx->id} tidak cocok dengan rekening penerima pada bukti penerimaan {$receipt->receipt_number}."
                );
            }

            // D-03 (DEC-P214R-01 — Opsi A): Strict BCMath 2-decimal exact amount matching; ZERO automatic overwrite
            $receiptAmount = Money::of($receipt->amount)->getAmount();
            $bankTxAmount = Money::of($bankTx->amount)->getAmount();

            if (bccomp($receiptAmount, '0.00', 2) <= 0 || bccomp($bankTxAmount, '0.00', 2) <= 0) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_INVALID_AMOUNT,
                    'Nominal bukti penerimaan dan mutasi bank harus lebih besar dari Rp 0,00.'
                );
            }

            if (bccomp($bankTxAmount, $receiptAmount, 2) !== 0) {
                throw new InvalidBankTransactionLinkException(
                    InvalidBankTransactionLinkException::CODE_AMOUNT_MISMATCH,
                    "Nominal mutasi bank (Rp {$bankTxAmount}) harus sama persis dengan nominal bukti penerimaan (Rp {$receiptAmount}) (DEC-P214R-01)."
                );
            }

            $before = $receipt->toArray();

            $receipt->bank_transaction_id = $bankTx->id;
            $receipt->business_transaction_id = $bankTx->business_transaction_id ?? $receipt->business_transaction_id;
            $receipt->receipt_date = Carbon::parse($bankTx->transaction_date)->format('Y-m-d');
            $receipt->reference_number = $bankTx->reference_number ?? $receipt->reference_number;
            $receipt->payer_name = $receipt->payer_name ?: $bankTx->raw_counterparty_name;
            $receipt->review_reason = null;
            $receipt->status = PaymentReceiptStatus::IDENTIFIED;
            $receipt->save();

            AuditService::log(
                action: 'PAYMENT_RECEIPT_BANK_LINKED',
                modelType: PaymentReceipt::class,
                modelId: $receipt->id,
                oldValues: $before,
                newValues: $receipt->fresh()->toArray(),
                notes: "Klaim transfer {$receipt->receipt_number} terverifikasi dan dihubungkan ke BankTransaction #{$bankTx->id} (Rp {$receiptAmount})",
                userId: $actor->id,
                organizationId: $orgId
            );

            return $receipt->fresh(['bankAccount', 'counterparty', 'bankTransaction', 'creator']);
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
