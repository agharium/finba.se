<?php

namespace App\Services;

use App\Models\FinancialAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class FinancialAccounts
{
    public function personal(User $user): FinancialAccount
    {
        return DB::transaction(function () use ($user): FinancialAccount {
            $owner = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $account = FinancialAccount::query()->where('personal_user_id', $owner->id)->first();
            if ($account) {
                return $account;
            }

            $account = new FinancialAccount([
                'name' => 'Conta pessoal',
                'settings' => [],
            ]);
            $account->forceFill(['personal_user_id' => $owner->id])->save();
            $account->members()->attach($owner->id, ['role' => 'MASTER']);

            return $account;
        });
    }

    public function create(User $actor, string $name): FinancialAccount
    {
        $data = validator(['name' => trim($name)], ['name' => 'required|string|max:255'])->validate();

        return DB::transaction(fn () => app(FinancialWriteAudit::class)->as($actor->id, function () use ($actor, $data): FinancialAccount {
            $account = FinancialAccount::query()->create([...$data, 'settings' => []]);
            $account->members()->attach($actor->getKey(), ['role' => 'MASTER']);

            return $account;
        }));
    }

    public function setAccountsReceivable(FinancialAccountContext $context, bool $enabled): void
    {
        $context->write(function () use ($context, $enabled): void {
            $account = $context->account->fresh();
            $account->update(['settings' => [...$account->settings, 'accounts_receivable' => $enabled]]);
        }, master: true);
    }

    public function authorize(User $actor, FinancialAccount $account, bool $master = false): void
    {
        Gate::forUser($actor)->authorize($master ? 'administer' : 'view', $account);
    }

    public function removeMember(User $actor, FinancialAccount $account, User $member): void
    {
        DB::transaction(function () use ($actor, $account, $member): void {
            FinancialAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $account, master: true);

            if ($actor->is($member)) {
                throw ValidationException::withMessages(['member' => 'O master não pode deixar a conta sem transferência de titularidade.']);
            }

            $account->members()->wherePivot('role', 'MEMBER')->detach($member->getKey());
        });
    }
}
