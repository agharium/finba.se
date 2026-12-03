<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\TitheCalculation;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ContributionMetrics
{
    public function __construct(private ContributionClassification $classification, private FirstfruitsService $firstfruits, private TitheBase $titheBase) {}

    public function forMonth(FinancialAccountContext $context, CarbonInterface $month, ?CarbonInterface $asOf = null): array
    {
        return DB::transaction(function () use ($context, $month, $asOf): array {
            if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }

            return $this->readMonth($context, $month, $asOf);
        });
    }

    private function readMonth(FinancialAccountContext $context, CarbonInterface $month, ?CarbonInterface $asOf): array
    {
        $context->authorize();
        $start = $month->avoidMutation()->startOfMonth();
        $end = $start->avoidMutation()->endOfMonth();
        $asOf ??= now($context->timezone());
        $classes = $this->classification->effectiveFor($context);
        $income = $expenses = $pendingIncome = $pendingExpenses = $availableIncome = $availableExpenses = '0.00';
        $unreconciled = 0;
        $delivered = ['TITHE' => '0.00', 'OFFERING' => '0.00', 'FIRSTFRUITS' => '0.00'];

        $transactions = $this->titheBase->realized($context, $start, $end, $asOf)
            ->withExists(['completedTitheCalculations', 'activeTitheReservations', 'activeTitheDeliveries'])->lazyById(1000);

        foreach ($transactions as $transaction) {
            $unreconciled += (int) ($transaction->tithe_eligible === null);
            $isIncome = $transaction->type === TransactionType::INCOME;
            $modality = $this->titheBase->contribution($transaction, $classes);
            if ($modality !== null) {
                $delivered[$modality] = bcadd($delivered[$modality], $transaction->amount, 2);

                continue;
            }
            if (! $this->titheBase->eligible($transaction, $classes)) {
                continue;
            }
            $contemplated = $transaction->completed_tithe_calculations_exists;
            $available = ! $transaction->active_tithe_reservations_exists && ! $transaction->active_tithe_deliveries_exists;
            if ($isIncome) {
                $income = bcadd($income, $transaction->amount, 2);
                $availableIncome = bcadd($availableIncome, $available ? $transaction->amount : '0', 2);
                $pendingIncome = bcadd($pendingIncome, $contemplated ? '0' : $transaction->amount, 2);
            } else {
                $expenses = bcadd($expenses, $transaction->amount, 2);
                $availableExpenses = bcadd($availableExpenses, $available ? $transaction->amount : '0', 2);
                $pendingExpenses = bcadd($pendingExpenses, $contemplated ? '0' : $transaction->amount, 2);
            }
        }

        $base = bcsub($income, $expenses, 2);
        $pendingBase = bcsub($pendingIncome, $pendingExpenses, 2);
        $availableBase = bcsub($availableIncome, $availableExpenses, 2);
        $calculations = $context->records(TitheCalculation::class)->whereNotNull('state')
            ->whereDate('period_start', $start->toDateString())->withAppliedDeliveries()->latest()->get();
        $openBalance = $snapshotBase = '0.00';
        foreach ($calculations->where('state', 'OPEN') as $calculation) {
            $snapshotBase = bcadd($snapshotBase, $calculation->base_amount, 2);
            $openBalance = bcadd($openBalance, $calculation->remaining(), 2);
        }
        $due = $this->titheBase->due($base);
        $settings = ContributionSettings::effectiveFor($context->account->fresh());
        $goal = $settings['offering_goal'] ? $due : null;

        return [
            'income' => $income, 'deductions' => $expenses, 'base' => $base, 'pending_base' => $pendingBase,
            'contemplated_income' => bcsub($income, $pendingIncome, 2),
            'contemplated_deductions' => bcsub($expenses, $pendingExpenses, 2),
            'available_base' => $availableBase, 'reserved_base' => $snapshotBase, 'open_tithe_balance' => $openBalance,
            'tithe_due' => $due, 'tithe_pending' => $this->titheBase->due($availableBase),
            'calculations' => $calculations, 'delivered' => $delivered, 'unreconciled' => $unreconciled,
            'offering_goal' => $goal,
            'offering_progress' => $goal !== null && bccomp($goal, '0', 2) > 0
                ? bcround(bcdiv(bcmul($delivered['OFFERING'], '100', 2), $goal, 3), 2) : null,
            'firstfruits' => $settings['firstfruits'] ? $this->firstfruits->calculate($this->titheBase->exactDue($base), $month) : null,
        ];
    }
}
