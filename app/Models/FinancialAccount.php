<?php

namespace App\Models;

use App\Models\Concerns\TracksUpdatedBy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class FinancialAccount extends Model
{
    use HasUuids;
    use TracksUpdatedBy;

    protected $fillable = ['name', 'settings'];

    public function resolveRouteBinding($value, $field = null)
    {
        return Str::isUuid($value) ? parent::resolveRouteBinding($value, $field) : null;
    }

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function people(): HasMany
    {
        return $this->hasMany(Person::class);
    }

    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'financial_account_memberships')
            ->withPivot('role')->withTimestamps();
    }
}
