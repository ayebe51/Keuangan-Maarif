<?php

namespace App\Domain\Audit\Exceptions;

use RuntimeException;

class ImmutableAuditLogException extends RuntimeException
{
    public function __construct(string $action = 'modify')
    {
        parent::__construct(
            "Cannot {$action} audit log record: audit_logs is strictly append-only and immutable.",
            403
        );
    }
}
