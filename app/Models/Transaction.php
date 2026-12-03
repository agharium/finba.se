<?php

namespace App\Models;

use App\Enums\Purpose;
use App\Enums\TransactionType;
use App\Models\Concerns\BelongsToFinancialAccount;
use App\Services\TitheEligibility;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Validation\ValidationException;

#[Fillable(['status',
    'type',
    'purpose',
    'tithe_eligible',
    'amount',
    'description',
    'date',
    'financial_account_id', 'user_id',
    'category_id',
    'person_id',
    'geo_city_id',
    'loan_id',
    'installment_group_id',
    'installment_number',
    'recurring_transaction_id',
    'tithe_calculation_id',
])]
class Transaction extends Model
{
    use BelongsToFinancialAccount;
    use HasUuids;

    protected static function booted(): void
    {
        static::saving(function (self $transaction): void {
            if ($transaction->category_id && $transaction->isDirty(['category_id', 'financial_account_id'])
                && ! Category::query()->where('financial_account_id', $transaction->financial_account_id)->whereNull('archived_at')->whereKey($transaction->category_id)->exists()) {
                throw ValidationException::withMessages(['category_id' => 'Selecione uma categoria da sua conta.']);
            }
        });

        static::creating(function (self $transaction): void {
            $transaction->tithe_eligible ??= TitheEligibility::forCategory(
                $transaction->category()->where('financial_account_id', $transaction->financial_account_id)->first(),
                $transaction->type,
            );
        });

        static::updating(function (self $transaction): void {
            if ($transaction->isDirty(['financial_account_id', 'type', 'category_id', 'amount', 'date', 'status', 'tithe_eligible', 'tithe_calculation_id', 'deleted_at'])) {
                $transaction->guardTitheSnapshot();
            }
        });
        static::deleting(fn (self $transaction) => $transaction->guardTitheSnapshot());
    }

    public function activeTitheReservations(): BelongsToMany
    {
        return $this->belongsToMany(TitheCalculation::class, 'tithe_calculation_items')
            ->wherePivotNull('released_at')
            ->whereIn('tithe_calculations.state', ['OPEN', 'COMPLETED'])
            ->whereIn('tithe_calculations.financial_account_id', self::query()
                ->select('financial_account_id')->whereColumn('transactions.id', 'tithe_calculation_items.transaction_id'));
    }

    public function activeTitheDeliveries(): BelongsToMany
    {
        return $this->belongsToMany(TitheCalculation::class, 'tithe_delivery_allocations')
            ->wherePivotNull('released_at')->whereIn('tithe_calculations.state', ['OPEN', 'COMPLETED']);
    }

    public function completedTitheCalculations(): BelongsToMany
    {
        return $this->activeTitheReservations()->where('tithe_calculations.state', 'COMPLETED');
    }

    public function getTithedAttribute(): bool
    {
        return $this->completedTitheCalculations()->exists();
    }

    private function guardTitheSnapshot(): void
    {
        if ($this->activeTitheReservations()->exists() || $this->activeTitheDeliveries()->exists()) {
            throw ValidationException::withMessages([
                'amount' => 'Esta movimentação está reservada ou vinculada a um cálculo de dízimo.',
            ]);
        }
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'date' => 'date',
            'purpose' => Purpose::class,
            'tithe_eligible' => 'boolean',
            'type' => TransactionType::class,
            'geo_city_id' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }

    public function installmentGroup(): BelongsTo
    {
        return $this->belongsTo(InstallmentGroup::class, 'installment_group_id');
    }

    public function recurringTransaction(): BelongsTo
    {
        return $this->belongsTo(RecurringTransaction::class, 'recurring_transaction_id');
    }

    public function titheCalculation(): BelongsTo
    {
        return $this->belongsTo(TitheCalculation::class, 'tithe_calculation_id');
    }

    public function titheCalculations(): BelongsToMany
    {
        return $this->belongsToMany(
            TitheCalculation::class,
            'tithe_calculation_transaction',
            'transaction_id',
            'tithe_calculation_id',
        );
    }

    public function commitments(): BelongsToMany
    {
        return $this->belongsToMany(Commitment::class, 'commitment_transaction')
            ->withPivot('amount');
    }
}
