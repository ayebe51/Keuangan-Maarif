<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\AllocatePaymentDTO;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\PaymentReceiptStatus;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\PaymentAlreadyAllocatedException;
use App\Domain\Receivable\Exceptions\PaymentAmountMismatchException;
use App\Domain\Receivable\Exceptions\PaymentReceiptNotFoundException;
use App\Domain\Receivable\Exceptions\PaymentReceiptSelfApprovalException;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableAllocation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Multi-month FIFO tuition payment coordinator built exclusively atop
 * Phase 8 PaymentAllocationEngine and CreditBalanceService (Account 2200).
 *
 * Zero parallel GL engines: every invoice settlement and overpayment credit
 * flows through PaymentAllocationEngine::allocate() and JournalPostingService.
 */
class TuitionPaymentService
{
    public function __construct(
        protected PaymentAllocationEngine $allocationEngine
    ) {}

    /**
     * Produces a deterministic, read-only FIFO allocation preview for a PaymentReceipt
     * across open Iuran Siswa invoices (or caller-specified invoice_ids).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function previewAllocation(int $organizationId, int $paymentReceiptId, array $data = []): array
    {
        $this->ensureTenantAccess($organizationId);

        $receipt = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('id', $paymentReceiptId)
            ->first();

        if (! $receipt) {
            throw new PaymentReceiptNotFoundException($paymentReceiptId);
        }

        if ($receipt->status === PaymentReceiptStatus::REJECTED) {
            throw new InvalidArgumentException("Bukti penerimaan {$receipt->receipt_number} berstatus REJECTED.");
        }

        $counterpartyId = $this->resolveCounterpartyId($receipt, $organizationId, $data);
        $invoices = $this->resolveTargetInvoices($organizationId, $counterpartyId, $data);

        $available = Money::of($receipt->unallocated_amount);
        $budget = $this->resolveBudget($available, $data);
        $allowOverpayment = array_key_exists('allow_overpayment', $data) ? (bool) $data['allow_overpayment'] : true;
        $allowPartial = array_key_exists('allow_partial', $data) ? (bool) $data['allow_partial'] : true;

        $plan = $this->buildAllocationPlan($invoices, $budget, $allowPartial, $allowOverpayment);

        return [
            'organization_id' => $organizationId,
            'payment_receipt_id' => $receipt->id,
            'receipt_number' => $receipt->receipt_number,
            'counterparty_id' => $counterpartyId,
            'receipt_amount' => Money::of($receipt->amount)->getAmount(),
            'available_unallocated_amount' => $available->getAmount(),
            'requested_budget_amount' => $budget->getAmount(),
            'allow_partial' => $allowPartial,
            'allow_overpayment' => $allowOverpayment,
            'planned_allocations' => $plan['steps'],
            'planned_invoice_count' => count($plan['steps']),
            'total_planned_allocated_amount' => $plan['total_allocated']->getAmount(),
            'planned_overpayment_amount' => $plan['overpayment']->getAmount(),
            'remaining_unallocated_amount' => $available->subtract($plan['total_consumed'])->getAmount(),
        ];
    }

    /**
     * Atomically allocates a single PaymentReceipt across multiple open Iuran Siswa invoices
     * (e.g., 6-month bulk payment or BRIVA lump-sum), routing any final excess cleanly into
     * Account 2200 (CounterpartyCreditBalance) when allow_overpayment = true.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function allocateMulti(int $organizationId, int $paymentReceiptId, array $data, User $actor): array
    {
        return DB::transaction(function () use ($organizationId, $paymentReceiptId, $data, $actor) {
            $this->assertTenantAndActiveActor($actor, $organizationId);

            // Canonical Lock Order Level 1: Lock PaymentReceipt first
            $receipt = PaymentReceipt::withoutGlobalScopes()
                ->where('id', $paymentReceiptId)
                ->lockForUpdate()
                ->first();

            if (! $receipt) {
                throw new PaymentReceiptNotFoundException($paymentReceiptId);
            }

            if ((int) $receipt->organization_id !== $organizationId) {
                throw new CrossTenantViolationException(
                    "Bukti penerimaan #{$receipt->id} berada di organisasi #{$receipt->organization_id}, bukan #{$organizationId}."
                );
            }

            $baseIdempotencyKey = isset($data['idempotency_key']) && trim((string) $data['idempotency_key']) !== ''
                ? trim((string) $data['idempotency_key'])
                : null;

            // Idempotency Replay Check before checking isFullyAllocated()
            if ($baseIdempotencyKey !== null) {
                $existingKeyPrefix = "{$baseIdempotencyKey}:inv:%";
                $replayed = ReceivableAllocation::withoutGlobalScopes()
                    ->with(['receivable', 'journalEntry', 'generatedOverpaymentCredit'])
                    ->where('organization_id', $organizationId)
                    ->where('idempotency_key', 'LIKE', $existingKeyPrefix)
                    ->orderBy('id', 'asc')
                    ->get();

                if ($replayed->isNotEmpty()) {
                    $mismatch = $replayed->contains(
                        fn (ReceivableAllocation $alloc) => (int) $alloc->payment_receipt_id !== (int) $receipt->id
                    );
                    if ($mismatch) {
                        throw new InvalidArgumentException(
                            "Idempotency-Key '{$baseIdempotencyKey}' sudah digunakan untuk bukti penerimaan lain."
                        );
                    }

                    return $this->formatResult($receipt->fresh(), $replayed->all(), replayed: true);
                }
            }

            if ($receipt->isFullyAllocated()) {
                throw new PaymentAlreadyAllocatedException($receipt->receipt_number);
            }

            if ($receipt->status === PaymentReceiptStatus::REJECTED) {
                throw new InvalidArgumentException(
                    "Bukti penerimaan {$receipt->receipt_number} berstatus REJECTED dan tidak dapat dialokasikan."
                );
            }

            // Fail-closed Maker-Checker enforcement (DEC-002)
            if ($receipt->created_by === null) {
                throw new InactiveActorException(
                    "Identitas pembuat bukti penerimaan {$receipt->receipt_number} (created_by) kosong; alokasi ditolak (DEC-002)."
                );
            }
            if ((int) $receipt->created_by === (int) $actor->id) {
                throw new PaymentReceiptSelfApprovalException($actor->id);
            }

            $counterpartyId = $this->resolveCounterpartyId($receipt, $organizationId, $data);
            $invoices = $this->resolveTargetInvoices($organizationId, $counterpartyId, $data);

            $available = Money::of($receipt->unallocated_amount);
            $budget = $this->resolveBudget($available, $data);
            $allowOverpayment = array_key_exists('allow_overpayment', $data) ? (bool) $data['allow_overpayment'] : true;
            $allowPartial = array_key_exists('allow_partial', $data) ? (bool) $data['allow_partial'] : true;
            $allocationDate = isset($data['allocation_date']) && trim((string) $data['allocation_date']) !== ''
                ? trim((string) $data['allocation_date'])
                : $receipt->receipt_date->format('Y-m-d');
            $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? trim((string) $data['notes'])
                : null;

            $plan = $this->buildAllocationPlan($invoices, $budget, $allowPartial, $allowOverpayment);
            if (empty($plan['steps'])) {
                throw new InvalidArgumentException('Tidak ada langkah alokasi yang dapat dijalankan untuk parameter ini.');
            }

            $allocations = [];
            foreach ($plan['steps'] as $step) {
                $stepKey = $baseIdempotencyKey !== null
                    ? "{$baseIdempotencyKey}:inv:{$step['invoice_id']}"
                    : null;

                $dto = new AllocatePaymentDTO(
                    paymentReceiptId: $receipt->id,
                    invoiceId: (int) $step['invoice_id'],
                    allocationDate: $allocationDate,
                    notes: $notes ?? "Alokasi pembayaran Iuran Siswa {$receipt->receipt_number} ({$step['billing_period']})",
                    allocationAmount: $step['requested_amount'],
                    allowPartial: $allowPartial,
                    allowOverpayment: (bool) $step['allow_overpayment'],
                    idempotencyKey: $stepKey
                );

                $allocations[] = $this->allocationEngine->allocate($dto, $actor);
            }

            $freshReceipt = $receipt->fresh();
            $result = $this->formatResult($freshReceipt, $allocations, replayed: false);

            AuditService::log(
                action: 'TUITION_MULTI_PAYMENT_ALLOCATED',
                modelType: PaymentReceipt::class,
                modelId: $receipt->id,
                newValues: [
                    'receipt_number' => $receipt->receipt_number,
                    'counterparty_id' => $counterpartyId,
                    'allocation_ids' => array_map(fn (ReceivableAllocation $a) => $a->id, $allocations),
                    'allocated_count' => count($allocations),
                    'total_allocated_amount' => $result['total_allocated_amount'],
                    'overpayment_amount' => $result['overpayment_amount'],
                    'remaining_unallocated_amount' => $result['remaining_unallocated_amount'],
                ],
                notes: "Alokasi multi-bulan {$receipt->receipt_number} ke ".count($allocations)." tagihan Iuran Siswa (total Rp {$result['total_allocated_amount']}, overpayment Account 2200 Rp {$result['overpayment_amount']})",
                userId: $actor->id,
                organizationId: $organizationId
            );

            return $result;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCounterpartyId(PaymentReceipt $receipt, int $organizationId, array $data): int
    {
        $requestedCpId = isset($data['counterparty_id']) && $data['counterparty_id'] !== ''
            ? (int) $data['counterparty_id']
            : null;

        if ($receipt->counterparty_id !== null) {
            $receiptCpId = (int) $receipt->counterparty_id;
            if ($requestedCpId !== null && $requestedCpId !== $receiptCpId) {
                throw new InvalidArgumentException(
                    "Lembaga pembayar pada bukti penerimaan (#{$receiptCpId}) tidak boleh dialihkan ke lembaga lain (#{$requestedCpId}) (RSK-06)."
                );
            }

            return $receiptCpId;
        }

        if ($requestedCpId !== null) {
            return $requestedCpId;
        }

        if (! empty($data['invoice_ids']) && is_array($data['invoice_ids'])) {
            $ids = array_values(array_unique(array_map('intval', $data['invoice_ids'])));
            $cpIds = Receivable::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $ids)
                ->pluck('counterparty_id')
                ->unique()
                ->values()
                ->all();

            if (count($cpIds) === 1 && $cpIds[0] !== null) {
                return (int) $cpIds[0];
            }
        }

        throw new InvalidArgumentException(
            'Lembaga / madrasah (counterparty_id) belum teridentifikasi pada bukti penerimaan.'
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Collection<int, Receivable>
     */
    private function resolveTargetInvoices(int $organizationId, int $counterpartyId, array $data): Collection
    {
        $eligibleStatuses = [
            InvoiceStatus::ISSUED->value,
            InvoiceStatus::PARTIALLY_PAID->value,
            InvoiceStatus::OVERDUE->value,
            InvoiceStatus::OUTSTANDING->value,
        ];

        $explicitIds = ! empty($data['invoice_ids']) && is_array($data['invoice_ids'])
            ? array_map('intval', $data['invoice_ids'])
            : [];

        if (! empty($explicitIds)) {
            $uniqueIds = array_values(array_unique($explicitIds));
            if (count($uniqueIds) !== count($explicitIds)) {
                throw new InvalidArgumentException('Daftar invoice_ids mengandung duplikasi ID tagihan.');
            }

            $found = Receivable::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $uniqueIds)
                ->get()
                ->keyBy('id');

            $ordered = new Collection;
            foreach ($uniqueIds as $id) {
                $inv = $found->get($id);
                if (! $inv) {
                    throw new InvalidArgumentException("Tagihan #{$id} tidak ditemukan pada organisasi #{$organizationId}.");
                }
                if ((int) $inv->counterparty_id !== $counterpartyId) {
                    throw new InvalidArgumentException(
                        "Tagihan {$inv->receivable_number} milik lembaga #{$inv->counterparty_id}, bukan #{$counterpartyId} (RSK-06)."
                    );
                }
                if (! in_array($inv->status->value, $eligibleStatuses, true) || ! Money::of($inv->outstanding_amount)->isPositive()) {
                    throw new InvalidArgumentException(
                        "Tagihan {$inv->receivable_number} tidak aktif atau sudah lunas (status: {$inv->status->value})."
                    );
                }
                $ordered->push($inv);
            }

            return $ordered;
        }

        $invoices = Receivable::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('counterparty_id', $counterpartyId)
            ->whereIn('status', $eligibleStatuses)
            ->where('outstanding_amount', '>', '0.00')
            ->whereHas('items.billingType', fn ($q) => $q->where('code', 'IURAN_SISWA'))
            ->orderBy('billing_period', 'asc')
            ->orderBy('issue_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($invoices->isEmpty()) {
            throw new InvalidArgumentException(
                "Tidak ada tagihan Iuran Siswa terbuka untuk lembaga #{$counterpartyId}."
            );
        }

        return $invoices;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveBudget(Money $available, array $data): Money
    {
        if (! $available->isPositive()) {
            throw new InvalidArgumentException('Sisa saldo bukti penerimaan yang belum dialokasikan adalah Rp 0,00.');
        }

        $rawBudget = $data['amount'] ?? $data['max_amount'] ?? null;
        if ($rawBudget === null || $rawBudget === '') {
            return $available;
        }

        $budget = Money::of($rawBudget);
        if (! $budget->isPositive()) {
            throw new InvalidArgumentException('Nominal alokasi pembayaran harus lebih besar dari Rp 0,00.');
        }

        if ($budget->isGreaterThan($available)) {
            throw new InvalidArgumentException(
                "Nominal alokasi (Rp {$budget->getAmount()}) melebihi sisa saldo bukti penerimaan (Rp {$available->getAmount()})."
            );
        }

        return $budget;
    }

    /**
     * @param  Collection<int, Receivable>  $invoices
     * @return array{steps: list<array<string, mixed>>, total_allocated: Money, overpayment: Money, total_consumed: Money}
     */
    private function buildAllocationPlan(
        Collection $invoices,
        Money $budget,
        bool $allowPartial,
        bool $allowOverpayment
    ): array {
        $left = $budget;
        $steps = [];
        $totalAllocated = Money::zero();
        $totalOverpayment = Money::zero();
        $totalConsumed = Money::zero();

        // Trim trailing unreachable invoices first so the true last covered invoice handles overpayment cleanly
        $activeInvoices = $invoices->values();
        $count = $activeInvoices->count();

        foreach ($activeInvoices as $idx => $inv) {
            if (! $left->isPositive()) {
                break;
            }

            $outstanding = Money::of($inv->outstanding_amount);
            $isLastInvoice = ($idx === $count - 1);

            if (! $isLastInvoice) {
                $allocated = $left->compare($outstanding) >= 0 ? $outstanding : $left;
                if ($allocated->isLessThan($outstanding) && ! $allowPartial) {
                    throw new PaymentAmountMismatchException($allocated->getAmount(), $outstanding->getAmount());
                }

                $steps[] = [
                    'invoice_id' => (int) $inv->id,
                    'receivable_number' => $inv->receivable_number,
                    'billing_period' => $inv->billing_period,
                    'outstanding_before' => $outstanding->getAmount(),
                    'requested_amount' => $allocated->getAmount(),
                    'planned_allocated_amount' => $allocated->getAmount(),
                    'planned_overpayment_amount' => '0.00',
                    'outstanding_after' => $outstanding->subtract($allocated)->getAmount(),
                    'allow_overpayment' => false,
                ];

                $left = $left->subtract($allocated);
                $totalAllocated = $totalAllocated->add($allocated);
                $totalConsumed = $totalConsumed->add($allocated);

                continue;
            }

            // Final invoice in sequence
            if ($left->isGreaterThan($outstanding)) {
                if ($allowOverpayment) {
                    $excess = $left->subtract($outstanding);
                    $steps[] = [
                        'invoice_id' => (int) $inv->id,
                        'receivable_number' => $inv->receivable_number,
                        'billing_period' => $inv->billing_period,
                        'outstanding_before' => $outstanding->getAmount(),
                        'requested_amount' => $left->getAmount(),
                        'planned_allocated_amount' => $outstanding->getAmount(),
                        'planned_overpayment_amount' => $excess->getAmount(),
                        'outstanding_after' => '0.00',
                        'allow_overpayment' => true,
                    ];

                    $totalAllocated = $totalAllocated->add($outstanding);
                    $totalOverpayment = $totalOverpayment->add($excess);
                    $totalConsumed = $totalConsumed->add($left);
                    $left = Money::zero();
                } else {
                    $steps[] = [
                        'invoice_id' => (int) $inv->id,
                        'receivable_number' => $inv->receivable_number,
                        'billing_period' => $inv->billing_period,
                        'outstanding_before' => $outstanding->getAmount(),
                        'requested_amount' => $outstanding->getAmount(),
                        'planned_allocated_amount' => $outstanding->getAmount(),
                        'planned_overpayment_amount' => '0.00',
                        'outstanding_after' => '0.00',
                        'allow_overpayment' => false,
                    ];

                    $totalAllocated = $totalAllocated->add($outstanding);
                    $totalConsumed = $totalConsumed->add($outstanding);
                    $left = $left->subtract($outstanding);
                }

                continue;
            }

            if ($left->isLessThan($outstanding) && ! $allowPartial) {
                throw new PaymentAmountMismatchException($left->getAmount(), $outstanding->getAmount());
            }

            $steps[] = [
                'invoice_id' => (int) $inv->id,
                'receivable_number' => $inv->receivable_number,
                'billing_period' => $inv->billing_period,
                'outstanding_before' => $outstanding->getAmount(),
                'requested_amount' => $left->getAmount(),
                'planned_allocated_amount' => $left->getAmount(),
                'planned_overpayment_amount' => '0.00',
                'outstanding_after' => $outstanding->subtract($left)->getAmount(),
                'allow_overpayment' => false,
            ];

            $totalAllocated = $totalAllocated->add($left);
            $totalConsumed = $totalConsumed->add($left);
            $left = Money::zero();
        }

        return [
            'steps' => $steps,
            'total_allocated' => $totalAllocated,
            'overpayment' => $totalOverpayment,
            'total_consumed' => $totalConsumed,
        ];
    }

    /**
     * @param  list<ReceivableAllocation>  $allocations
     * @return array<string, mixed>
     */
    private function formatResult(PaymentReceipt $receipt, array $allocations, bool $replayed): array
    {
        $totalAllocated = '0.00';
        $totalOverpayment = '0.00';

        foreach ($allocations as $alloc) {
            $totalAllocated = bcadd($totalAllocated, (string) $alloc->amount, 2);
            $totalOverpayment = bcadd($totalOverpayment, (string) ($alloc->overpayment_amount ?? '0.00'), 2);
        }

        return [
            'payment_receipt' => $receipt,
            'allocations' => $allocations,
            'allocated_count' => count($allocations),
            'total_allocated_amount' => $totalAllocated,
            'overpayment_amount' => $totalOverpayment,
            'remaining_unallocated_amount' => Money::of($receipt->unallocated_amount)->getAmount(),
            'replayed' => $replayed,
        ];
    }

    private function assertTenantAndActiveActor(User $actor, int $organizationId): void
    {
        $this->ensureTenantAccess($organizationId);

        if ((int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException(
                "Aktor #{$actor->id} tidak tergabung dalam organisasi #{$organizationId}."
            );
        }

        if (! $actor->is_active) {
            throw new InactiveActorException("Akun pengguna #{$actor->id} tidak aktif.");
        }
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk pembayaran Iuran Siswa organisasi #{$organizationId}."
            );
        }
    }
}
