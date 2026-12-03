<?php

namespace App\Filament\Forms;

use App\Filament\Support\ActiveFinancialAccount;
use App\Models\Transaction;
use App\Services\ContributionSettings;
use Filament\Forms\Components\Checkbox;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class TitheEligibilityFields
{
    public static function category(): array
    {
        return [
            Checkbox::make('tithe_income_default')
                ->label('Esta categoria representa receitas dizimáveis.')
                ->helperText('Receitas desta categoria entram na base por padrão.')
                ->visible(fn (Get $get): bool => self::visible() && in_array('INCOME', $get('types') ?? [], true)),
            Checkbox::make('tithe_expense_default')
                ->label('Esta categoria representa despesas dedutíveis no cálculo do dízimo.')
                ->helperText('Despesas desta categoria são descontadas da base por padrão.')
                ->visible(fn (Get $get): bool => self::visible() && in_array('EXPENSE', $get('types') ?? [], true)),
        ];
    }

    public static function transaction(): Checkbox
    {
        return Checkbox::make('tithe_eligible')
            ->label(fn (Get $get): string => $get('type') === 'EXPENSE'
                ? 'Descontar esta despesa da base de cálculo do dízimo.'
                : 'Considerar esta receita no cálculo do dízimo.')
            ->live()
            ->afterStateUpdated(fn (Set $set) => $set('tithe_eligibility_changed', true))
            ->dehydrated(fn (?Transaction $record, Get $get): bool => $record === null
                || $record->tithe_eligible !== null || $get('tithe_eligibility_changed') || $get('tithe_eligible'))
            ->visible(fn (Get $get): bool => self::visible() && filled($get('type')));
    }

    private static function visible(): bool
    {
        return auth()->user() && ContributionSettings::tracksBase(ActiveFinancialAccount::context()->account);
    }
}
