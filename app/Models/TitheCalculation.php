<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'user_id',
    'period_start',
    'period_end',
    'base_amount',
    'tithe_amount',
    'offering_target_amount',
    'offering_paid_amount',
    'firstfruits_amount',
])]
class TitheCalculation extends Model
{
    use HasUuids;
    use SoftDeletes;

    protected static function booted(): void
    {
        static::deleting(function (self $calculation): void {
            if ($calculation->state !== null) {
                throw ValidationException::withMessages([
                    'closing' => 'Use o cancelamento para preservar o histórico do cálculo.',
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'completed_at' => 'datetime',
            'period_end' => 'date',
            'base_amount' => 'decimal:2',
            'tithe_amount' => 'decimal:2',
            'offering_target_amount' => 'decimal:2',
            'offering_paid_amount' => 'decimal:2',
            'firstfruits_amount' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function incomeTransactions(): BelongsToMany
    {
        return $this->belongsToMany(
            Transaction::class,
            'tithe_calculation_transaction',
            'tithe_calculation_id',
            'transaction_id',
        );
    }

    public function snapshotTransactions(): BelongsToMany
    {
        return $this->belongsToMany(Transaction::class, 'tithe_calculation_items')
            ->whereIn('transactions.user_id', self::withTrashed()
                ->select('user_id')->whereColumn('tithe_calculations.id', 'tithe_calculation_items.tithe_calculation_id'))
            ->withPivot(['role', 'amount']);
    }

    public function activeAllocations(): Builder
    {
        return DB::table('tithe_delivery_allocations')
            ->where('tithe_calculation_id', $this->id)->whereNull('released_at');
    }

    public function scopeWithAppliedDeliveries(EloquentBuilder $query): EloquentBuilder
    {
        return $query->select('tithe_calculations.*')->selectSub(
            DB::table('tithe_delivery_allocations')->selectRaw('COALESCE(SUM(amount), 0)')
                ->whereColumn('tithe_calculation_id', 'tithe_calculations.id')->whereNull('released_at'),
            'applied_deliveries',
        );
    }

    public function remaining(): string
    {
        if (array_key_exists('applied_deliveries', $this->getAttributes())) {
            return bcsub($this->tithe_amount, (string) $this->applied_deliveries, 2);
        }

        $paid = '0.00';
        foreach ($this->activeAllocations()->pluck('amount') as $amount) {
            $paid = bcadd($paid, (string) $amount, 2);
        }

        return bcsub($this->tithe_amount, $paid, 2);
    }

    public function deliveryTransactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'tithe_calculation_id');
    }
}
