<?php

namespace App\Domain\Report\Enums;

enum ExportFormat: string
{
    case JSON = 'json';
    case PDF = 'pdf';
    case XLSX = 'xlsx';

    public static function fromExportInput(string $format): ?self
    {
        return match (strtolower(trim($format))) {
            'pdf' => self::PDF,
            'xlsx', 'excel' => self::XLSX,
            default => null,
        };
    }
}
