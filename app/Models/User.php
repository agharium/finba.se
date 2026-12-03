<?php

namespace App\Models;

use App\Enums\Locale;
use App\Notifications\VerifyEmail;
use App\Services\ContributionSettings;
use App\Services\FinancialAccounts;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasDefaultTenant;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'username', 'password', 'avatar', 'locale', 'timezone', 'settings', 'email_verified_at', 'geo_city_id', 'onboarding_completed_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAvatar, HasDefaultTenant, HasLocalePreference, HasTenants, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, Notifiable;

    protected static function booted(): void
    {
        static::created(fn (User $user) => app(FinancialAccounts::class)->personal($user));

        static::saving(function (User $user): void {
            if ($user->exists && $user->isDirty('email')) {
                $user->email_verified_at = null;
            }

            $user->locale = Locale::fromNullable($user->locale)->value;

        });
    }

    public function save(array $options = [])
    {
        if ($this->exists) {
            return parent::save($options);
        }

        return DB::transaction(fn () => parent::save($options));
    }

    public function financialAccounts(): BelongsToMany
    {
        return $this->belongsToMany(FinancialAccount::class, 'financial_account_memberships')
            ->withPivot('role')->withTimestamps();
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->financialAccounts()->orderBy('name')->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof FinancialAccount && $this->financialAccounts()->whereKey($tenant->getKey())->exists();
    }

    public function getDefaultTenant(Panel $panel): ?Model
    {
        $remembered = $this->settings['last_financial_account_id'] ?? null;
        if (is_string($remembered) && Str::isUuid($remembered)) {
            $account = $this->financialAccounts()->whereKey($remembered)->first();
            if ($account !== null) {
                return $account;
            }
        }

        return $this->personalFinancialAccount();
    }

    public function personalFinancialAccount(): FinancialAccount
    {
        return $this->financialAccounts()->where('financial_accounts.personal_user_id', $this->getKey())->firstOrFail();
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'onboarding_completed_at' => 'datetime',
            'password' => 'hashed',
            'settings' => 'array',
            'geo_city_id' => 'integer',
        ];
    }

    public function preferredLocale(): string
    {
        return Locale::fromNullable($this->locale)->value;
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmail);
    }

    public function hasSetting(string $key): bool
    {
        return (bool) ($this->settings[$key] ?? false);
    }

    public function hasCompletedOnboarding(): bool
    {
        return $this->onboarding_completed_at !== null;
    }

    public function hasAdvancedMode(): bool
    {
        return $this->hasSetting('advanced');
    }

    public function isTither(): bool
    {
        return ContributionSettings::for($this->personalFinancialAccount())['enabled'];
    }

    public function usesAccountsReceivable(): bool
    {
        return $this->hasAdvancedMode() && (bool) ($this->personalFinancialAccount()->settings['accounts_receivable'] ?? false);
    }

    public function setSetting(string $key, bool $value): void
    {
        $settings = $this->settings ?? [];
        $settings[$key] = $value;
        $this->settings = $settings;
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->avatar
        ? preg_replace('/=s\d+-c$/', '=s40-c', $this->avatar)
        : null;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    public function getPersonalFinancialAccountIdAttribute(): ?string
    {
        return $this->exists ? $this->personalFinancialAccount()->id : null;
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class, 'financial_account_id', 'personal_financial_account_id')->withAttributes(['user_id' => $this->id], asConditions: false);
    }

    public function people(): HasMany
    {
        return $this->hasMany(Person::class, 'financial_account_id', 'personal_financial_account_id')->withAttributes(['user_id' => $this->id], asConditions: false);
    }

    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class, 'financial_account_id', 'personal_financial_account_id')->withAttributes(['user_id' => $this->id], asConditions: false);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'financial_account_id', 'personal_financial_account_id')->withAttributes(['user_id' => $this->id], asConditions: false);
    }

    public function providers(): HasMany
    {
        return $this->hasMany(UserProvider::class);
    }

    public function feedback(): HasMany
    {
        return $this->hasMany(Feedback::class);
    }
}
