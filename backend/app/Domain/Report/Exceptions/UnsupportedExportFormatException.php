<?php

namespace App\Domain\Report\Exceptions;

use RuntimeException;

class UnsupportedExportFormatException extends RuntimeException
{
    public function __construct(public readonly string $format)
    {
        parent::__construct("Format ekspor '{$format}' tidak didukung. Gunakan 'pdf' atau 'xlsx'.");
    }
}
