<?php

namespace App\Domain\Receivable\Enums;

enum SchoolLevel: string
{
    case ALL = 'ALL';
    case RA = 'RA';
    case MI = 'MI';
    case SD = 'SD';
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
            self::SD => 'Sekolah Dasar (SD)',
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

    public static function inferFromName(string $text): self
    {
        $haystack = strtoupper(trim($text));
        if ($haystack === '') {
            return self::ALL;
        }

        $patterns = [
            '/\b(SMK|KEJURUAN)\b/' => self::SMK,
            '/\b(SMA)\b/' => self::SMA,
            '/\b(SMP)\b/' => self::SMP,
            '/\b(MTS|TSANAWIYAH)\b/' => self::MTS,
            '/\b(MI|MIS|IBTIDAIYAH)\b/' => self::MI,
            '/\b(SD|SDI)\b/' => self::SD,
            '/\b(MA|ALIYAH)\b/' => self::MA,
            '/\b(RA|ATHFAL)\b/' => self::RA,
        ];

        foreach ($patterns as $regex => $level) {
            if (preg_match($regex, $haystack) === 1) {
                return $level;
            }
        }

        return self::ALL;
    }
}
