<?php

namespace Tests;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    public function be(Authenticatable $user, $guard = null)
    {
        parent::be($user, $guard);

        if ($user instanceof User && $user->exists && Schema::hasTable('financial_accounts')) {
            // Direct Livewire tests bypass the panel route middleware.
            Filament::setTenant($user->personalFinancialAccount());
        }

        return $this;
    }
}
