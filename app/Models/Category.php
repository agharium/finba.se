<?php

namespace App\Models;

use App\Enums\Purpose;
use App\Models\Concerns\BelongsToFinancialAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Fillable(['name', 'types', 'tithe_income_default', 'tithe_expense_default', 'purpose', 'financial_account_id', 'user_id', 'parent_id'])]
class Category extends Model
{
    use BelongsToFinancialAccount;
    use HasUuids;

    protected $table = 'categories';

    protected static function booted(): void
    {
        static::saving(function (self $category): void {
            if ($category->isDirty('purpose') && $category->purpose === Purpose::FIRSTFRUITS) {
                throw ValidationException::withMessages(['purpose' => __('contributions.invalid_category_purpose')]);
            }

            if ($category->exists && $category->isDirty('financial_account_id')) {
                throw ValidationException::withMessages(['financial_account_id' => 'A conta de uma categoria existente é imutável.']);
            }

            if ($category->isDirty('parent_id') && $category->parent_id !== null) {
                $ancestors = [$category->id => true];
                $parentId = $category->parent_id;

                while ($parentId !== null) {
                    $parent = self::query()->where('financial_account_id', $category->financial_account_id)->find($parentId);
                    if (! $parent || isset($ancestors[$parentId])) {
                        throw ValidationException::withMessages(['parent_id' => 'A categoria pai deve pertencer à sua conta e não pode formar um ciclo.']);
                    }
                    $ancestors[$parentId] = true;
                    $parentId = $parent->parent_id;
                }
            }
        });
    }

    public function save(array $options = [])
    {
        return $this->lockOwner(fn () => parent::save($options));
    }

    public function delete()
    {
        return $this->lockOwner(function () {
            if ($this->transactions()->exists() || $this->children()->exists()) {
                throw ValidationException::withMessages(['category' => 'Arquive a categoria para preservar as movimentações e a hierarquia.']);
            }

            return parent::delete();
        });
    }

    public function archive(): bool
    {
        return $this->forceFill(['archived_at' => now()])->save();
    }

    private function lockOwner(\Closure $operation): mixed
    {
        return DB::transaction(function () use ($operation) {
            FinancialAccount::query()->whereKey($this->getRawOriginal('financial_account_id') ?? $this->financial_account_id)
                ->lockForUpdate()->firstOrFail();

            return $operation();
        });
    }

    protected function casts(): array
    {
        return [
            'types' => 'array',
            'archived_at' => 'datetime',
            'tithe_income_default' => 'boolean',
            'tithe_expense_default' => 'boolean',
            'purpose' => Purpose::class,
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function people(): BelongsToMany
    {
        return $this->belongsToMany(Person::class, 'category_person')
            ->using(CategoryPerson::class)
            ->withPivot('user_id');
    }

    public function descendantsIds(): array
    {
        $ids = [];

        $this->loadMissing('children');

        foreach ($this->children as $child) {
            $ids[] = $child->id;

            $ids = array_merge($ids, $child->descendantsIds());
        }

        return $ids;
    }
}
