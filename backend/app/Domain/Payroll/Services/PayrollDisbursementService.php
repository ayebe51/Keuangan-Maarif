<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Payroll\Enums\PayrollDisbursementStatus;
use App\Domain\Payroll\Enums\PayrollPaymentStatus;
use App\Domain\Payroll\Enums\PayrollRunStatus;
use App\Domain\Payroll\Exceptions\InvalidPayrollWorkflowException;
use App\Domain\Payroll\Exceptions\PayrollSelfApprovalException;
use App\Domain\Payroll\Models\PayrollDisbursement;
use App\Domain\Payroll\Models\PayrollDisbursementItem;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\PayrollRunItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PayrollDisbursementService
{
    public function __construct(
        protected FiscalPeriodService $fiscalPeriodService,
        protected JournalPostingService $journalPostingService,
        protected AccountMappingResolver $accountMappingResolver
    ) {}

    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = PayrollDisbursement::withoutGlobalScopes()
            ->with([
                'payrollRun:id,run_number,description,total_net_payable,total_disbursed_amount,status',
                'bankAccount:id,bank_name,account_number',
                'journalEntry:id,entry_number,status',
                'matchedBusinessTransaction:id,transaction_number,status',
                'creator:id,name',
                'approver:id,name',
            ])
            ->where('organization_id', $organizationId);

        if (! empty($filters['payroll_run_id'])) {
            $query->where('payroll_run_id', (int) $filters['payroll_run_id']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', PayrollDisbursementStatus::from((string) $filters['status'])->value);
        }

        return $query->orderByDesc('disbursement_date')->orderByDesc('id');
    }

    public function createDraft(
        int $organizationId,
        array $data,
        User $maker,
        ?string $idempotencyKey = null
    ): PayrollDisbursement {
        return DB::transaction(function () use ($organizationId, $data, $maker, $idempotencyKey) {
            $this->ensureTenantAccess($organizationId);

            if ((int) $maker->organization_id !== $organizationId) {
                throw new CrossTenantViolationException('Maker pencairan honor lintas organisasi ditolak.');
            }

            $idemKey = $idempotencyKey ? trim($idempotencyKey) : ($data['idempotency_key'] ?? null);
            $idemKey = ($idemKey !== null && $idemKey !== '') ? $idemKey : null;

            if ($idemKey !== null) {
                $existing = PayrollDisbursement::withoutGlobalScopes()
                    ->where('organization_id', $organizationId)
                    ->where('idempotency_key', $idemKey)
                    ->first();
                if ($existing) {
                    return $existing->fresh(['payrollRun', 'bankAccount', 'items.runItem.staffProfile']);
                }
            }

            $run = PayrollRun::withoutGlobalScopes()
                ->with(['items.staffProfile'])
                ->where('id', (int) ($data['payroll_run_id'] ?? 0))
                ->lockForUpdate()
                ->first();

            if (! $run || (int) $run->organization_id !== $organizationId) {
                throw new CrossTenantViolationException('Batch honor tidak ditemukan atau lintas organisasi.');
            }

            if (! in_array($run->status, [PayrollRunStatus::APPROVED, PayrollRunStatus::PARTIALLY_DISBURSED], true)) {
                throw new InvalidPayrollWorkflowException(
                    "Batch honor '{$run->run_number}' berstatus '{$run->status->value}' dan tidak dapat dicairkan."
                );
            }

            $bankAccount = BankAccount::withoutGlobalScopes()
                ->where('id', (int) ($data['bank_account_id'] ?? 0))
                ->first();

            if (! $bankAccount || (int) $bankAccount->organization_id !== $organizationId) {
                throw new CrossTenantViolationException('Rekening kas/bank pencairan tidak ditemukan atau lintas organisasi.');
            }
            if (! $bankAccount->is_active) {
                throw new InvalidPayrollWorkflowException("Rekening '{$bankAccount->bank_name}' berstatus nonaktif.");
            }

            $bankCoa = $this->accountMappingResolver->resolveBankAccount($bankAccount, $organizationId);
            $disbDate = Carbon::parse((string) ($data['disbursement_date'] ?? now()->format('Y-m-d')))->format('Y-m-d');
            $this->fiscalPeriodService->ensureDateInOpenPeriod($disbDate, $organizationId);

            $paymentMethod = strtolower(trim((string) ($data['payment_method'] ?? ($bankCoa->code === '1110' ? 'cash' : 'bank_transfer'))));
            if (! in_array($paymentMethod, ['bank_transfer', 'cash'], true)) {
                throw new InvalidArgumentException("Metode pencairan '{$paymentMethod}' tidak valid.");
            }

            $runItemsById = $run->items->keyBy('id');
            $requestedItems = $data['items'] ?? [];
            $resolvedLines = [];
            $totalAmount = Money::zero();

            if (empty($requestedItems)) {
                // Auto-fill all remaining unpaid balances for this run
                foreach ($run->items as $item) {
                    $remaining = Money::of((string) $item->net_payable_amount)
                        ->subtract(Money::of((string) $item->disbursed_amount));
                    if ($remaining->isPositive()) {
                        $resolvedLines[] = [
                            'run_item' => $item,
                            'amount' => $remaining,
                        ];
                        $totalAmount = $totalAmount->add($remaining);
                    }
                }
            } else {
                $seenIds = [];
                foreach ($requestedItems as $req) {
                    $itemId = (int) ($req['payroll_run_item_id'] ?? 0);
                    if (in_array($itemId, $seenIds, true)) {
                        throw new InvalidArgumentException("Slip item ID #{$itemId} terduplikasi dalam satu pengajuan pencairan.");
                    }
                    $seenIds[] = $itemId;

                    $runItem = $runItemsById->get($itemId);
                    if (! $runItem) {
                        throw new InvalidPayrollWorkflowException("Slip item ID #{$itemId} tidak termasuk dalam batch {$run->run_number}.");
                    }

                    $amt = Money::of((string) ($req['amount'] ?? '0.00'));
                    if (! $amt->isPositive()) {
                        throw new InvalidArgumentException('Nominal pencairan per staff harus lebih besar dari Rp 0,00.');
                    }

                    $remaining = Money::of((string) $runItem->net_payable_amount)
                        ->subtract(Money::of((string) $runItem->disbursed_amount));

                    if ($amt->isGreaterThan($remaining)) {
                        throw new InvalidPayrollWorkflowException(
                            "Nominal pencairan slip {$runItem->slip_number} (Rp {$amt->getAmount()}) melebihi sisa hak belum dibayar (Rp {$remaining->getAmount()})."
                        );
                    }

                    $resolvedLines[] = [
                        'run_item' => $runItem,
                        'amount' => $amt,
                    ];
                    $totalAmount = $totalAmount->add($amt);
                }
            }

            if (empty($resolvedLines) || ! $totalAmount->isPositive()) {
                throw new InvalidPayrollWorkflowException("Tidak ada sisa honor yang perlu dicairkan pada batch {$run->run_number}.");
            }

            $year = (int) Carbon::parse($disbDate)->format('Y');
            $month = (int) Carbon::parse($disbDate)->format('m');
            $disbNumber = $this->allocateDisbursementNumber($organizationId, $year, $month);

            $disbursement = PayrollDisbursement::create([
                'organization_id' => $organizationId,
                'disbursement_number' => $disbNumber,
                'payroll_run_id' => $run->id,
                'bank_account_id' => $bankAccount->id,
                'disbursement_date' => $disbDate,
                'payment_method' => $paymentMethod,
                'total_amount' => $totalAmount->getAmount(),
                'reference_no' => isset($data['reference_no']) ? trim((string) $data['reference_no']) : null,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'status' => ! empty($data['submit'])
                    ? PayrollDisbursementStatus::PENDING_APPROVAL
                    : PayrollDisbursementStatus::DRAFT,
                'idempotency_key' => $idemKey,
                'created_by' => $maker->id,
            ]);

            foreach ($resolvedLines as $line) {
                PayrollDisbursementItem::create([
                    'organization_id' => $organizationId,
                    'payroll_disbursement_id' => $disbursement->id,
                    'payroll_run_item_id' => $line['run_item']->id,
                    'amount' => $line['amount']->getAmount(),
                ]);
            }

            AuditService::log(
                action: 'PAYROLL_DISBURSEMENT_DRAFT_CREATED',
                modelType: PayrollDisbursement::class,
                modelId: $disbursement->id,
                newValues: $disbursement->toArray(),
                userId: $maker->id,
                organizationId: $organizationId
            );

            return $disbursement->fresh(['payrollRun', 'bankAccount', 'items.runItem.staffProfile', 'creator']);
        });
    }

    /**
     * Maker-Checker approves a disbursement and posts Dr 2300 / Cr 11xx via JournalPostingService.
     */
    public function approveAndPost(PayrollDisbursement $disbursement, User $checker): PayrollDisbursement
    {
        return DB::transaction(function () use ($disbursement, $checker) {
            // Canonical lock order: fiscal_periods -> payroll_runs -> payroll_run_items -> payroll_disbursements
            $probe = PayrollDisbursement::withoutGlobalScopes()->where('id', $disbursement->id)->firstOrFail();
            $orgId = (int) $probe->organization_id;
            $this->ensureTenantAccess($orgId);

            if ((int) $checker->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Checker pencairan honor lintas organisasi ditolak.');
            }

            $this->fiscalPeriodService->ensureDateInOpenPeriod(
                $probe->disbursement_date->format('Y-m-d'),
                $orgId,
                lockForUpdate: true
            );

            $lockedRun = PayrollRun::withoutGlobalScopes()
                ->where('id', $probe->payroll_run_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRunItems = PayrollRunItem::withoutGlobalScopes()
                ->with('staffProfile')
                ->where('payroll_run_id', $lockedRun->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedDisb = PayrollDisbursement::withoutGlobalScopes()
                ->with('items')
                ->where('id', $probe->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Strict DEC-002 (no SUPER_ADMIN bypass)
            if ((int) $lockedDisb->created_by === (int) $checker->id) {
                throw new PayrollSelfApprovalException(
                    'Pembuat pengajuan pencairan honor tidak boleh menyetujui pencairannya sendiri (Maker-Checker DEC-002).'
                );
            }

            if (! in_array($lockedDisb->status, [PayrollDisbursementStatus::DRAFT, PayrollDisbursementStatus::PENDING_APPROVAL], true)) {
                throw new InvalidPayrollWorkflowException(
                    "Pencairan '{$lockedDisb->disbursement_number}' berstatus '{$lockedDisb->status->value}' dan tidak dapat diposting ulang."
                );
            }

            if (! in_array($lockedRun->status, [PayrollRunStatus::APPROVED, PayrollRunStatus::PARTIALLY_DISBURSED], true)) {
                throw new InvalidPayrollWorkflowException(
                    "Batch honor '{$lockedRun->run_number}' berstatus '{$lockedRun->status->value}' dan belum/sudah selesai dicairkan."
                );
            }

            $acc2300 = Account::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('code', '2300')
                ->first();

            if (! $acc2300) {
                throw new InvalidPayrollWorkflowException("Akun kewajiban '2300' (Utang Honor Staff) tidak tersedia.");
            }

            $bankAccount = BankAccount::withoutGlobalScopes()->where('id', $lockedDisb->bank_account_id)->firstOrFail();
            $bankCoa = $this->accountMappingResolver->resolveBankAccount($bankAccount, $orgId);

            $journalLines = [];
            $runningSum = Money::zero();

            foreach ($lockedDisb->items as $dItem) {
                $runItem = $lockedRunItems->get($dItem->payroll_run_item_id);
                if (! $runItem) {
                    throw new InvalidPayrollWorkflowException("Item slip #{$dItem->payroll_run_item_id} tidak ditemukan pada batch.");
                }

                $amt = Money::of((string) $dItem->amount);
                $remaining = Money::of((string) $runItem->net_payable_amount)
                    ->subtract(Money::of((string) $runItem->disbursed_amount));

                if ($amt->isGreaterThan($remaining)) {
                    throw new InvalidPayrollWorkflowException(
                        "Konflik saldo cair pada slip {$runItem->slip_number}: pengajuan Rp {$amt->getAmount()} melebihi sisa utang Rp {$remaining->getAmount()}."
                    );
                }

                $staffName = $runItem->staffProfile?->full_name ?? "Staff #{$runItem->staff_profile_id}";
                $journalLines[] = [
                    'account_id' => $acc2300->id,
                    'debit' => $amt->getAmount(),
                    'credit' => '0.00',
                    'counterparty_id' => $runItem->staffProfile?->counterparty_id,
                    'description' => "Pelunasan Utang Honor {$staffName} ({$runItem->slip_number})",
                ];

                $runningSum = $runningSum->add($amt);
            }

            if (bccomp($runningSum->getAmount(), (string) $lockedDisb->total_amount, 2) !== 0) {
                throw new InvalidPayrollWorkflowException('Total rincian item pencairan tidak cocok dengan header total pencairan.');
            }

            $journalLines[] = [
                'account_id' => $bankCoa->id,
                'debit' => '0.00',
                'credit' => $runningSum->getAmount(),
                'bank_account_id' => $bankAccount->id,
                'description' => "Pencairan Honor {$lockedRun->run_number} ({$lockedDisb->disbursement_number})",
            ];

            $makerUser = $lockedDisb->created_by
                ? User::query()->where('id', $lockedDisb->created_by)->firstOrFail()
                : $checker;

            $draftJournal = $this->journalPostingService->createDraft([
                'organization_id' => $orgId,
                'entry_date' => $lockedDisb->disbursement_date->format('Y-m-d'),
                'entry_type' => JournalEntry::TYPE_PAYMENT,
                'reference' => $lockedDisb->disbursement_number,
                'description' => "Pencairan Honor Staff - {$lockedRun->run_number} ({$lockedDisb->disbursement_number})",
                'lines' => $journalLines,
            ], $makerUser);

            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $draftJournal->id,
                'source_type' => JournalEntrySource::TYPE_PAYROLL_DISBURSEMENT,
                'source_id' => $lockedDisb->id,
                'business_transaction_id' => null,
                'leg_role' => JournalEntrySource::ROLE_PRIMARY,
            ]);

            $postedJournal = $this->journalPostingService->post($draftJournal, $checker);

            foreach ($lockedDisb->items as $dItem) {
                $runItem = $lockedRunItems->get($dItem->payroll_run_item_id);
                $newDisbursed = Money::of((string) $runItem->disbursed_amount)
                    ->add(Money::of((string) $dItem->amount));
                $netPayable = Money::of((string) $runItem->net_payable_amount);

                $runItem->update([
                    'disbursed_amount' => $newDisbursed->getAmount(),
                    'payment_status' => $newDisbursed->equals($netPayable)
                        ? PayrollPaymentStatus::PAID
                        : PayrollPaymentStatus::PARTIAL,
                ]);
            }

            $totalRunDisbursed = Money::zero();
            foreach ($lockedRunItems as $rItem) {
                $totalRunDisbursed = $totalRunDisbursed->add(Money::of((string) $rItem->fresh()->disbursed_amount));
            }
            $totalRunPayable = Money::of((string) $lockedRun->total_net_payable);

            $lockedRun->update([
                'total_disbursed_amount' => $totalRunDisbursed->getAmount(),
                'status' => $totalRunDisbursed->equals($totalRunPayable)
                    ? PayrollRunStatus::DISBURSED
                    : PayrollRunStatus::PARTIALLY_DISBURSED,
            ]);

            $lockedDisb->update([
                'status' => PayrollDisbursementStatus::POSTED,
                'journal_entry_id' => $postedJournal->id,
                'approved_by' => $checker->id,
                'approved_at' => now(),
            ]);

            AuditService::log(
                action: 'PAYROLL_DISBURSEMENT_POSTED',
                modelType: PayrollDisbursement::class,
                modelId: $lockedDisb->id,
                newValues: [
                    'total_amount' => $lockedDisb->total_amount,
                    'journal_entry_id' => $postedJournal->id,
                    'run_status' => $lockedRun->fresh()->status->value,
                ],
                userId: $checker->id,
                organizationId: $orgId
            );

            return $lockedDisb->fresh(['payrollRun', 'bankAccount', 'journalEntry.lines', 'items.runItem.staffProfile', 'creator', 'approver']);
        });
    }

    /**
     * Links an already-posted PayrollDisbursement to an unposted OUT bank mutation
     * (BusinessTransaction) so the imported BRI bank statement cannot double-post
     * Dr 5110 / Cr 11xx a second time while remaining fully reconcilable in Phase 10.
     */
    public function linkBankTransaction(
        PayrollDisbursement $disbursement,
        BusinessTransaction $businessTransaction,
        User $actor
    ): PayrollDisbursement {
        return DB::transaction(function () use ($disbursement, $businessTransaction, $actor) {
            $lockedDisb = PayrollDisbursement::withoutGlobalScopes()
                ->where('id', $disbursement->id)
                ->lockForUpdate()
                ->firstOrFail();

            $orgId = (int) $lockedDisb->organization_id;
            $this->ensureTenantAccess($orgId);

            $lockedBt = BusinessTransaction::withoutGlobalScopes()
                ->with('bankTransaction')
                ->where('id', $businessTransaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedBt->organization_id !== $orgId || (int) $actor->organization_id !== $orgId) {
                throw new CrossTenantViolationException('Penautan mutasi bank lintas organisasi ditolak.');
            }

            if ($lockedDisb->status !== PayrollDisbursementStatus::POSTED || ! $lockedDisb->journal_entry_id) {
                throw new InvalidPayrollWorkflowException('Hanya pencairan honor yang sudah berstatus posted yang dapat ditautkan ke mutasi rekening koran.');
            }

            if ($lockedDisb->matched_business_transaction_id !== null) {
                throw new InvalidPayrollWorkflowException("Pencairan '{$lockedDisb->disbursement_number}' sudah tertaut ke mutasi bank lain.");
            }

            if ($lockedBt->status === 'posted' || $lockedBt->posted_journal_entry_id !== null) {
                throw new InvalidPayrollWorkflowException(
                    "Mutasi '{$lockedBt->transaction_number}' sudah terposting dan tidak dapat ditautkan ulang."
                );
            }

            if (strtoupper((string) $lockedBt->direction) !== 'OUT') {
                throw new InvalidPayrollWorkflowException('Hanya mutasi kas/bank keluar (direction = OUT) yang dapat ditautkan ke pencairan honor.');
            }

            if (bccomp((string) $lockedBt->amount, (string) $lockedDisb->total_amount, 2) !== 0) {
                throw new InvalidPayrollWorkflowException(
                    "Nominal mutasi bank (Rp {$lockedBt->amount}) tidak sama dengan total pencairan (Rp {$lockedDisb->total_amount})."
                );
            }

            if ($lockedBt->bankTransaction && (int) $lockedBt->bankTransaction->bank_account_id !== (int) $lockedDisb->bank_account_id) {
                throw new InvalidPayrollWorkflowException('Rekening bank pada mutasi koran berbeda dengan rekening pencairan honor.');
            }

            $alreadyLinked = PayrollDisbursement::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('matched_business_transaction_id', $lockedBt->id)
                ->exists();

            if ($alreadyLinked) {
                throw new InvalidPayrollWorkflowException("Mutasi '{$lockedBt->transaction_number}' sudah ditautkan ke pencairan honor lain.");
            }

            $lockedDisb->update([
                'matched_business_transaction_id' => $lockedBt->id,
            ]);

            $lockedBt->update([
                'status' => 'posted',
                'posted_journal_entry_id' => $lockedDisb->journal_entry_id,
                'posted_at' => now(),
                'posted_by' => $actor->id,
                'notes' => trim(($lockedBt->notes ? $lockedBt->notes.' | ' : '')."Tertaut ke Pencairan Honor {$lockedDisb->disbursement_number}"),
            ]);

            AuditService::log(
                action: 'PAYROLL_DISBURSEMENT_LINKED_BANK_TX',
                modelType: PayrollDisbursement::class,
                modelId: $lockedDisb->id,
                newValues: [
                    'matched_business_transaction_id' => $lockedBt->id,
                    'journal_entry_id' => $lockedDisb->journal_entry_id,
                ],
                userId: $actor->id,
                organizationId: $orgId
            );

            return $lockedDisb->fresh(['payrollRun', 'bankAccount', 'matchedBusinessTransaction', 'journalEntry']);
        });
    }

    private function allocateDisbursementNumber(int $organizationId, int $year, int $month): string
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(?, ?)', [$organizationId, 1850000 + ($year * 100) + $month]);
        }

        $prefix = sprintf('PCN-%04d%02d-', $year, $month);
        $last = PayrollDisbursement::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('disbursement_number', 'LIKE', "{$prefix}%")
            ->orderByDesc('disbursement_number')
            ->lockForUpdate()
            ->first();

        $seq = 1;
        if ($last) {
            $tail = substr($last->disbursement_number, strlen($prefix));
            if (is_numeric($tail)) {
                $seq = ((int) $tail) + 1;
            }
        }

        return sprintf('%s%03d', $prefix, $seq);
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException('Akses pencairan honor lintas organisasi ditolak.');
        }
    }
}
