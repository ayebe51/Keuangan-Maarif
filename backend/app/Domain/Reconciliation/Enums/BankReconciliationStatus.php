<?php

namespace App\Domain\Reconciliation\Enums;

enum BankReconciliationStatus: string
{
    case UNRECONCILED = 'unreconciled';
    case SUGGESTED = 'suggested';
    case MATCHED = 'matched';
    case RECONCILED = 'reconciled';
    case EXCLUDED = 'excluded';
}
