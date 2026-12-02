<?php

namespace App\Services;

use Carbon\CarbonInterface;

class FirstfruitsService
{
    public function calculate(string $titheDue, CarbonInterface $month): string
    {
        $days = $month->isLeapYear() ? '366' : '365';

        return bcround(bcdiv(bcmul($titheDue, '120', 3), $days, 3), 2);
    }
}
