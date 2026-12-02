<?php

namespace App\Models;

use App\Enums\Purpose;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

#[Fillable(['name', 'types', 'purpose', 'user_id', 'parent_id'])]
class Category extends Model
{
    use HasUuids;

    protected $table = 'categories';

    protected static function booted(): void
    {
        static::saving(function (self $category): void {
            if ($category->isDirty('purpose') && $category->purpose === Purpose::FIRSTFRUITS) {
                throw ValidationException::withMessages(['purpose' => __('contributions.invalid_category_purpose')]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'types' => 'array',
            'purpose' => Purpose::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
