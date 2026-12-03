<?php

namespace App\Policies;

use App\Models\FinancialAccount;
use App\Models\User;

class FinancialAccountPolicy
{
    public function view(User $actor, FinancialAccount $account): bool
    {
        return $account->members()->whereKey($actor->getKey())->exists();
    }

    public function administer(User $actor, FinancialAccount $account): bool
    {
        return $account->members()->whereKey($actor->getKey())->wherePivot('role', 'MASTER')->exists();
    }
}
