<?php

namespace App\Domain\Report\Services\Export;

use App\Domain\Accounting\ValueObjects\Money;

/**
 * Formula Injection Guard & Safe Display Formatting Helper (Phase 11 P11.6 — RSK-P10).
 *
 * Neutralizes spreadsheet formula triggers (=, +, -, @, \t, \r) on text cells and formats
 * monetary amounts using pure string/BCMath operations with ZERO floating-point casts.
 */
final class ExcelCellSanitizer
{
    private const DANGEROUS_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    public static function sanitizeText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $text = (string) $value;
        if ($text === '') {
            return '';
        }

        $firstChar = $text[0];
        $trimmedFirst = ltrim($text, " \t\n\r\0\x0B");
        $trimmedChar = $trimmedFirst !== '' ? $trimmedFirst[0] : '';

        if (
            in_array($firstChar, self::DANGEROUS_PREFIXES, true)
            || in_array($trimmedChar, ['=', '+', '-', '@'], true)
        ) {
            return "'".$text;
        }

        return $text;
    }

    public static function sanitizeWorksheetTitle(string $title): string
    {
        $cleaned = preg_replace('/[\\\\\/\?\*\[\]\:]/', '-', $title) ?? 'Laporan';
        $cleaned = trim($cleaned);

        return $cleaned === '' ? 'Laporan' : mb_substr($cleaned, 0, 31);
    }

    /**
     * Formats a canonical BCMath decimal string ('15000000.00' / '-250000.50') into
     * Indonesian display notation ('15.000.000,00' / '(250.000,50)') without float casts.
     */
    public static function formatMoneyDisplay(string|int|null $amount): string
    {
        $normalized = Money::of($amount ?? '0.00')->getAmount();
        $isNegative = str_starts_with($normalized, '-');
        $unsigned = $isNegative ? substr($normalized, 1) : $normalized;

        [$integerPart, $decimalPart] = array_pad(explode('.', $unsigned, 2), 2, '00');
        $decimalPart = str_pad(substr($decimalPart, 0, 2), 2, '0', STR_PAD_RIGHT);

        $grouped = strrev(implode('.', str_split(strrev($integerPart), 3)));

        return $isNegative ? "({$grouped},{$decimalPart})" : "{$grouped},{$decimalPart}";
    }
}
