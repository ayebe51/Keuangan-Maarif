<?php

namespace App\Domain\Report\DTOs;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Fund\Models\Fund;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Program\Models\Program;
use App\Domain\Report\Exceptions\InvalidReportFilterException;
use Illuminate\Database\Eloquent\Model;

readonly class ReportFilterDTO
{
    public function __construct(
        public int $organizationId,
        public ?int $fiscalPeriodId = null,
        public ?string $fiscalPeriodCode = null,
        public ?string $dateFrom = null,
        public ?string $dateTo = null,
        public string $asOfDate = '',
        public ?int $accountId = null,
        public ?int $bankAccountId = null,
        public ?int $counterpartyId = null,
        public ?int $fundId = null,
        public ?int $programId = null,
        public ?string $entryType = null,
        public ?string $direction = null,
        public bool $includeZeroBalance = false,
        public int $perPage = 50,
    ) {}

    /**
     * Builds and strictly validates tenant-scoped report filters.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromArray(int $organizationId, array $input = []): self
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException("Akses lintas tenant ditolak untuk organisasi #{$organizationId}.");
        }

        $fiscalPeriodId = isset($input['fiscal_period_id']) && $input['fiscal_period_id'] !== ''
            ? (int) $input['fiscal_period_id']
            : null;
        $fiscalPeriodCode = null;

        $dateFrom = isset($input['date_from']) && trim((string) $input['date_from']) !== ''
            ? trim((string) $input['date_from'])
            : null;
        $dateTo = isset($input['date_to']) && trim((string) $input['date_to']) !== ''
            ? trim((string) $input['date_to'])
            : null;
        $asOfDate = isset($input['as_of_date']) && trim((string) $input['as_of_date']) !== ''
            ? trim((string) $input['as_of_date'])
            : null;

        if ($fiscalPeriodId !== null) {
            $period = FiscalPeriod::withoutGlobalScopes()->find($fiscalPeriodId);
            if (! $period) {
                throw new InvalidReportFilterException("Periode fiskal #{$fiscalPeriodId} tidak ditemukan.");
            }
            if ((int) $period->organization_id !== $organizationId) {
                throw new CrossTenantViolationException("FiscalPeriod #{$fiscalPeriodId} berada di organisasi lain.");
            }

            $fiscalPeriodCode = $period->code;
            $dateFrom ??= $period->start_date->format('Y-m-d');
            $dateTo ??= $period->end_date->format('Y-m-d');
            $asOfDate ??= $period->end_date->format('Y-m-d');
        }

        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            throw new InvalidReportFilterException("Rentang tanggal tidak valid: date_from ({$dateFrom}) melebihi date_to ({$dateTo}).");
        }

        $resolvedAsOf = $asOfDate ?? $dateTo ?? now()->format('Y-m-d');

        $accountId = self::validateTenantEntity(Account::class, $input['account_id'] ?? null, $organizationId, 'Account');
        $bankAccountId = self::validateTenantEntity(BankAccount::class, $input['bank_account_id'] ?? null, $organizationId, 'BankAccount');
        $counterpartyId = self::validateTenantEntity(Counterparty::class, $input['counterparty_id'] ?? null, $organizationId, 'Counterparty');
        $fundId = self::validateTenantEntity(Fund::class, $input['fund_id'] ?? null, $organizationId, 'Fund');
        $programId = self::validateTenantEntity(Program::class, $input['program_id'] ?? null, $organizationId, 'Program');

        $entryType = isset($input['entry_type']) && trim((string) $input['entry_type']) !== ''
            ? trim((string) $input['entry_type'])
            : null;
        $direction = isset($input['direction']) && trim((string) $input['direction']) !== ''
            ? strtoupper(trim((string) $input['direction']))
            : null;

        $includeZeroBalance = filter_var($input['include_zero_balance'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $perPage = max(1, min((int) ($input['per_page'] ?? 50), 200));

        return new self(
            organizationId: $organizationId,
            fiscalPeriodId: $fiscalPeriodId,
            fiscalPeriodCode: $fiscalPeriodCode,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            asOfDate: $resolvedAsOf,
            accountId: $accountId,
            bankAccountId: $bankAccountId,
            counterpartyId: $counterpartyId,
            fundId: $fundId,
            programId: $programId,
            entryType: $entryType,
            direction: $direction,
            includeZeroBalance: $includeZeroBalance,
            perPage: $perPage,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'organization_id' => $this->organizationId,
            'fiscal_period_id' => $this->fiscalPeriodId,
            'fiscal_period_code' => $this->fiscalPeriodCode,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
            'as_of_date' => $this->asOfDate,
            'account_id' => $this->accountId,
            'bank_account_id' => $this->bankAccountId,
            'counterparty_id' => $this->counterpartyId,
            'fund_id' => $this->fundId,
            'program_id' => $this->programId,
            'entry_type' => $this->entryType,
            'direction' => $this->direction,
            'include_zero_balance' => $this->includeZeroBalance,
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private static function validateTenantEntity(string $modelClass, mixed $rawId, int $organizationId, string $label): ?int
    {
        if ($rawId === null || $rawId === '') {
            return null;
        }

        $id = (int) $rawId;
        $entity = $modelClass::withoutGlobalScopes()->find($id);
        if (! $entity) {
            throw new InvalidReportFilterException("{$label} #{$id} tidak ditemukan.");
        }

        if ((int) $entity->organization_id !== $organizationId) {
            throw new CrossTenantViolationException("{$label} #{$id} berada di organisasi lain.");
        }

        return $id;
    }
}
