<?php

namespace App\Domain\Bank\Parsers;

use App\Domain\Bank\Exceptions\UnsupportedBankFormatException;
use App\Domain\Bank\Parsers\Contracts\BankStatementParserInterface;

class BankStatementParserFactory
{
    /**
     * Resolve appropriate parser for a given file name/path.
     */
    public static function createForFile(string $filePath): BankStatementParserInterface
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        return self::createForExtension($extension);
    }

    /**
     * Resolve appropriate parser directly from normalized extension.
     */
    public static function createForExtension(string $extension): BankStatementParserInterface
    {
        $normalized = strtolower(trim($extension));

        return match ($normalized) {
            'csv', 'txt' => new CsvBankStatementParser,
            'xlsx' => new XlsxBankStatementParser,
            default => throw new UnsupportedBankFormatException($normalized),
        };
    }
}
