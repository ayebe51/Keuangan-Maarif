<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Enums;

use InvalidArgumentException;

enum UnitMeasure: string
{
    case PER_SISWA = 'per_siswa';
    case PER_EKSEMPLAR = 'per_eksemplar';
    case PER_DOKUMEN = 'per_dokumen';
    case FLAT_PER_MADRASAH = 'flat_per_madrasah';

    public function label(): string
    {
        return match ($this) {
            self::PER_SISWA => 'Per Siswa',
            self::PER_EKSEMPLAR => 'Per Eksemplar',
            self::PER_DOKUMEN => 'Per Dokumen',
            self::FLAT_PER_MADRASAH => 'Flat / Madrasah',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function fromString(?string $value): self
    {
        if ($value === null || trim($value) === '') {
            return self::PER_SISWA;
        }

        $normalized = strtolower(trim($value));
        foreach (self::cases() as $case) {
            if ($case->value === $normalized) {
                return $case;
            }
        }

        throw new InvalidArgumentException("Satuan hitung (unit_measure) tidak valid: {$value}");
    }
}
