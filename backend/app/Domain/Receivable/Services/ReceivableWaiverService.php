<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Accounting\Services\JournalPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Fund\Services\AllocationCalculationService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\WaiverStatus;
use App\Domain\Receivable\Exceptions\InactiveActorException;
use App\Domain\Receivable\Exceptions\InsufficientOutstandingAmountException;
use App\Domain\Receivable\Exceptions\InvalidWaiverStateException;
use App\Domain\Receivable\Exceptions\InvoiceNotEligibleForPaymentException;
use App\Domain\Receivable\Exceptions\WaiverNotFoundException;
use App\Domain\Receivable\Exceptions\WaiverSelfApprovalException;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\ReceivableWaiver;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Authorized Debt Waiver / Pembebasan Piutang Service (RSK-09, AD-02, Scenario 9).
 *
 * Enforces:
 * - Mandatory legal basis document (SK Pimpinan Cabang / Berita Acara Pleno)
 * - Strict Maker-Checker Segregation of Duties (proposed_by != approved_by, NO SuperAdmin bypass)
 * - Fiscal Period Lock (with FOR UPDATE row lock against TOCTOU)
 * - Single Accounting Core GL posting (Dr 5100 Beban Operasional / Bantuan Sosial, Cr 1210 Piutang Madrasah)
 * - Append-only subledger WAIVER mutation keeping GL 1210 == Subledger at exact 0.00 variance
 */
class ReceivableWaiverService
{
    public function __construct(
        protected JournalPostingService $postingService,
        protected FiscalPeriodService $fiscalPeriodService,
        protected ReceivableSubledgerService $subledgerService
    ) {}

    /**
     * Lists waivers for a specific receivable within the active organization.
     */
    public function listForReceivable(int $organizationId, int $receivableId): Collection
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk daftar pembebasan piutang organisasi #{$organizationId}."
            );
        }

        $receivable = Receivable::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->find($receivableId);

        if (! $receivable) {
            throw new InvalidArgumentException("Tagihan / Invoice #{$receivableId} tidak ditemukan pada organisasi aktif.");
        }

        return ReceivableWaiver::withoutGlobalScopes()
            ->with(['expenseAccount:id,code,name', 'proposer:id,name', 'approver:id,name', 'rejector:id,name', 'journalEntry:id,entry_number,entry_date,status'])
            ->where('organization_id', $organizationId)
            ->where('receivable_id', $receivableId)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Proposes an authorized receivable waiver (Maker step — status = pending, zero GL impact).
     */
    public function propose(
        int $receivableId,
        string $waiverAmount,
        string $waiverReason,
        string $legalBasisDocument,
        User $proposer,
        ?string $waiverDate = null,
        ?int $expenseAccountId = null
    ): ReceivableWaiver {
        return DB::transaction(function () use (
            $receivableId,
            $waiverAmount,
            $waiverReason,
            $legalBasisDocument,
            $proposer,
            $waiverDate,
            $expenseAccountId
        ) {
            $invoice = Receivable::withoutGlobalScopes()
                ->where('id', $receivableId)
                ->lockForUpdate()
                ->first();

            if (! $invoice) {
                throw new InvalidArgumentException("Tagihan / Invoice #{$receivableId} tidak ditemukan.");
            }

            $orgId = (int) $invoice->organization_id;
            $this->assertTenantAndActiveActor($proposer, $orgId);

            if (trim($waiverReason) === '') {
                throw new InvalidArgumentException('Alasan pembebasan piutang (waiver_reason) wajib diisi.');
            }

            if (trim($legalBasisDocument) === '') {
                throw new InvalidArgumentException('Nomor SK / Berita Acara dasar hukum pembebasan piutang (legal_basis_document) wajib diisi.');
            }

            $this->assertInvoiceEligibleForWaiver($invoice);

            $requested = Money::of($waiverAmount);
            if (! $requested->isPositive()) {
                throw new InvalidArgumentException('Nominal pembebasan piutang harus lebih besar dari Rp 0,00.');
            }

            $outstanding = Money::of($invoice->outstanding_amount);
            if ($requested->isGreaterThan($outstanding)) {
                throw new InsufficientOutstandingAmountException(
                    $requested->getAmount(),
                    $outstanding->getAmount(),
                    $invoice->receivable_number
                );
            }

            // Ensure cumulative pending waivers + new proposal do not exceed current outstanding balance
            $existingPendingSum = '0.00';
            $pendingWaivers = ReceivableWaiver::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('receivable_id', $invoice->id)
                ->where('status', WaiverStatus::PENDING->value)
                ->lockForUpdate()
                ->get();

            foreach ($pendingWaivers as $pw) {
                $existingPendingSum = bcadd($existingPendingSum, (string) $pw->waiver_amount, 2);
            }

            $projectedPendingTotal = Money::of(bcadd($existingPendingSum, $requested->getAmount(), 2));
            if ($projectedPendingTotal->isGreaterThan($outstanding)) {
                throw new InsufficientOutstandingAmountException(
                    $projectedPendingTotal->getAmount(),
                    $outstanding->getAmount(),
                    $invoice->receivable_number
                );
            }

            $expenseAccount = $this->resolveExpenseAccount($orgId, $expenseAccountId);
            $effectiveDate = $waiverDate ?? now()->format('Y-m-d');
            $waiverNumber = $this->generateWaiverNumber($orgId, $effectiveDate);

            $waiver = ReceivableWaiver::create([
                'organization_id' => $orgId,
                'receivable_id' => $invoice->id,
                'waiver_number' => $waiverNumber,
                'waiver_date' => $effectiveDate,
                'waiver_amount' => $requested->getAmount(),
                'waiver_reason' => trim($waiverReason),
                'legal_basis_document' => trim($legalBasisDocument),
                'expense_account_id' => $expenseAccount->id,
                'status' => WaiverStatus::PENDING,
                'proposed_by' => $proposer->id,
            ]);

            AuditService::log(
                action: 'RECEIVABLE_WAIVER_PROPOSED',
                modelType: ReceivableWaiver::class,
                modelId: $waiver->id,
                newValues: $waiver->toArray(),
                notes: "Usulan pembebasan piutang {$waiver->waiver_number} sebesar Rp {$requested->getAmount()} untuk {$invoice->receivable_number} (SK: {$waiver->legal_basis_document})",
                userId: $proposer->id,
                organizationId: $orgId
            );

            return $waiver->fresh(['receivable', 'expenseAccount', 'proposer']);
        });
    }

    /**
     * Approves a pending receivable waiver (Checker step — DEC-002 enforced with ZERO SuperAdmin bypass).
     * Posts Dr 5100 (Expense) / Cr 1210 (Piutang Madrasah) via Single Accounting Core,
     * appends WAIVER entry to receivable_ledger_entries, and updates receivable balance & status.
     */
    public function approve(int $waiverId, User $approver, ?string $postingDate = null): ReceivableWaiver
    {
        return DB::transaction(function () use ($waiverId, $approver, $postingDate) {
            $probe = ReceivableWaiver::withoutGlobalScopes()->find($waiverId);
            if (! $probe) {
                throw new WaiverNotFoundException($waiverId);
            }

            $orgId = (int) $probe->organization_id;
            $this->assertTenantAndActiveActor($approver, $orgId);

            $effectiveDate = $postingDate ?? $probe->waiver_date->format('Y-m-d');

            // Canonical Lock Order: Level 0 (fiscal_periods) -> Level 2 (receivables) -> Level 3 (receivable_waivers) -> Level 5 (subledger) -> Level 6 (allocation_entitlements)
            $this->fiscalPeriodService->ensureDateInOpenPeriod($effectiveDate, $orgId, lockForUpdate: true);

            $invoice = Receivable::withoutGlobalScopes()
                ->with(['counterparty', 'items.billingType.receivableAccount'])
                ->where('id', $probe->receivable_id)
                ->lockForUpdate()
                ->firstOrFail();

            $waiver = ReceivableWaiver::withoutGlobalScopes()
                ->where('id', $waiverId)
                ->lockForUpdate()
                ->firstOrFail();

            // Strict Maker-Checker (DEC-002): fail-closed on null proposed_by; ZERO SuperAdmin bypass
            if ($waiver->proposed_by === null) {
                throw new InactiveActorException(
                    "Identitas pengusul pembebasan piutang {$waiver->waiver_number} (proposed_by) tidak tersedia; persetujuan ditolak (DEC-002)."
                );
            }

            if ((int) $waiver->proposed_by === (int) $approver->id) {
                throw new WaiverSelfApprovalException($approver->id);
            }

            if (! $waiver->isPending()) {
                throw new InvalidWaiverStateException(
                    "Usulan pembebasan piutang {$waiver->waiver_number} berstatus '{$waiver->status->value}' dan tidak dapat disetujui."
                );
            }

            if (empty(trim((string) $waiver->legal_basis_document))) {
                throw new InvalidWaiverStateException(
                    "Usulan pembebasan piutang {$waiver->waiver_number} tidak memiliki dokumen dasar hukum (SK/Berita Acara) yang sah."
                );
            }

            $this->assertInvoiceEligibleForWaiver($invoice);

            $waiverMoney = Money::of($waiver->waiver_amount);
            $outstanding = Money::of($invoice->outstanding_amount);
            if ($waiverMoney->isGreaterThan($outstanding)) {
                throw new InsufficientOutstandingAmountException(
                    $waiverMoney->getAmount(),
                    $outstanding->getAmount(),
                    $invoice->receivable_number
                );
            }

            // Level 5 lock: receivable_ledger_entries
            $this->subledgerService->lockLatestEntry($orgId, (int) $invoice->counterparty_id);

            $expenseAccount = $this->resolveExpenseAccount($orgId, $waiver->expense_account_id);
            $receivableAccount = $this->resolveReceivableAccountForInvoice($invoice, $orgId);

            // Draft maker MUST be the original proposer so JournalPostingService also upholds Maker-Checker
            $draftMaker = User::find($waiver->proposed_by) ?? $approver;
            $amountStr = $waiverMoney->getAmount();
            $counterpartyName = $invoice->counterparty?->name ?? "Counterparty #{$invoice->counterparty_id}";

            $journalDraft = $this->postingService->createDraft([
                'organization_id' => $orgId,
                'entry_date' => $effectiveDate,
                'entry_type' => JournalEntry::TYPE_ADJUSTMENT,
                'reference' => $waiver->waiver_number,
                'description' => "Pemutihan Piutang {$waiver->legal_basis_document} — {$counterpartyName} ({$invoice->receivable_number})",
                'lines' => [
                    [
                        'account_id' => $expenseAccount->id,
                        'line_number' => 1,
                        'debit' => $amountStr,
                        'credit' => '0.00',
                        'description' => "Beban pembebasan piutang {$waiver->waiver_number} ({$waiver->legal_basis_document})",
                        'counterparty_id' => $invoice->counterparty_id,
                    ],
                    [
                        'account_id' => $receivableAccount->id,
                        'line_number' => 2,
                        'debit' => '0.00',
                        'credit' => $amountStr,
                        'description' => "Penghapusan piutang tagihan {$invoice->receivable_number} ({$waiver->waiver_number})",
                        'receivable_id' => $invoice->id,
                        'counterparty_id' => $invoice->counterparty_id,
                    ],
                ],
            ], $draftMaker);

            $postedJournal = $this->postingService->post($journalDraft, $approver);

            JournalEntrySource::create([
                'organization_id' => $orgId,
                'journal_entry_id' => $postedJournal->id,
                'source_type' => 'receivable_waiver',
                'source_id' => $waiver->id,
                'business_transaction_id' => null,
                'leg_role' => JournalEntrySource::ROLE_PRIMARY,
            ]);

            // Append immutable WAIVER credit entry to receivable_ledger_entries
            $this->subledgerService->recordWaiver(
                invoice: $invoice,
                amount: $amountStr,
                waiverDate: $effectiveDate,
                waiverNumber: $waiver->waiver_number,
                legalBasisDocument: (string) $waiver->legal_basis_document,
                journalEntryId: $postedJournal->id,
                actor: $approver,
                waiverId: $waiver->id
            );

            // Deterministically update Receivable balances & status maintaining:
            // original_amount = outstanding_amount + paid_amount + waived_amount
            $paid = Money::of($invoice->paid_amount);
            $newWaived = Money::of($invoice->waived_amount ?? '0.00')->add($waiverMoney);
            $newOutstanding = Money::of($invoice->original_amount)->subtract($paid)->subtract($newWaived);

            if ($newOutstanding->isNegative()) {
                throw new InsufficientOutstandingAmountException(
                    $amountStr,
                    $outstanding->getAmount(),
                    $invoice->receivable_number
                );
            }

            $invoice->waived_amount = $newWaived->getAmount();
            $invoice->outstanding_amount = $newOutstanding->getAmount();

            if ($newOutstanding->isZero()) {
                $invoice->status = $paid->isZero()
                    ? InvoiceStatus::REVERSED
                    : InvoiceStatus::PAID;
            }
            $invoice->save();

            // P21.3 Full-Settlement Gate: release waiting entitlements ONLY when waiver completes PAID settlement
            // (full write-off with paid_amount == 0 transitions to REVERSED and never releases entitlement gates)
            if ($invoice->status === InvoiceStatus::PAID) {
                app(AllocationCalculationService::class)
                    ->releaseGatesForPaidReceivable((int) $invoice->id, $orgId);
            }

            $waiver->waiver_date = $effectiveDate;
            $waiver->status = WaiverStatus::APPROVED;
            $waiver->approved_by = $approver->id;
            $waiver->approved_at = now();
            $waiver->journal_entry_id = $postedJournal->id;
            $waiver->save();

            AuditService::log(
                action: 'RECEIVABLE_WAIVER_APPROVED',
                modelType: ReceivableWaiver::class,
                modelId: $waiver->id,
                newValues: array_merge($waiver->toArray(), [
                    'invoice_status' => $invoice->status->value,
                    'invoice_waived_amount' => $invoice->waived_amount,
                    'invoice_outstanding_amount' => $invoice->outstanding_amount,
                    'journal_entry_number' => $postedJournal->entry_number,
                ]),
                notes: "Pembebasan piutang {$waiver->waiver_number} sebesar Rp {$amountStr} disetujui dan diposting ke Jurnal {$postedJournal->entry_number}",
                userId: $approver->id,
                organizationId: $orgId
            );

            return $waiver->fresh(['receivable', 'expenseAccount', 'proposer', 'approver', 'journalEntry']);
        });
    }

    /**
     * Rejects a pending receivable waiver with an explicit audit reason (zero GL/subledger impact).
     */
    public function reject(int $waiverId, string $reason, User $rejector): ReceivableWaiver
    {
        return DB::transaction(function () use ($waiverId, $reason, $rejector) {
            $waiver = ReceivableWaiver::withoutGlobalScopes()
                ->where('id', $waiverId)
                ->lockForUpdate()
                ->first();

            if (! $waiver) {
                throw new WaiverNotFoundException($waiverId);
            }

            $orgId = (int) $waiver->organization_id;
            $this->assertTenantAndActiveActor($rejector, $orgId);

            if (trim($reason) === '') {
                throw new InvalidArgumentException('Alasan penolakan pembebasan piutang wajib diisi.');
            }

            if ($waiver->proposed_by === null) {
                throw new InactiveActorException(
                    "Identitas pengusul pembebasan piutang {$waiver->waiver_number} (proposed_by) tidak tersedia."
                );
            }

            if ((int) $waiver->proposed_by === (int) $rejector->id) {
                throw new WaiverSelfApprovalException($rejector->id);
            }

            if (! $waiver->isPending()) {
                throw new InvalidWaiverStateException(
                    "Usulan pembebasan piutang {$waiver->waiver_number} berstatus '{$waiver->status->value}' dan tidak dapat ditolak."
                );
            }

            $waiver->status = WaiverStatus::REJECTED;
            $waiver->rejected_by = $rejector->id;
            $waiver->rejected_at = now();
            $waiver->rejection_reason = trim($reason);
            $waiver->save();

            AuditService::log(
                action: 'RECEIVABLE_WAIVER_REJECTED',
                modelType: ReceivableWaiver::class,
                modelId: $waiver->id,
                newValues: $waiver->toArray(),
                notes: "Usulan pembebasan piutang {$waiver->waiver_number} ditolak: {$waiver->rejection_reason}",
                userId: $rejector->id,
                organizationId: $orgId
            );

            return $waiver->fresh(['receivable', 'expenseAccount', 'proposer', 'rejector']);
        });
    }

    private function assertInvoiceEligibleForWaiver(Receivable $invoice): void
    {
        $eligibleStatuses = [
            InvoiceStatus::ISSUED,
            InvoiceStatus::PARTIALLY_PAID,
            InvoiceStatus::OVERDUE,
            InvoiceStatus::OUTSTANDING,
        ];

        if (! in_array($invoice->status, $eligibleStatuses, true)) {
            throw new InvoiceNotEligibleForPaymentException(
                $invoice->receivable_number,
                "Status invoice adalah '{$invoice->status->value}', tidak dapat diajukan pembebasan piutang."
            );
        }

        if (! Money::of($invoice->outstanding_amount)->isPositive()) {
            throw new InvoiceNotEligibleForPaymentException(
                $invoice->receivable_number,
                'Saldo piutang tagihan sudah Rp 0,00.'
            );
        }
    }

    private function resolveExpenseAccount(int $organizationId, ?int $expenseAccountId): Account
    {
        if ($expenseAccountId !== null) {
            $account = Account::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('id', $expenseAccountId)
                ->first();

            if (! $account) {
                throw new InvalidArgumentException("Akun beban #{$expenseAccountId} tidak ditemukan pada organisasi #{$organizationId}.");
            }

            if (! $account->is_active || ! $account->is_postable || $account->account_type !== Account::TYPE_EXPENSE) {
                throw new InvalidArgumentException(
                    "Akun '{$account->code} - {$account->name}' harus bertipe beban (expense), aktif, dan postable."
                );
            }

            return $account;
        }

        $defaultAccount = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', '5100')
            ->where('is_active', true)
            ->where('is_postable', true)
            ->first();

        if (! $defaultAccount) {
            $defaultAccount = Account::withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('account_type', Account::TYPE_EXPENSE)
                ->where('is_active', true)
                ->where('is_postable', true)
                ->orderBy('code')
                ->first();
        }

        if (! $defaultAccount) {
            throw new InvalidArgumentException(
                "Tidak ditemukan akun beban (5100) yang aktif dan postable pada organisasi #{$organizationId}."
            );
        }

        return $defaultAccount;
    }

    private function resolveReceivableAccountForInvoice(Receivable $invoice, int $organizationId): Account
    {
        $firstItemAccount = $invoice->items->first()?->billingType?->receivableAccount;
        if (
            $firstItemAccount
            && (int) $firstItemAccount->organization_id === $organizationId
            && $firstItemAccount->is_active
            && $firstItemAccount->is_postable
        ) {
            return $firstItemAccount;
        }

        $acc1210 = Account::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', '1210')
            ->where('is_active', true)
            ->where('is_postable', true)
            ->first();

        if (! $acc1210) {
            throw new InvalidArgumentException(
                "Akun Piutang Madrasah (1210) aktif & postable tidak ditemukan pada organisasi #{$organizationId}."
            );
        }

        return $acc1210;
    }

    private function generateWaiverNumber(int $organizationId, string $waiverDate): string
    {
        $carbon = Carbon::parse($waiverDate);
        $year = $carbon->format('Y');
        $month = $carbon->format('m');
        $prefix = "WVR/LPM/{$organizationId}/{$year}/{$month}/";

        $last = ReceivableWaiver::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('waiver_number', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        $nextSeq = 1;
        if ($last) {
            $parts = explode('/', $last->waiver_number);
            $lastNum = (int) end($parts);
            $nextSeq = $lastNum + 1;
        }

        return $prefix.str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }

    private function assertTenantAndActiveActor(User $actor, int $organizationId): void
    {
        if (! $actor->is_active) {
            throw new InactiveActorException("Pengguna #{$actor->id} berstatus tidak aktif dan dilarang melakukan operasi pembebasan piutang.");
        }

        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk pembebasan piutang organisasi #{$organizationId}."
            );
        }

        if (! $actor->isSuperAdmin() && (int) $actor->organization_id !== $organizationId) {
            throw new CrossTenantViolationException(
                "Pengguna #{$actor->id} tidak memiliki akses ke organisasi #{$organizationId}."
            );
        }
    }
}
