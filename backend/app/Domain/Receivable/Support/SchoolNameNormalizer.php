<?php

declare(strict_types=1);

namespace App\Domain\Receivable\Support;

/**
 * Canonical school name & BRIVA token normalizer shared across
 * manual onboarding (SchoolOnboardingService) and Excel imports (TuitionImportService).
 */
final class SchoolNameNormalizer
{
    public static function cleanSpaces(string $value): string
    {
        return preg_replace('/\s+/', ' ', trim($value)) ?? '';
    }

    /**
     * Exact-like normalized key removing Unicode apostrophes, punctuation, and extra spaces.
     */
    public static function strictKey(string $name): string
    {
        $clean = mb_strtolower(self::cleanSpaces($name), 'UTF-8');
        $clean = str_replace(["'", '’', '‘', '`', '.', ',', '(', ')'], '', $clean);
        $clean = str_replace('-', ' ', $clean);
        $clean = str_replace('ma arif', 'maarif', $clean);

        return self::cleanSpaces($clean);
    }

    /**
     * Fuzzy matching key for catching Excel spelling variants (e.g., MIS vs MI, 01 vs 1, NU optional).
     */
    public static function similarityKey(string $name): string
    {
        $key = self::strictKey($name);
        if ($key === '') {
            return '';
        }

        $key = preg_replace('/\bmis\b/u', 'mi', $key) ?? $key;
        $key = preg_replace('/\bmas\b/u', 'ma', $key) ?? $key;
        $key = preg_replace('/\bsdi\b/u', 'sd', $key) ?? $key;
        $key = preg_replace('/\bm\s+salafiyah\b/u', 'mi salafiyah', $key) ?? $key;
        $key = preg_replace('/\b0+(\d+)\b/u', '$1', $key) ?? $key;
        $key = preg_replace('/\bnu\b/u', '', $key) ?? $key;

        return self::cleanSpaces($key);
    }

    public static function cleanBrivaToken(mixed $value): ?string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }

        $stripped = preg_replace('/[^0-9A-Za-z]/', '', ltrim($raw, "'\" ")) ?? '';

        return $stripped === '' ? null : $stripped;
    }
}
