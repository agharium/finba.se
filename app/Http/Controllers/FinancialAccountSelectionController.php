<?php

namespace App\Http\Controllers;

use App\Filament\Pages\Dashboard;
use App\Filament\Support\FinancialAccountSelection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

final class FinancialAccountSelectionController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $input = $request->validate(['account' => 'required|uuid', 'page' => 'nullable|string|max:180']);
        $user = $request->user();
        $account = $user->financialAccounts()->whereKey($input['account'])->firstOrFail();
        FinancialAccountSelection::select($user, $account);

        $name = $input['page'] ?? '';
        $target = Route::getRoutes()->getByName($name);
        if (str_starts_with($name, 'filament.admin.')
            && ! str_starts_with($name, 'filament.admin.auth.')
            && $target && in_array('GET', $target->methods(), true) && $target->parameterNames() === []) {
            return redirect()->route($name, status: 303);
        }

        return redirect(Dashboard::getUrl(), 303);
    }
}
