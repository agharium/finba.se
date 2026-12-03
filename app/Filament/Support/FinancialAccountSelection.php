<?php

namespace App\Filament\Support;

use App\Models\FinancialAccount;
use App\Models\User;
use App\Services\FinancialAccountContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FinancialAccountSelection
{
    public const CONFLICT_HEADERS = ['X-Financial-Selection-Changed' => '1'];

    public const RELOAD = 'A conta financeira ativa foi alterada ou ficou indisponível. Recarregue a página antes de continuar.';

    public static function current(User $user): ?array
    {
        return session()->get('active_financial_account.'.$user->id);
    }

    public static function select(User $user, FinancialAccount $account): array
    {
        $context = new FinancialAccountContext($user, $account);

        $context->write(function () use ($user, $account): void {
            DB::table('users')->where('id', $user->id)->update([
                'settings->last_financial_account_id' => $account->id,
            ]);
        });

        $selection = ['account' => $account->id, 'generation' => (string) Str::uuid()];
        session()->put('active_financial_account.'.$user->id, $selection);

        return $selection;
    }
}
