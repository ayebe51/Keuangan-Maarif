<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Receivable\Exceptions\InactiveReceivableSubjectException;
use App\Domain\Receivable\Exceptions\InvalidReceivableSubjectException;

class ReceivableSubjectValidator
{
    /**
     * Validates that a Counterparty is an active school belonging to the given organization.
     * Enforces the BD-02 decision: receivable subjects are institutions (ROLE_SCHOOL).
     *
     * @throws InvalidReceivableSubjectException
     * @throws InactiveReceivableSubjectException
     * @throws CrossTenantViolationException
     */
    public function validate(Counterparty|int $counterparty, int $organizationId): Counterparty
    {
        $subject = $counterparty instanceof Counterparty
            ? $counterparty
            : Counterparty::withoutGlobalScopes()->find($counterparty);

        if (! $subject) {
            throw new InvalidReceivableSubjectException('Subjek tagihan tidak ditemukan dalam database.');
        }

        // 1. Tenant ownership validation
        if ((int) $subject->organization_id !== $organizationId) {
            throw new CrossTenantViolationException(
                "Subjek tagihan #{$subject->id} ({$subject->name}) milik organisasi #{$subject->organization_id}, tidak cocok dengan organisasi aktif #{$organizationId}."
            );
        }

        // 2. Role validation (BD-02: Must be ROLE_SCHOOL)
        if ($subject->role !== Counterparty::ROLE_SCHOOL) {
            throw new InvalidReceivableSubjectException(
                "Subjek tagihan '{$subject->name}' memiliki peran '{$subject->role}', bukan peran lembaga madrasah binaan (school)."
            );
        }

        // 3. Active status validation
        if (! $subject->is_active) {
            throw new InactiveReceivableSubjectException(
                "Lembaga madrasah '{$subject->name}' berstatus tidak aktif."
            );
        }

        return $subject;
    }

    /**
     * Non-throwing boolean check for UI / filter convenience.
     */
    public function isValidSchool(Counterparty|int $counterparty, int $organizationId): bool
    {
        try {
            $this->validate($counterparty, $organizationId);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
