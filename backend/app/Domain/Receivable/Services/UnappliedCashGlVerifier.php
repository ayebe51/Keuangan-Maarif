<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalEntrySource;
use App\Domain\Accounting\Services\AccountMappingResolver;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Classification\Models\BusinessTransaction;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Receivable\Exceptions\InvalidCreditBalanceUsageException;
use App\Domain\Receivable\Models\PaymentReceipt;

/**
 * Verifies whether a PaymentReceipt's backing BusinessTransaction has actually been posted
 * to General Ledger Account 2200 (Unapplied Cash / Titipan Kas) in the same tenant.
 *
 * Strictly NEVER treats BusinessTransaction::isPosted() alone as proof of Account 2200 posting.
 */
class UnappliedCashGlVerifier
{
    public const STATE_NOT_POSTED = 'not_posted';

    public const STATE_POSTED_TO_2200 = 'posted_to_2200';

    public const STATE_INSUFFICIENT_2200_COVERAGE = 'insufficient_2200_coverage';

    public const STATE_POSTED_TO_OTHER_ACCOUNT = 'posted_to_other_account';

    public const STATE_UNVERIFIED_POSTED_FLAG = 'unverified_posted_flag';

    public function __construct(
        protected AccountMappingResolver $accountResolver
    ) {}

    /**
     * Inspects the actual GL JournalEntry, posting status, tenant ownership, source linkage,
     * and journal lines for a PaymentReceipt's BusinessTransaction.
     *
     * @return array{is_posted_in_2200: bool, journal_entry_id: ?int, state: string}
     */
    public function verifyReceiptGl2200State(PaymentReceipt $receipt, int $organizationId): array
    {
        if (! $receipt->business_transaction_id) {
            return [
                'is_posted_in_2200' => false,
                'journal_entry_id' => null,
                'state' => self::STATE_NOT_POSTED,
            ];
        }

        $businessTx = BusinessTransaction::withoutGlobalScopes()->find($receipt->business_transaction_id);
        if (! $businessTx) {
            return [
                'is_posted_in_2200' => false,
                'journal_entry_id' => null,
                'state' => self::STATE_NOT_POSTED,
            ];
        }

        if ((int) $businessTx->organization_id !== $organizationId) {
            throw new CrossTenantViolationException(
                "BusinessTransaction #{$businessTx->id} belongs to organization #{$businessTx->organization_id}, not #{$organizationId}."
            );
        }

        // Gather all candidate journal entry IDs linked to this BusinessTransaction in the same tenant
        $candidateIds = [];

        if ($businessTx->posted_journal_entry_id) {
            $candidateIds[] = (int) $businessTx->posted_journal_entry_id;
        }

        $sourceJournalIds = JournalEntrySource::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('source_type', JournalEntrySource::TYPE_BUSINESS_TRANSACTION)
            ->where('source_id', $businessTx->id)
            ->pluck('journal_entry_id')
            ->all();

        foreach ($sourceJournalIds as $jid) {
            $candidateIds[] = (int) $jid;
        }

        $directJournalIds = JournalEntry::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('business_transaction_id', $businessTx->id)
            ->pluck('id')
            ->all();

        foreach ($directJournalIds as $jid) {
            $candidateIds[] = (int) $jid;
        }

        $candidateIds = array_values(array_unique(array_filter($candidateIds)));

        if (empty($candidateIds)) {
            if ($businessTx->isPosted()) {
                return [
                    'is_posted_in_2200' => false,
                    'journal_entry_id' => null,
                    'state' => self::STATE_UNVERIFIED_POSTED_FLAG,
                ];
            }

            return [
                'is_posted_in_2200' => false,
                'journal_entry_id' => null,
                'state' => self::STATE_NOT_POSTED,
            ];
        }

        // Verify strictly POSTED journals belonging to this tenant
        $postedJournals = JournalEntry::withoutGlobalScopes()
            ->with('lines')
            ->where('organization_id', $organizationId)
            ->whereIn('id', $candidateIds)
            ->where('status', JournalEntry::STATUS_POSTED)
            ->get();

        if ($postedJournals->isEmpty()) {
            if ($businessTx->isPosted()) {
                return [
                    'is_posted_in_2200' => false,
                    'journal_entry_id' => null,
                    'state' => self::STATE_UNVERIFIED_POSTED_FLAG,
                ];
            }

            return [
                'is_posted_in_2200' => false,
                'journal_entry_id' => null,
                'state' => self::STATE_NOT_POSTED,
            ];
        }

        $unappliedAccount = $this->accountResolver->resolveUnappliedCashAccount($organizationId);
        $requiredAmount = Money::of($receipt->amount)->getAmount();
        $partialCoverageMatch = null;

        foreach ($postedJournals as $journal) {
            $credited2200Total = '0.00';

            foreach ($journal->lines as $line) {
                if (
                    (int) $line->organization_id === $organizationId
                    && (int) $line->account_id === (int) $unappliedAccount->id
                    && bccomp((string) $line->credit, '0.00', 2) > 0
                ) {
                    $credited2200Total = bcadd($credited2200Total, (string) $line->credit, 2);
                }
            }

            if (bccomp($credited2200Total, '0.00', 2) > 0) {
                if (bccomp($credited2200Total, $requiredAmount, 2) >= 0) {
                    return [
                        'is_posted_in_2200' => true,
                        'journal_entry_id' => (int) $journal->id,
                        'state' => self::STATE_POSTED_TO_2200,
                        'credited_2200_amount' => $credited2200Total,
                    ];
                }

                $partialCoverageMatch = [
                    'is_posted_in_2200' => false,
                    'journal_entry_id' => (int) $journal->id,
                    'state' => self::STATE_INSUFFICIENT_2200_COVERAGE,
                    'credited_2200_amount' => $credited2200Total,
                ];
            }
        }

        if ($partialCoverageMatch !== null) {
            return $partialCoverageMatch;
        }

        // A posted journal exists in GL, but it did NOT credit Account 2200!
        return [
            'is_posted_in_2200' => false,
            'journal_entry_id' => (int) $postedJournals->first()->id,
            'state' => self::STATE_POSTED_TO_OTHER_ACCOUNT,
        ];
    }

    /**
     * Asserts that a PaymentReceipt's GL source state is valid for allocation or credit parking.
     * Rejects transactions already posted to a non-2200 account (preventing both wrong 2200 debit
     * and duplicate Bank debit), insufficient Account 2200 credit coverage, and unverified 'posted'
     * flags without a real posted GL journal.
     *
     * @return array{is_posted_in_2200: bool, journal_entry_id: ?int, state: string, credited_2200_amount?: string}
     */
    public function assertValidGlSourceForAllocation(PaymentReceipt $receipt, int $organizationId): array
    {
        $state = $this->verifyReceiptGl2200State($receipt, $organizationId);

        if ($state['state'] === self::STATE_INSUFFICIENT_2200_COVERAGE) {
            $credited = $state['credited_2200_amount'] ?? '0.00';
            $receiptAmount = Money::of($receipt->amount)->getAmount();

            throw new InvalidCreditBalanceUsageException(
                "Kredit Akun 2200 pada Jurnal #{$state['journal_entry_id']} (Rp {$credited}) tidak mencukupi nominal bukti penerimaan (Rp {$receiptAmount}); reklasifikasi ditolak untuk mencegah over-debit Akun 2200."
            );
        }

        if ($state['state'] === self::STATE_POSTED_TO_OTHER_ACCOUNT) {
            throw new InvalidCreditBalanceUsageException(
                "Transaksi sumber #{$receipt->business_transaction_id} sudah diposting ke General Ledger (Jurnal #{$state['journal_entry_id']}) pada akun selain 2200 (Unapplied Cash), sehingga tidak boleh diklasifikasi ulang dari Akun 2200 maupun didebit ulang ke Bank."
            );
        }

        if ($state['state'] === self::STATE_UNVERIFIED_POSTED_FLAG) {
            throw new InvalidCreditBalanceUsageException(
                "Transaksi sumber #{$receipt->business_transaction_id} berstatus posted tetapi tidak memiliki jurnal General Ledger terposting yang mengkredit Akun 2200 pada organisasi #{$organizationId}."
            );
        }

        return $state;
    }
}
