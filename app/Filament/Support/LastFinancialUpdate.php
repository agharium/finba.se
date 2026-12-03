<?php

namespace App\Filament\Support;

use Filament\Actions\Action;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

final class LastFinancialUpdate
{
    public static function apply(Action $action): void
    {
        $action->modalContentFooter(function (?Model $record): ?View {
            if (! $record || ! method_exists($record, 'updatedBy')) {
                return null;
            }

            if (! ActiveFinancialAccount::hasMultipleParticipants()
                || (string) $record->financial_account_id !== (string) ActiveFinancialAccount::context()->account->id) {
                return null;
            }

            $current = $record->fresh(['updatedBy']);
            $date = $current?->updated_at ?? $current?->created_at;
            if (! $date) {
                return null;
            }

            return view('filament.components.last-financial-update', [
                'name' => filled($current->updatedBy?->name) ? $current->updatedBy->name : 'Sistema',
                'date' => $date->copy()->setTimezone(auth()->user()?->timezone ?: config('app.timezone')),
            ]);
        });
    }
}
