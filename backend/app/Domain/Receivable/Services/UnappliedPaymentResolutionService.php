<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\DTOs\ResolveUnappliedPaymentDTO;
use App\Domain\Receivable\Enums\PaymentMethod;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class UnappliedPaymentResolutionService
{
    public function __construct(
        protected PaymentAllocationEngine $allocationEngine,
        protected CreditBalanceService $creditBalanceService,
        protected ReceivableSubjectValidator $subjectValidator,
        protected UnappliedCashGlVerifier $unappliedGlVerifier
    ) {}

    /**
     * Resolves an unapplied / review-queued PaymentReceipt explicitly after human verification.
     * Never guesses invoices from payer name; requires explicit counterparty and either an invoice proof
     * or explicit parking into CounterpartyCreditBalance.
     *
     * @return array{resolution_type: string, receipt: PaymentReceipt, allocation: mixed, credit_balance: mixed}
     */
    public function resolve(ResolveUnappliedPaymentDTO $dto, User $actor): array
    {
        return DB::transaction(function () use ($dto, $actor) {
            $receipt = PaymentReceipt::withoutGlobalScopes()
                ->where('id', $dto->paymentReceiptId)
                ->lockForUpdate()
                ->first();

            if (! $receipt) {
                throw new PaymentReceiptNotFoundException($dto->paymentReceiptId);
            }

            $orgId = (int) $receipt->organization_id;

            if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $orgId) {
                throw new CrossTenantViolationException(
                    "PaymentReceipt #{$receipt->id} belongs to organization {$orgId}, not active tenant ".TenantContext::getTenantId()
                );
            }

            if (! $actor->is_active) {
                throw new InactiveActorException("Pengguna #{$actor->id} berstatus tidak aktif.");
            }

            $org = Organization::withoutGlobalScopes()->find($orgId);
            if (! $org || ! $org->is_active) {
                throw new InactiveActorException("Organisasi #{$orgId} berstatus tidak aktif.");
            }

            if ($receipt->status === PaymentReceiptStatus::REJECTED) {
                throw new InvalidArgumentException("Bukti penerimaan {$receipt->receipt_number} berstatus REJECTED.");
            }

            if ($receipt->isFullyAllocated()) {
                throw new InvalidArgumentException("Bukti penerimaan {$receipt->receipt_number} tidak memiliki saldo belum teralokasi.");
            }

            // DEC-P214-02: Unverified non-cash transfer claims MUST be linked to a verified Cash-In BankTransaction first
            if ($receipt->payment_method !== PaymentMethod::CASH && $receipt->bank_transaction_id === null) {
                throw new InvalidArgumentException(
                    "Bukti penerimaan transfer bank {$receipt->receipt_number} belum terhubung ke mutasi bank Cash-In yang terverifikasi (DEC-P214-02). Hubungkan mutasi bank terlebih dahulu sebelum menyelesaikan pembayaran."
                );
            }

            // Validate counterparty is valid active ROLE_SCHOOL in same tenant
            $counterparty = Counterparty::withoutGlobalScopes()->find($dto->counterpartyId);
            if (! $counterparty) {
                throw new InvalidArgumentException("Lembaga / Counterparty #{$dto->counterpartyId} tidak ditemukan.");
            }
            $this->subjectValidator->validate($counterparty, $orgId);

            if ($receipt->counterparty_id && (int) $receipt->counterparty_id !== $dto->counterpartyId) {
                throw new InvalidArgumentException(
                    "Bukti penerimaan {$receipt->receipt_number} sudah teridentifikasi untuk lembaga #{$receipt->counterparty_id}, tidak cocok dengan #{$dto->counterpartyId}."
                );
            }

            if ($dto->invoiceId === null && ! $dto->parkAsCredit) {
                throw new InvalidArgumentException(
                    'Resolusi pembayaran belum teralokasi wajib menyertakan bukti invoice tujuan (invoice_id) atau persetujuan eksplisit park_as_credit.'
                );
            }

            // Assign verified counterparty and move out of review state atomically
            $before = $receipt->toArray();
            $receipt->counterparty_id = $counterparty->id;
            $receipt->review_reason = null;
            if (in_array($receipt->status, [PaymentReceiptStatus::RECEIVED, PaymentReceiptStatus::REQUIRES_REVIEW], true)) {
                $receipt->status = Money::of($receipt->allocated_amount)->isPositive()
                    ? PaymentReceiptStatus::PARTIALLY_ALLOCATED
                    : PaymentReceiptStatus::IDENTIFIED;
            }
            $receipt->save();

            AuditService::log(
                action: 'UNAPPLIED_PAYMENT_REVIEW_RESOLVED',
                modelType: PaymentReceipt::class,
                modelId: $receipt->id,
                oldValues: $before,
                newValues: $receipt->fresh()->toArray(),
                notes: "Pembayaran {$receipt->receipt_number} diverifikasi untuk {$counterparty->name}",
                userId: $actor->id,
                organizationId: $orgId
            );

            $allocation = null;
            $creditBalance = null;

            if ($dto->invoiceId !== null) {
                $allocDto = new AllocatePaymentDTO(
                    paymentReceiptId: $receipt->id,
                    invoiceId: $dto->invoiceId,
                    allocationDate: $dto->resolutionDate,
                    notes: $dto->notes ?? "Resolusi unapplied payment {$receipt->receipt_number}",
                    allocationAmount: $dto->allocationAmount,
                    allowPartial: $dto->allowPartial || $dto->allocationAmount !== null,
                    allowOverpayment: $dto->allowOverpayment,
                    idempotencyKey: $dto->idempotencyKey
                );

                $allocation = $this->allocationEngine->allocate($allocDto, $actor);
                $creditBalance = $allocation->generatedOverpaymentCredit;
            }

            $receipt->refresh();

            if ($dto->parkAsCredit && Money::of($receipt->unallocated_amount)->isPositive()) {
                $parkAmount = ($dto->invoiceId === null && $dto->allocationAmount !== null)
                    ? $dto->allocationAmount
                    : (string) $receipt->unallocated_amount;

                $creditBalance = $this->creditBalanceService->recordFromUnappliedReceipt(
                    paymentReceiptId: $receipt->id,
                    counterpartyId: $counterparty->id,
                    amount: $parkAmount,
                    actor: $actor,
                    creditDate: $dto->resolutionDate,
                    notes: $dto->notes,
                    idempotencyKey: $dto->idempotencyKey ? "park:{$dto->idempotencyKey}" : null
                );
            }

            return [
                'resolution_type' => $dto->invoiceId !== null ? 'allocated_to_invoice' : 'parked_as_credit_balance',
                'receipt' => $receipt->fresh(['counterparty', 'allocations', 'creditBalances']),
                'allocation' => $allocation,
                'credit_balance' => $creditBalance,
            ];
        });
    }

    /**
     * Lists unapplied / partially allocated / review receipts with their GL 2200 provenance.
     */
    public function getUnappliedSummary(int $organizationId): array
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Cross-tenant access denied for organization #{$organizationId}.");
        }

        $receipts = PaymentReceipt::withoutGlobalScopes()
            ->with(['counterparty', 'bankAccount', 'bankTransaction', 'businessTransaction'])
            ->where('organization_id', $organizationId)
            ->whereIn('status', [
                PaymentReceiptStatus::RECEIVED->value,
                PaymentReceiptStatus::IDENTIFIED->value,
                PaymentReceiptStatus::PARTIALLY_ALLOCATED->value,
                PaymentReceiptStatus::REQUIRES_REVIEW->value,
            ])
            ->where('unallocated_amount', '>', '0.00')
            ->orderBy('receipt_date')
            ->orderBy('id')
            ->get();

        $totalUnallocated = '0.00';
        $postedInGl2200Total = '0.00';
        $pendingGlTotal = '0.00';

        $items = [];
        foreach ($receipts as $r) {
            $unalloc = (string) $r->unallocated_amount;
            $totalUnallocated = bcadd($totalUnallocated, $unalloc, 2);

            $glState = $this->unappliedGlVerifier->verifyReceiptGl2200State($r, $organizationId);
            $inGl2200 = $glState['is_posted_in_2200'];

            if ($inGl2200) {
                $postedInGl2200Total = bcadd($postedInGl2200Total, $unalloc, 2);
            } else {
                $pendingGlTotal = bcadd($pendingGlTotal, $unalloc, 2);
            }

            $items[] = [
                'payment_receipt_id' => $r->id,
                'receipt_number' => $r->receipt_number,
                'receipt_date' => $r->receipt_date->format('Y-m-d'),
                'status' => $r->status->value,
                'review_reason' => $r->review_reason,
                'counterparty_id' => $r->counterparty_id,
                'counterparty_name' => $r->counterparty?->name,
                'bank_transaction_id' => $r->bank_transaction_id,
                'business_transaction_id' => $r->business_transaction_id,
                'amount' => (string) $r->amount,
                'allocated_amount' => (string) $r->allocated_amount,
                'overpayment_amount' => (string) $r->overpayment_amount,
                'unallocated_amount' => $unalloc,
                'is_posted_in_gl_2200' => $inGl2200,
            ];
        }

        return [
            'organization_id' => $organizationId,
            'total_unallocated_receipts' => $totalUnallocated,
            'posted_in_gl_2200_total' => $postedInGl2200Total,
            'pending_gl_posting_total' => $pendingGlTotal,
            'count' => count($items),
            'items' => $items,
        ];
    }
}
