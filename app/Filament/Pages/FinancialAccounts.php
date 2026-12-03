<?php

namespace App\Filament\Pages;

use App\Filament\Support\ActiveFinancialAccount;
use App\Filament\Support\FinancialAccountSelection;
use App\Filament\Support\SessionPage;
use App\Models\FinancialAccount;
use App\Notifications\FinancialAccountInvitation;
use App\Services\FinancialAccountInvitations;
use App\Services\FinancialAccounts as Accounts;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as Delivery;
use Illuminate\Support\Str;
use Illuminate\View\View;

class FinancialAccounts extends SessionPage
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?string $title = 'Contas financeiras';

    protected static ?string $slug = 'contas-financeiras';

    protected string $view = 'filament.pages.financial-accounts';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createAccount')->label('Criar conta')
                ->schema([TextInput::make('name')->label('Nome')->required()->maxLength(255)])
                ->action(function (array $data): void {
                    $account = app(Accounts::class)->create(auth()->user(), $data['name']);
                    FinancialAccountSelection::select(auth()->user(), $account);
                    $this->redirect(static::getUrl(), navigate: false);
                }),
            Action::make('inviteMember')->label('Convidar participante')
                ->visible(fn (): bool => $this->mayAdminister())
                ->authorize(fn (): bool => $this->mayAdminister())
                ->schema([TextInput::make('email')->label('E-mail')->email()->required()->maxLength(254)])
                ->action(function (array $data): void {
                    $email = mb_strtolower(trim($data['email']));
                    $token = app(FinancialAccountInvitations::class)->issue(auth()->user(), $this->selectedAccount(), $email);
                    Delivery::route('mail', $email)->notify(new FinancialAccountInvitation($token));
                    Notification::make()->title('Convite enviado')->success()->send();
                }),
        ];
    }

    public function selectedAccount(): FinancialAccount
    {
        return ActiveFinancialAccount::context()->account;
    }

    public function mayAdminister(): bool
    {
        return ActiveFinancialAccount::canAdminister();
    }

    public function revokeInvitation(string $invitationId): void
    {
        abort_unless($this->mayAdminister(), 403);
        abort_unless(Str::isUuid($invitationId), 404);
        app(FinancialAccountInvitations::class)->revoke(auth()->user(), $this->selectedAccount(), $invitationId);
    }

    public function removeMember(string $memberId): void
    {
        abort_unless($this->mayAdminister(), 403);
        abort_unless(Str::isUuid($memberId), 404);
        $account = $this->selectedAccount();
        $member = $account->members()->whereKey($memberId)->firstOrFail();
        app(Accounts::class)->removeMember(auth()->user(), $account, $member);
    }

    public function render(): View
    {
        $account = $this->selectedAccount();
        $admin = $this->mayAdminister();

        return parent::render()->with([
            'account' => $account,
            'members' => $account->members()->orderBy('name')->get(),
            'admin' => $admin,
            'invitations' => $admin
                ? DB::table('financial_account_invitations')->where('financial_account_id', $account->id)
                    ->orderByDesc('created_at')->get(['id', 'email', 'accepted_at', 'revoked_at', 'expires_at'])
                : collect(),
        ]);
    }
}
