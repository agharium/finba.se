<?php

namespace App\Http\Controllers;

use App\Filament\Pages\FinancialAccounts;
use App\Filament\Support\FinancialAccountSelection;
use App\Services\FinancialAccountInvitations;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class FinancialAccountInvitationController extends Controller
{
    public function show(Request $request, string $token): Response
    {
        if (! $request->user()) {
            return redirect()->guest(Filament::getLoginUrl(), headers: $this->headers());
        }

        if (! $request->user()->hasVerifiedEmail()) {
            $request->session()->put('url.intended', route('financial-account-invitations.show', $token));

            return redirect()->to(Filament::getEmailVerificationPromptUrl(), headers: $this->headers());
        }

        return response()->view('financial-account-invitation', ['token' => $token], headers: $this->headers());
    }

    public function accept(Request $request, FinancialAccountInvitations $invitations, string $token): RedirectResponse
    {
        if (! $request->user()) {
            return redirect()->guest(route('financial-account-invitations.show', $token), headers: $this->headers());
        }

        $account = $invitations->accept($request->user(), $token);

        FinancialAccountSelection::select($request->user(), $account);

        return redirect(FinancialAccounts::getUrl())->with('status', 'Convite aceito.')->withHeaders($this->headers());
    }

    private function headers(): array
    {
        return ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];
    }
}
