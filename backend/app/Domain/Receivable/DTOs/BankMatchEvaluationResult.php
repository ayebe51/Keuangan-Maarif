<?php

namespace App\Domain\Receivable\DTOs;

use App\Domain\Receivable\Enums\ReceivableMatchStatus;

readonly class BankMatchEvaluationResult
{
    /**
     * @param  list<int>  $candidateReceivableIds
     * @param  array<string, mixed>  $evidence
     */
    public function __construct(
        public int $businessTransactionId,
        public ReceivableMatchStatus $status,
        public string $reasonCode,
        public string $message,
        public ?int $matchedReceivableId = null,
        public array $candidateReceivableIds = [],
        public ?int $counterpartyId = null,
        public array $evidence = [],
        public bool $autoPostCandidate = false,
        public ?int $paymentReceiptId = null
    ) {}

    public function isExactMatch(): bool
    {
        return $this->status === ReceivableMatchStatus::EXACT_MATCH
            && $this->matchedReceivableId !== null
            && $this->autoPostCandidate;
    }

    public function requiresHumanReview(): bool
    {
        return $this->status->requiresHumanReview();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'business_transaction_id' => $this->businessTransactionId,
            'status' => $this->status->value,
            'reason_code' => $this->reasonCode,
            'message' => $this->message,
            'matched_receivable_id' => $this->matchedReceivableId,
            'candidate_receivable_ids' => $this->candidateReceivableIds,
            'counterparty_id' => $this->counterpartyId,
            'evidence' => $this->evidence,
            'auto_post_candidate' => $this->autoPostCandidate,
            'payment_receipt_id' => $this->paymentReceiptId,
        ];
    }
}
