<?php

namespace App\Models\Concerns;

use App\Models\FinancialAccount;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

trait BelongsToFinancialAccount
{
    use TracksUpdatedBy;

    protected static function bootBelongsToFinancialAccount(): void
    {
        static::saving(function ($record): void {
            if ($record->financial_account_id === null || ($record->exists && $record->isDirty('financial_account_id'))) {
                throw ValidationException::withMessages(['financial_account_id' => 'Informe a conta financeira, que é imutável após o cadastro.']);
            }
        });
    }

    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class);
    }
}
