<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\DTOs\AutoPostEvaluationResult;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Enums\FundMatchStatus;
use App\Domain\Fund\Models\Fund;
use App\Domain\Fund\Models\FundAllocation;
use App\Domain\Fund\Models\FundRealization;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableMatchStatus;
use App\Domain\Receivable\Models\PaymentReceipt;
use App\Domain\Receivable\Models\Receivable;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AutoPostEligibilityPolicy
{
    /**
     * Deterministically evaluates whether a BusinessTransaction is eligible for automated posting
     * against all 11 gates, security invariants, and domain boundaries.
     */
    public function evaluate(BusinessTransaction $transaction): AutoPostEvaluationResult
    {
        $orgId = (int) $transaction->organization_id;

        // 1. Transaction Posting Lifecycle Guard
        if ($transaction->isPosted() || $transaction->posted_journal_entry_id !== null) {
            return AutoPostEvaluationResult::alreadyPosted(
                $transaction->id,
                $transaction->posted_journal_entry_id
            );
        }

        if ($transaction->isRejected() || $transaction->status === 'rejected') {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'TRANSACTION_REJECTED',
                "BusinessTransaction {$transaction->transaction_number} is rejected and cannot be auto-posted."
            );
        }

        // 2. Classification State Guard
        $isClassified = $transaction->classification_status === ClassificationStatus::CLASSIFIED
            || (is_string($transaction->classification_status) && strtolower($transaction->classification_status) === 'classified');

        if (! $isClassified) {
            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'NOT_CLASSIFIED',
                "Transaction status is not CLASSIFIED (current: {$transaction->classification_status?->value})."
            );
        }

        if (! $transaction->auto_post_eligible) {
            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'AUTO_POST_NOT_ELIGIBLE',
                "Transaction auto_post_eligible flag is false for {$transaction->transaction_number}."
            );
        }

        // 3. Domain Boundary Guards
        if ($transaction->transaction_type === 'RECEIVABLE_PAYMENT') {
            $receivableFailure = $this->evaluateReceivablePaymentGate($transaction, $orgId);
            if ($receivableFailure !== null) {
                return $receivableFailure;
            }
        }

        if ($transaction->transaction_type === 'ALLOCATION_DISBURSEMENT') {
            $fundFailure = $this->evaluateAllocationDisbursementGate($transaction, $orgId);
            if ($fundFailure !== null) {
                return $fundFailure;
            }
        }

        if ($transaction->transaction_type === 'UNAPPLIED_CASH') {
            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'UNAPPLIED_CASH_BLOCKED',
                'Automated posting for UNAPPLIED_CASH is prohibited. Requires Human Review.'
            );
        }

        if ($transaction->transaction_type === 'BANK_TRANSFER') {
            if ($transaction->transfer_pairing_status === 'PAIRING_AMBIGUOUS') {
                return AutoPostEvaluationResult::requiresHumanReview(
                    $transaction->id,
                    'TRANSFER_PAIRING_AMBIGUOUS',
                    'Bank transfer has ambiguous twin pairings. Routed to Transfer Review Queue.'
                );
            }
            if ($transaction->transfer_pairing_status !== 'PAIRED') {
                return AutoPostEvaluationResult::requiresHumanReview(
                    $transaction->id,
                    'TRANSFER_UNPAIRED',
                    "Bank transfer pairing status is '{$transaction->transfer_pairing_status}' (must be PAIRED)."
                );
            }
        }

        // 4. Positive Amount Guard
        $txAmount = Money::of($transaction->amount);
        if (! $txAmount->isPositive()) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'NON_POSITIVE_AMOUNT',
                'Transaction amount must be strictly positive.'
            );
        }

        // 5. Rule Identification & Governance
        $ruleId = $transaction->rule_snapshot['rule_id'] ?? null;
        if (! $ruleId) {
            // Check target category rule if available
            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'RULE_NOT_IDENTIFIED',
                'No classification rule snapshot or identifier associated with this transaction.'
            );
        }

        $rule = ClassificationRule::withoutGlobalScopes()
            ->where('id', $ruleId)
            ->first();

        if (! $rule) {
            return AutoPostEvaluationResult::permanentFailure(
                $transaction->id,
                'RULE_NOT_FOUND',
                "ClassificationRule #{$ruleId} does not exist in the database.",
                $ruleId
            );
        }

        if ((int) $rule->organization_id !== $orgId) {
            return AutoPostEvaluationResult::permanentFailure(
                $transaction->id,
                'TENANT_MISMATCH',
                "ClassificationRule #{$ruleId} belongs to organization {$rule->organization_id}, expected {$orgId}.",
                $ruleId
            );
        }

        if (! $rule->is_active) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'RULE_INACTIVE',
                "ClassificationRule #{$ruleId} is inactive / revoked.",
                $ruleId
            );
        }

        if (! $rule->approved_by || ! $rule->approved_at) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'RULE_NOT_APPROVED',
                "ClassificationRule #{$ruleId} has not been approved.",
                $ruleId
            );
        }

        $approver = User::withoutGlobalScopes()->find($rule->approved_by);
        if (! $approver || ! $approver->is_active) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'RULE_APPROVER_INACTIVE',
                "Rule Approver #{$rule->approved_by} is inactive or does not exist.",
                $ruleId
            );
        }

        $hasApprovePermission = $approver->isSuperAdmin()
            || (method_exists($approver, 'hasPermissionTo') && ($approver->hasPermissionTo('journal.approve', 'sanctum') || $approver->hasPermissionTo('journal.approve')))
            || (method_exists($approver, 'can') && $approver->can('journal.approve'));

        if (! $hasApprovePermission) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'UNAUTHORIZED_RULE_APPROVER',
                "Rule Approver #{$approver->id} does not hold required 'journal.approve' permission.",
                $ruleId
            );
        }

        if (! $rule->auto_post) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'AUTO_POST_DISABLED',
                "ClassificationRule #{$ruleId} has auto_post set to false.",
                $ruleId
            );
        }

        $maxAutoPostAmount = Money::of($rule->max_auto_post_amount ?? '0.00');
        if (! $maxAutoPostAmount->isPositive()) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'ZERO_AUTO_POST_LIMIT',
                "ClassificationRule #{$ruleId} has max_auto_post_amount of 0.00 (disabled by default).",
                $ruleId
            );
        }

        if ($txAmount->isGreaterThan($maxAutoPostAmount)) {
            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'AMOUNT_EXCEEDS_THRESHOLD',
                "Transaction amount ({$txAmount->getAmount()}) exceeds rule max auto-post threshold ({$maxAutoPostAmount->getAmount()}).",
                $ruleId
            );
        }

        // 6. Effective Date Range Check
        $txDate = $transaction->transaction_date instanceof Carbon
            ? $transaction->transaction_date->format('Y-m-d')
            : (string) $transaction->transaction_date;

        if ($rule->effective_from) {
            $effFrom = $rule->effective_from instanceof Carbon
                ? $rule->effective_from->format('Y-m-d')
                : (string) $rule->effective_from;
            if ($txDate < $effFrom) {
                return AutoPostEvaluationResult::blocked(
                    $transaction->id,
                    'TRANSACTION_BEFORE_RULE_EFFECTIVE',
                    "Transaction date '{$txDate}' is before rule effective_from '{$effFrom}'.",
                    $ruleId
                );
            }
        }

        if ($rule->effective_to) {
            $effTo = $rule->effective_to instanceof Carbon
                ? $rule->effective_to->format('Y-m-d')
                : (string) $rule->effective_to;
            if ($txDate > $effTo) {
                return AutoPostEvaluationResult::blocked(
                    $transaction->id,
                    'RULE_EXPIRED',
                    "Transaction date '{$txDate}' is after rule effective_to '{$effTo}'.",
                    $ruleId
                );
            }
        }

        // 7. Rule Version Integrity Check
        if (isset($transaction->rule_snapshot['version']) && (int) $rule->version !== (int) $transaction->rule_snapshot['version']) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'RULE_VERSION_MISMATCH',
                "Rule version mismatch for Rule #{$ruleId}: expected {$transaction->rule_snapshot['version']}, database has {$rule->version}.",
                $ruleId
            );
        }

        // 8. Segregation of Duties (Maker-Checker Governance)
        // 8A: Rule Creator != Rule Approver
        if ($rule->created_by !== null && (int) $rule->created_by === (int) $rule->approved_by) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'SELF_APPROVED_RULE',
                "Rule Creator #{$rule->created_by} cannot approve their own rule.",
                $ruleId
            );
        }

        // 8B: Transaction Maker != Rule Approver
        // Check draft journal entry first
        $draft = $this->findLinkedDraft($transaction);
        $makerId = $draft?->created_by;

        if (! $makerId && $transaction->bank_transaction_id) {
            $bankTx = DB::table('bank_transactions')->where('id', $transaction->bank_transaction_id)->first();
            if ($bankTx && $bankTx->bank_import_id) {
                $import = DB::table('bank_imports')->where('id', $bankTx->bank_import_id)->first();
                $makerId = $import?->imported_by;
            }
        }

        if ($makerId && (int) $makerId === (int) $rule->approved_by) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'TRANSACTION_MAKER_IS_RULE_APPROVER',
                "Transaction Maker #{$makerId} cannot be the Rule Approver #{$rule->approved_by}.",
                $ruleId
            );
        }

        // 9. Fiscal Period Open & Lock Guard
        if ($transaction->is_period_locked) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'PERIOD_LOCKED',
                "Transaction #{$transaction->id} is period locked (is_period_locked = true).",
                $ruleId
            );
        }

        $fiscalPeriod = null;
        if ($transaction->fiscal_period_id) {
            $fiscalPeriod = FiscalPeriod::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('id', $transaction->fiscal_period_id)
                ->first();
        }

        if (! $fiscalPeriod) {
            $fiscalPeriod = FiscalPeriod::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->forDate($txDate)
                ->first();
        }

        if (! $fiscalPeriod || ! $fiscalPeriod->isOpen()) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'CLOSED_FISCAL_PERIOD',
                "Fiscal period is closed or inactive for date {$txDate}.",
                $ruleId
            );
        }

        // 10. Existing Draft Journal Verification (if present)
        if ($draft) {
            if ($draft->isPosted()) {
                return AutoPostEvaluationResult::alreadyPosted($transaction->id, $draft->id);
            }

            // Balanced verification
            $debitSum = DB::table('journal_lines')
                ->where('journal_entry_id', $draft->id)
                ->sum('debit');
            $creditSum = DB::table('journal_lines')
                ->where('journal_entry_id', $draft->id)
                ->sum('credit');

            $debitMoney = Money::of((string) $debitSum);
            $creditMoney = Money::of((string) $creditSum);

            if (! $debitMoney->isPositive() || ! $debitMoney->equals($creditMoney)) {
                return AutoPostEvaluationResult::blocked(
                    $transaction->id,
                    'UNBALANCED_JOURNAL_DRAFT',
                    "Linked journal draft #{$draft->id} is unbalanced (Dr: {$debitMoney->getAmount()}, Cr: {$creditMoney->getAmount()}).",
                    $ruleId,
                    ['journal_entry_id' => $draft->id]
                );
            }
        }

        // All 11 gates verified successfully!
        return AutoPostEvaluationResult::eligible(
            $transaction->id,
            $rule->id,
            $draft?->id,
            'Transaction deterministically satisfies all 11 auto-post gates.',
            ['rule_version' => $rule->version, 'rule_approver_id' => $rule->approved_by]
        );
    }

    /**
     * Query for candidate selection: Tenant-scoped, unposted, positive amount, non-blocked categories.
     */
    public function getEligibleCandidatesQuery(int $organizationId): Builder
    {
        return BusinessTransaction::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereNull('posted_journal_entry_id')
            ->whereIn('status', ['draft', 'approved'])
            ->where('auto_post_eligible', true)
            ->where('classification_status', 'classified')
            ->where('transaction_type', '!=', 'UNAPPLIED_CASH')
            ->where(function (Builder $query) {
                // RECEIVABLE_PAYMENT is only a candidate after deterministic EXACT_MATCH verification (P8.6)
                $query->where('transaction_type', '!=', 'RECEIVABLE_PAYMENT')
                    ->orWhere(function (Builder $recQuery) {
                        $recQuery->where('receivable_match_status', ReceivableMatchStatus::EXACT_MATCH->value)
                            ->whereNotNull('matched_receivable_id');
                    });
            })
            ->where(function (Builder $query) {
                // ALLOCATION_DISBURSEMENT is only a candidate after deterministic EXACT_MATCH verification (P9.6)
                $query->where('transaction_type', '!=', 'ALLOCATION_DISBURSEMENT')
                    ->orWhere(function (Builder $fundQuery) {
                        $fundQuery->where('fund_match_status', FundMatchStatus::EXACT_MATCH->value)
                            ->whereNotNull('matched_fund_allocation_id');
                    });
            })
            ->where(function (Builder $query) {
                // If bank transfer, only allow already paired ones
                $query->where('transaction_type', '!=', 'BANK_TRANSFER')
                    ->orWhere('transfer_pairing_status', 'PAIRED');
            })
            ->where('amount', '>', 0)
            ->whereNull('posting_error')
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc');
    }

    /**
     * Finds linked draft journal entry for a transaction.
     */
    public function findLinkedDraft(BusinessTransaction $transaction): ?JournalEntry
    {
        $orgId = (int) $transaction->organization_id;

        $source = JournalEntrySource::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('source_type', JournalEntrySource::TYPE_BUSINESS_TRANSACTION)
            ->where('source_id', $transaction->id)
            ->first();

        if ($source) {
            return JournalEntry::withoutGlobalScopes()
                ->where('id', $source->journal_entry_id)
                ->first();
        }

        return JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('business_transaction_id', $transaction->id)
            ->where('status', JournalEntry::STATUS_DRAFT)
            ->first();
    }

    /**
     * Evaluates deterministic P8.6 receivable subledger eligibility for RECEIVABLE_PAYMENT.
     * Returns null when all receivable invariants pass, or a blocking/review AutoPostEvaluationResult.
     */
    private function evaluateReceivablePaymentGate(BusinessTransaction $transaction, int $orgId): ?AutoPostEvaluationResult
    {
        $matchStatus = $transaction->receivable_match_status;

        if ($transaction->matched_receivable_id === null) {
            return match ($matchStatus) {
                ReceivableMatchStatus::AMBIGUOUS->value => AutoPostEvaluationResult::requiresHumanReview(
                    $transaction->id,
                    'RECEIVABLE_MATCH_AMBIGUOUS',
                    'Receivable payment match is ambiguous and requires human review.'
                ),
                ReceivableMatchStatus::PARTIAL_REQUIRES_REVIEW->value => AutoPostEvaluationResult::requiresHumanReview(
                    $transaction->id,
                    'RECEIVABLE_PARTIAL_REQUIRES_REVIEW',
                    'Partial receivable payment requires human review before allocation.'
                ),
                ReceivableMatchStatus::OVERPAYMENT_REQUIRES_REVIEW->value => AutoPostEvaluationResult::requiresHumanReview(
                    $transaction->id,
                    'RECEIVABLE_OVERPAYMENT_REQUIRES_REVIEW',
                    'Overpayment exceeds invoice outstanding balance and requires human review.'
                ),
                ReceivableMatchStatus::UNMATCHED->value => AutoPostEvaluationResult::requiresHumanReview(
                    $transaction->id,
                    'RECEIVABLE_UNMATCHED',
                    'Receivable payment has no matched invoice and requires human review.'
                ),
                default => AutoPostEvaluationResult::blocked(
                    $transaction->id,
                    'RECEIVABLE_PAYMENT_BLOCKED',
                    'Automated posting for RECEIVABLE_PAYMENT is strictly blocked without verified deterministic receivable match.'
                ),
            };
        }

        if ($matchStatus !== ReceivableMatchStatus::EXACT_MATCH->value) {
            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'RECEIVABLE_MATCH_NOT_EXACT',
                "Receivable payment match status is '{$matchStatus}' (must be EXACT_MATCH for automated posting)."
            );
        }

        $receivable = Receivable::withoutGlobalScopes()
            ->with(['counterparty'])
            ->find($transaction->matched_receivable_id);

        if (! $receivable) {
            return AutoPostEvaluationResult::permanentFailure(
                $transaction->id,
                'RECEIVABLE_NOT_FOUND',
                "Matched Receivable #{$transaction->matched_receivable_id} does not exist."
            );
        }

        if ((int) $receivable->organization_id !== $orgId) {
            return AutoPostEvaluationResult::permanentFailure(
                $transaction->id,
                'TENANT_MISMATCH',
                "Matched Receivable #{$receivable->id} belongs to organization {$receivable->organization_id}, expected {$orgId}."
            );
        }

        $eligibleStatuses = [
            InvoiceStatus::ISSUED,
            InvoiceStatus::PARTIALLY_PAID,
            InvoiceStatus::OVERDUE,
            InvoiceStatus::OUTSTANDING,
        ];
        if (! in_array($receivable->status, $eligibleStatuses, true)) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'RECEIVABLE_NOT_ELIGIBLE',
                "Matched Receivable {$receivable->receivable_number} has status '{$receivable->status->value}' and is not eligible for payment."
            );
        }

        if (! $receivable->counterparty || ! $receivable->counterparty->is_active || $receivable->counterparty->role !== Counterparty::ROLE_SCHOOL) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'RECEIVABLE_COUNTERPARTY_INVALID',
                "Matched Receivable {$receivable->receivable_number} does not belong to an active school counterparty."
            );
        }

        if ($transaction->counterparty_id !== null && (int) $transaction->counterparty_id !== (int) $receivable->counterparty_id) {
            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'RECEIVABLE_COUNTERPARTY_MISMATCH',
                "Transaction counterparty #{$transaction->counterparty_id} does not match invoice counterparty #{$receivable->counterparty_id}."
            );
        }

        $txAmount = Money::of($transaction->amount);
        $outstanding = Money::of($receivable->outstanding_amount);

        if (! $outstanding->isPositive()) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'RECEIVABLE_ALREADY_SETTLED',
                "Matched Receivable {$receivable->receivable_number} already has zero outstanding balance."
            );
        }

        if ($txAmount->isGreaterThan($outstanding)) {
            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'RECEIVABLE_OVERPAYMENT_REQUIRES_REVIEW',
                "Transaction amount ({$txAmount->getAmount()}) exceeds invoice outstanding ({$outstanding->getAmount()})."
            );
        }

        if ($txAmount->isLessThan($outstanding)) {
            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'RECEIVABLE_PARTIAL_REQUIRES_REVIEW',
                "Transaction amount ({$txAmount->getAmount()}) is less than invoice outstanding ({$outstanding->getAmount()})."
            );
        }

        // Guard against already-allocated PaymentReceipt
        $linkedReceipt = PaymentReceipt::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where(function (Builder $q) use ($transaction) {
                $q->where('business_transaction_id', $transaction->id);
                if ($transaction->bank_transaction_id) {
                    $q->orWhere('bank_transaction_id', $transaction->bank_transaction_id);
                }
            })
            ->first();

        if ($linkedReceipt && ($linkedReceipt->isFullyAllocated() || bccomp((string) $linkedReceipt->allocated_amount, '0.00', 2) > 0)) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'RECEIVABLE_RECEIPT_ALREADY_ALLOCATED',
                "Linked PaymentReceipt {$linkedReceipt->receipt_number} already has allocations and cannot be auto-posted."
            );
        }

        // If a draft journal already exists, verify Rule R06 (no revenue credit) and receivable_id linkage
        $draft = $this->findLinkedDraft($transaction);
        if ($draft && ! $draft->isPosted()) {
            $lines = DB::table('journal_lines')
                ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
                ->where('journal_lines.journal_entry_id', $draft->id)
                ->select('journal_lines.credit', 'journal_lines.receivable_id', 'accounts.account_type')
                ->get();

            $hasRevenueCredit = $lines->contains(fn ($l) => $l->account_type === Account::TYPE_REVENUE && bccomp((string) $l->credit, '0.00', 2) > 0);
            if ($hasRevenueCredit) {
                return AutoPostEvaluationResult::blocked(
                    $transaction->id,
                    'RECEIVABLE_PAYMENT_REVENUE_VIOLATION',
                    'Rule R06 violation: RECEIVABLE_PAYMENT draft journal must never credit a Revenue account.'
                );
            }

            $matchedCreditSum = '0.00';
            foreach ($lines as $l) {
                if ($l->account_type === Account::TYPE_ASSET && (int) $l->receivable_id === (int) $receivable->id && bccomp((string) $l->credit, '0.00', 2) > 0) {
                    $matchedCreditSum = bcadd($matchedCreditSum, (string) $l->credit, 2);
                }
            }

            if (bccomp($matchedCreditSum, $txAmount->getAmount(), 2) !== 0) {
                return AutoPostEvaluationResult::blocked(
                    $transaction->id,
                    'RECEIVABLE_DRAFT_LINE_MISMATCH',
                    "Draft journal credit line for Receivable #{$receivable->id} ({$matchedCreditSum}) does not match transaction amount ({$txAmount->getAmount()})."
                );
            }
        }

        return null;
    }

    /**
     * Evaluates deterministic P9.6 Fund Subledger eligibility for ALLOCATION_DISBURSEMENT.
     * Closes baseline GAP-03 / RSK-F06: prohibits automated posting without deterministic
     * EXACT_MATCH to an active FundAllocation with sufficient available_amount.
     */
    private function evaluateAllocationDisbursementGate(BusinessTransaction $transaction, int $orgId): ?AutoPostEvaluationResult
    {
        if (strtoupper((string) $transaction->direction) !== 'OUT') {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'FUND_DISBURSEMENT_INVALID_DIRECTION',
                "ALLOCATION_DISBURSEMENT must have direction 'OUT', received '{$transaction->direction}'."
            );
        }

        $matchStatus = $transaction->fund_match_status;

        if ($transaction->matched_fund_allocation_id === null) {
            return match ($matchStatus) {
                FundMatchStatus::INSUFFICIENT_BALANCE->value => AutoPostEvaluationResult::blocked(
                    $transaction->id,
                    'NEGATIVE_FUND_BALANCE',
                    'Fund allocation available balance is insufficient for automated disbursement.'
                ),
                FundMatchStatus::AMBIGUOUS->value => AutoPostEvaluationResult::requiresHumanReview(
                    $transaction->id,
                    'FUND_MATCH_AMBIGUOUS',
                    'Fund allocation match is ambiguous and requires human review.'
                ),
                FundMatchStatus::UNMATCHED->value => AutoPostEvaluationResult::requiresHumanReview(
                    $transaction->id,
                    'FUND_UNMATCHED',
                    'Fund disbursement has no matched allocation and requires human review.'
                ),
                default => AutoPostEvaluationResult::blocked(
                    $transaction->id,
                    'ALLOCATION_DISBURSEMENT_UNMATCHED',
                    'Automated posting for ALLOCATION_DISBURSEMENT is strictly blocked without verified deterministic FundAllocation EXACT_MATCH.'
                ),
            };
        }

        if ($matchStatus !== FundMatchStatus::EXACT_MATCH->value) {
            if ($matchStatus === FundMatchStatus::INSUFFICIENT_BALANCE->value) {
                return AutoPostEvaluationResult::blocked(
                    $transaction->id,
                    'NEGATIVE_FUND_BALANCE',
                    'Fund allocation available balance is insufficient for automated disbursement.'
                );
            }

            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'FUND_MATCH_NOT_EXACT',
                "Fund allocation match status is '{$matchStatus}' (must be EXACT_MATCH for automated posting)."
            );
        }

        $allocation = FundAllocation::withoutGlobalScopes()
            ->with(['fund.account'])
            ->find($transaction->matched_fund_allocation_id);

        if (! $allocation) {
            return AutoPostEvaluationResult::permanentFailure(
                $transaction->id,
                'FUND_ALLOCATION_NOT_FOUND',
                "Matched FundAllocation #{$transaction->matched_fund_allocation_id} does not exist."
            );
        }

        if ((int) $allocation->organization_id !== $orgId) {
            return AutoPostEvaluationResult::permanentFailure(
                $transaction->id,
                'TENANT_MISMATCH',
                "Matched FundAllocation #{$allocation->id} belongs to organization {$allocation->organization_id}, expected {$orgId}."
            );
        }

        if (! $allocation->isActive()) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'FUND_ALLOCATION_NOT_ACTIVE',
                "Matched FundAllocation {$allocation->allocation_number} has status '{$allocation->status}' and is not active."
            );
        }

        $fund = $allocation->fund ?? Fund::withoutGlobalScopes()->with('account')->find($allocation->fund_id);
        if (! $fund || (int) $fund->organization_id !== $orgId || ! $fund->isActive()) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'FUND_NOT_ACTIVE',
                "Matched Fund #{$allocation->fund_id} is missing, cross-tenant, or inactive."
            );
        }

        if ($transaction->fund_id !== null && (int) $transaction->fund_id !== (int) $fund->id) {
            return AutoPostEvaluationResult::requiresHumanReview(
                $transaction->id,
                'FUND_ID_MISMATCH',
                "Transaction fund_id #{$transaction->fund_id} does not match allocation fund_id #{$fund->id}."
            );
        }

        if (! $fund->account_id) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'FUND_CONTROL_ACCOUNT_MISSING',
                "Fund '{$fund->code}' does not have a configured GL control account (account_id)."
            );
        }

        $txAmount = Money::of($transaction->amount);
        $available = Money::of($allocation->available_amount);

        if ($txAmount->isGreaterThan($available)) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'NEGATIVE_FUND_BALANCE',
                "Insufficient available fund balance on {$allocation->allocation_number}: available Rp {$available->getAmount()}, attempted Rp {$txAmount->getAmount()}."
            );
        }

        // Guard against duplicate posted FundRealization for the same BusinessTransaction (RSK-F15)
        $alreadyRealized = FundRealization::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('business_transaction_id', $transaction->id)
            ->where('status', FundRealization::STATUS_POSTED)
            ->exists();

        if ($alreadyRealized) {
            return AutoPostEvaluationResult::blocked(
                $transaction->id,
                'FUND_REALIZATION_ALREADY_POSTED',
                "BusinessTransaction #{$transaction->id} already has a posted FundRealization."
            );
        }

        // If a draft journal already exists, verify debit line hits Fund control account with matching fund_id
        $draft = $this->findLinkedDraft($transaction);
        if ($draft && ! $draft->isPosted()) {
            $lines = DB::table('journal_lines')
                ->where('journal_entry_id', $draft->id)
                ->select('account_id', 'debit', 'fund_id')
                ->get();

            $matchedDebitSum = '0.00';
            foreach ($lines as $l) {
                if (
                    (int) $l->account_id === (int) $fund->account_id
                    && (int) $l->fund_id === (int) $fund->id
                    && bccomp((string) $l->debit, '0.00', 2) > 0
                ) {
                    $matchedDebitSum = bcadd($matchedDebitSum, (string) $l->debit, 2);
                }
            }

            if (bccomp($matchedDebitSum, $txAmount->getAmount(), 2) !== 0) {
                return AutoPostEvaluationResult::blocked(
                    $transaction->id,
                    'FUND_DRAFT_LINE_MISMATCH',
                    "Draft journal debit line for Fund '{$fund->code}' (account #{$fund->account_id}) sum ({$matchedDebitSum}) does not match transaction amount ({$txAmount->getAmount()})."
                );
            }
        }

        return null;
    }
}
