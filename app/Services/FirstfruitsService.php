<?php

namespace App\Services;

use App\Enums\Purpose;
use App\Enums\TransactionType;
use App\Models\Transaction;
use Carbon\CarbonInterface;

class FirstfruitsService
{
    public function forMonth(string $userId, CarbonInterface $month): string
    {
        $start = $month->avoidMutation()->startOfMonth();
        $end = $start->avoidMutation()->addMonth();
        $total = '0.00';

        $tithes = Transaction::query()
            ->select(['id', 'amount'])
            ->where('user_id', $userId)
            ->where('type', TransactionType::INCOME->value)
            ->where('status', 'PAID')
            ->where('purpose', Purpose::TITHE->value)
            ->where('date', '>=', $start->toDateString())
            ->where('date', '<', $end->toDateString())
            ->lazyById(1000, 'id');

        foreach ($tithes as $tithe) {
            $total = bcadd($total, $tithe->amount, 2);
        }

        // Multiply by 12 before dividing to avoid rounding the average days per month.
        $numerator = bcmul($total, '120', 2);
        $daysInYear = $start->isLeapYear() ? '366' : '365';

        return bcround(bcdiv($numerator, $daysInYear, 3), 2);
    }
}
