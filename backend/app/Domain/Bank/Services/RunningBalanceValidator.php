<?php

namespace App\Domain\Bank\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Bank\Enums\BankTransactionDirection;

class RunningBalanceValidator
{
    /**
     * Validate continuity of running balance across normalized statement rows using pure BCMath.
     * Sesuai mandat REV3-06:
     * Saldo berjalan divalidasi; mismatch menjadi exception, bukan silent correction.
     *
     * @param array<int, array{
     *     row_index: int,
     *     direction: BankTransactionDirection|string,
     *     amount: string,
     *     balance_after: ?string,
     *     date: string
     * }> $rows
     * @return array<int, array{
     *     row_index: int,
     *     expected_balance: string,
     *     reported_balance: string,
     *     discrepancy: string,
     *     message: string
     * }>
     */
    public function validate(array $rows): array
    {
        $discrepancies = [];
        $prevBalance = null;

        foreach ($rows as $row) {
            $currentBalanceStr = $row['balance_after'] ?? null;
            if ($currentBalanceStr === null) {
                continue;
            }

            $currentBalance = Money::of($currentBalanceStr);
            $amount = Money::of($row['amount']);
            $isCashIn = ($row['direction'] instanceof BankTransactionDirection)
                ? $row['direction']->isCashIn()
                : strtoupper((string) $row['direction']) === 'IN';

            if ($prevBalance !== null) {
                $expected = $isCashIn ? $prevBalance->add($amount) : $prevBalance->subtract($amount);
                $diffStr = bcsub($currentBalance->getAmount(), $expected->getAmount(), 2);
                $absDiff = str_starts_with($diffStr, '-') ? substr($diffStr, 1) : $diffStr;

                // Discrepancy strictly exceeding 1 sen (0.01)
                if (bccomp($absDiff, '0.01', 2) > 0) {
                    $discrepancies[] = [
                        'row_index' => $row['row_index'],
                        'expected_balance' => $expected->getAmount(),
                        'reported_balance' => $currentBalance->getAmount(),
                        'discrepancy' => $absDiff,
                        'message' => sprintf(
                            'Running balance discrepancy at row %d: expected %s, reported %s (diff: %s)',
                            $row['row_index'],
                            $expected->getAmount(),
                            $currentBalance->getAmount(),
                            $absDiff
                        ),
                    ];
                }
            }

            $prevBalance = $currentBalance;
        }

        return $discrepancies;
    }
}
