<?php

namespace App\Models;

use App\Enums\AmountMode;
use App\Enums\RecurringFrequency;
use App\Enums\TransactionType;
use App\Models\Concerns\BelongsToFinancialAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'financial_account_id', 'user_id',
    'name',
    'type',
    'amount_mode',
    'amount',
    'category_id',
    'person_id',
    'frequency',
    'next_occurrence_at',
    'is_active',
])]
class RecurringTransaction extends Model
{
    use BelongsToFinancialAccount;
    use HasUuids;
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'next_occurrence_at' => 'date',
            'is_active' => 'boolean',
            'amount_mode' => AmountMode::class,
            'frequency' => RecurringFrequency::class,
            'type' => TransactionType::class,
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function commitments(): HasMany
    {
        return $this->hasMany(Commitment::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}
