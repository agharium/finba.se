<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class TitheBase
{
    public function __construct(private ContributionClassification $classification) {}

    public function realized(User $user, CarbonInterface $start, ?CarbonInterface $end = null, ?CarbonInterface $asOf = null): Builder
    {
        $asOf ??= now($user->timezone ?: config('app.timezone'));

        return Transaction::query()->where('user_id', $user->id)
            ->where('status', 'PAID')->whereNull('deleted_at')
            ->where('date', '>=', $start->toDateString())
            ->when($end, fn (Builder $query) => $query->where('date', '<=', $end->toDateString()))
            ->where('date', '<=', $asOf->toDateString());
    }

    public function contribution(Transaction $transaction, array $classifications): ?string
    {
        return $transaction->type === TransactionType::EXPENSE
            ? ($classifications[$transaction->category_id]['modality'] ?? null)
            : null;
    }

    public function eligible(Transaction $transaction, array $classifications): bool
    {
        return $transaction->tithe_eligible === true && $this->contribution($transaction, $classifications) === null;
    }

    public function available(User $user, CarbonInterface $start, CarbonInterface $end): Builder
    {
        $excluded = array_keys($this->classification->effectiveFor($user));

        return $this->realized($user, $start, $end)
            ->where('tithe_eligible', true)->whereDoesntHave('activeTitheReservations')->whereDoesntHave('activeTitheDeliveries')
            ->where(fn (Builder $query) => $query->where('type', 'INCOME')->orWhereNull('category_id')->orWhereNotIn('category_id', $excluded));
    }

    public function net(iterable $transactions): string
    {
        $total = '0.00';
        foreach ($transactions as $transaction) {
            $total = $transaction->type === TransactionType::INCOME
                ? bcadd($total, $transaction->amount, 2) : bcsub($total, $transaction->amount, 2);
        }

        return $total;
    }

    public function due(string $base): string
    {
        return bcround($this->exactDue($base), 2);
    }

    public function exactDue(string $base): string
    {
        return bccomp($base, '0', 2) > 0 ? bcmul($base, '0.10', 3) : '0.000';
    }
}
