<?php

namespace App\Http\Middleware;

use App\Filament\Support\FinancialAccountSelection;
use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class ResolveFinancialAccount
{
    public const SELECTION = 'resolved_financial_account_selection';

    public function handle(Request $request, Closure $next): mixed
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        $selection = FinancialAccountSelection::current($user);
        $id = $selection['account'] ?? null;
        $account = is_string($id) && Str::isUuid($id)
            ? $user->financialAccounts()->whereKey($id)->first()
            : null;
        if (! $account) {
            abort_if(request()->routeIs('*livewire.update') || ! $request->isMethodSafe(), 409, FinancialAccountSelection::RELOAD, FinancialAccountSelection::CONFLICT_HEADERS);
            $account = $user->getDefaultTenant(Filament::getCurrentOrDefaultPanel());
            $selection = FinancialAccountSelection::select($user, $account);
        }

        Filament::setTenant($account);
        // A replay uses a cloned route request. Livewire itself reads the actual request.
        request()->attributes->set(self::SELECTION, $selection);

        $response = $next($request);
        if ($response instanceof Response) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
