<?php

namespace App\Domain\Receivable\Enums;

enum SchoolLevel: string
{
    case ALL = 'ALL';
    case RA = 'RA';
    case MI = 'MI';
    case MTS = 'MTS';
    case SMP = 'SMP';
    case MA = 'MA';
    case SMA = 'SMA';
    case SMK = 'SMK';

    public function label(): string
    {
        return match ($this) {
            self::ALL => 'Semua Jenjang',
            self::RA => 'Raudhatul Athfal (RA)',
            self::MI => 'Madrasah Ibtidaiyah (MI)',
            self::MTS => 'Madrasah Tsanawiyah (MTs)',
            self::SMP => 'Sekolah Menengah Pertama (SMP)',
            self::MA => 'Madrasah Aliyah (MA)',
            self::SMA => 'Sekolah Menengah Atas (SMA)',
            self::SMK => 'Sekolah Menengah Kejuruan (SMK)',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function fromString(?string $value): self
    {
        if ($value === null || strtoupper(trim($value)) === 'ALL' || trim($value) === '') {
            return self::ALL;
        }

        $upper = strtoupper(trim($value));
        foreach (self::cases() as $case) {
            if ($case->value === $upper) {
                return $case;
            }
        }

        throw new \InvalidArgumentException("Jenjang sekolah tidak valid: {$value}");
    }
}
