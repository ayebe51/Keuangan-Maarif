<?php

namespace App\Domain\Receivable\Enums;

use InvalidArgumentException;

enum AffiliationStatus: string
{
    case ALL = 'ALL';
    case MURNI = 'murni';
    case AFILIASI = 'afiliasi';

    public function label(): string
    {
        return match ($this) {
            self::ALL => 'Semua Status',
            self::MURNI => 'Murni (LP Ma\'arif)',
            self::AFILIASI => 'Afiliasi',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return list<string>
     */
    public static function schoolValues(): array
    {
        return [
            self::MURNI->value,
            self::AFILIASI->value,
        ];
    }

    public static function fromString(?string $value): self
    {
        if ($value === null || trim($value) === '' || strtoupper(trim($value)) === 'ALL') {
            return self::ALL;
        }

        $lower = strtolower(trim($value));
        foreach (self::cases() as $case) {
            if (strtolower($case->value) === $lower) {
                return $case;
            }
        }

        throw new InvalidArgumentException("Status afiliasi sekolah tidak valid: {$value}");
    }
}
