<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Enums;

use InvalidArgumentException;

enum GradeBand: string
{
    case ALL = 'ALL';
    case I_III = 'I_III';
    case IV_VI = 'IV_VI';
    case IV_V = 'IV_V';
    case VI = 'VI';
    case IV = 'IV';
    case V = 'V';
    case VII = 'VII';
    case VIII = 'VIII';
    case IX = 'IX';
    case X = 'X';
    case XI = 'XI';
    case XII = 'XII';

    public function label(): string
    {
        return match ($this) {
            self::ALL => 'Semua Kelas',
            self::I_III => 'Kelas I–III',
            self::IV_VI => 'Kelas IV–VI',
            self::IV_V => 'Kelas IV–V',
            self::VI => 'Kelas VI',
            self::IV => 'Kelas IV',
            self::V => 'Kelas V',
            self::VII => 'Kelas VII',
            self::VIII => 'Kelas VIII',
            self::IX => 'Kelas IX',
            self::X => 'Kelas X',
            self::XI => 'Kelas XI',
            self::XII => 'Kelas XII',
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
        if ($value === null || trim($value) === '' || strtoupper(trim($value)) === 'ALL') {
            return self::ALL;
        }

        $normalized = strtoupper(str_replace('-', '_', trim($value)));
        foreach (self::cases() as $case) {
            if ($case->value === $normalized) {
                return $case;
            }
        }

        throw new InvalidArgumentException("Rentang kelas (grade_band) tidak valid: {$value}");
    }
}
