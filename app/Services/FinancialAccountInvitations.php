<?php

namespace App\Services;

use App\Models\FinancialAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FinancialAccountInvitations
{
    public function issue(User $actor, FinancialAccount $account, string $email): string
    {
        $email = validator(['email' => Str::lower(trim($email))], ['email' => 'required|email|max:254'])->validate()['email'];

        return (new FinancialAccountContext($actor, $account))->write(function () use ($actor, $account, $email): string {
            if ($account->members()->whereRaw('lower(users.email) = ?', [$email])->exists()) {
                throw ValidationException::withMessages(['email' => 'Este endereço já participa da conta.']);
            }

            DB::table('financial_account_invitations')->where('financial_account_id', $account->id)
                ->where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
            $token = bin2hex(random_bytes(32));
            DB::table('financial_account_invitations')->insert([
                'id' => (string) Str::uuid(),
                'financial_account_id' => $account->id,
                'invited_by' => $actor->id,
                'email' => $email,
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addDays(7),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $token;
        }, master: true);
    }

    public function accept(User $actor, string $token): FinancialAccount
    {
        $this->requireInvitation(preg_match('/\A[a-f0-9]{64}\z/', $token) === 1);
        $hash = hash('sha256', $token);

        return DB::transaction(function () use ($actor, $hash): FinancialAccount {
            $reference = DB::table('financial_account_invitations')->where('token_hash', $hash)->first();
            $this->requireInvitation($reference !== null);
            $account = FinancialAccount::query()->whereKey($reference->financial_account_id)->lockForUpdate()->firstOrFail();
            $invitation = DB::table('financial_account_invitations')->where('id', $reference->id)->lockForUpdate()->first();
            $identity = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->requireInvitation($invitation !== null
                && $invitation->accepted_at === null && $invitation->revoked_at === null
                && now()->lt($invitation->expires_at) && $identity->hasVerifiedEmail()
                && Str::lower($identity->email) === $invitation->email
                && ! $account->members()->whereKey($identity->id)->exists());

            return app(FinancialWriteAudit::class)->as($identity->id, function () use ($account, $identity, $invitation): FinancialAccount {
                $account->members()->attach($identity->id, ['role' => 'MEMBER']);
                DB::table('financial_account_invitations')->where('id', $invitation->id)->update([
                    'accepted_by' => $identity->id, 'accepted_at' => now(), 'updated_at' => now(),
                ]);

                return $account;
            });
        });
    }

    public function revoke(User $actor, FinancialAccount $account, string $invitationId): void
    {
        (new FinancialAccountContext($actor, $account))->write(function () use ($account, $invitationId): void {
            DB::table('financial_account_invitations')->where('financial_account_id', $account->id)
                ->where('id', $invitationId)->whereNull('accepted_at')->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
        }, master: true);
    }

    private function requireInvitation(bool $valid): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['invite' => 'O convite está indisponível para esta identidade.']);
        }
    }
}
