<?php

namespace App\Filament\Support;

use App\Models\FinancialAccount;
use App\Models\User;
use App\Services\FinancialAccountContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;

final class ActiveFinancialAccount
{
    public static function context(): FinancialAccountContext
    {
        $actor = Filament::auth()->user();
        $account = Filament::getTenant();
        abort_unless($actor instanceof User && $account instanceof FinancialAccount, 404);

        $key = 'financial_context.'.$actor->id.'.'.$account->id;
        $request = request();
        $context = $request->attributes->get($key);
        if (! $context instanceof FinancialAccountContext) {
            $context = new FinancialAccountContext($actor, $account);
            $context->authorize();
            $request->attributes->set($key, $context);
        }

        return $context;
    }

    public static function hasMultipleParticipants(): bool
    {
        $account = self::context()->account;
        $key = 'shared_financial_account.'.$account->id;
        $request = request();
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, $account->members()->offset(1)->limit(1)->exists());
        }

        return $request->attributes->getBoolean($key);
    }

    public static function hasAdvancedFeatures(): bool
    {
        $context = self::context();

        return $context->actor->hasAdvancedMode() || $context->account->personal_user_id === null || self::hasMultipleParticipants();
    }

    public static function canAdminister(): bool
    {
        $context = self::context();

        return Gate::forUser($context->actor)->allows('administer', $context->account);
    }
}
