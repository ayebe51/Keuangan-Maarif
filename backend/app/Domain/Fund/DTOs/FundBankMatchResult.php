<?php

namespace App\Domain\Fund\DTOs;

use App\Domain\Fund\Enums\FundMatchStatus;

readonly class FundBankMatchResult
{
    /**
     * @param  list<int>  $candidateAllocationIds
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public int $businessTransactionId,
        public FundMatchStatus $status,
        public string $reasonCode,
        public string $message,
        public ?int $matchedFundId = null,
        public ?int $matchedFundAllocationId = null,
        public array $candidateAllocationIds = [],
        public ?string $availableAmount = null,
        public array $metadata = [],
        public bool $autoPostCandidate = false
    ) {}

    public function isExactMatch(): bool
    {
        return $this->status === FundMatchStatus::EXACT_MATCH
            && $this->matchedFundAllocationId !== null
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
            'matched_fund_id' => $this->matchedFundId,
            'matched_fund_allocation_id' => $this->matchedFundAllocationId,
            'candidate_allocation_ids' => $this->candidateAllocationIds,
            'available_amount' => $this->availableAmount,
            'metadata' => $this->metadata,
            'auto_post_candidate' => $this->autoPostCandidate,
        ];
    }
}
