<?php

namespace App\Services;

use App\Enums\Purpose;
use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContributionClassification
{
    public function explicitFor(User $user): array
    {
        return DB::table('contribution_categories')
            ->join('categories', 'categories.id', '=', 'contribution_categories.category_id')
            ->where('categories.user_id', $user->id)
            ->pluck('modality', 'category_id')->all();
    }

    public function effectiveFor(User $user): array
    {
        $categories = Category::query()->where('user_id', $user->id)->get()->keyBy('id');
        $explicit = $this->explicitFor($user);
        $resolved = [];

        foreach ($categories as $category) {
            $id = $category->id;
            $seen = [];

            while ($node = $categories->get($id)) {
                if (isset($seen[$id]) || ! in_array('EXPENSE', $node->types ?? [], true)) {
                    break;
                }

                if (array_key_exists($id, $explicit)) {
                    if ($explicit[$id] !== null) {
                        $resolved[$category->id] = ['modality' => $explicit[$id], 'source' => $id];
                    }
                    break;
                }

                $seen[$id] = true;
                $id = $node->parent_id;
            }
        }

        return $resolved;
    }

    public function save(User $user, array $fields): void
    {
        DB::transaction(function () use ($user, $fields): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $explicit = $this->explicitFor($user);
            $allowed = Category::query()->where('user_id', $user->id)
                ->whereJsonContains('types', 'EXPENSE')->pluck('id')->all();

            foreach ($fields as $key => $ids) {
                if (! in_array($key, ['TITHE', 'OFFERING', 'FIRSTFRUITS', 'NONE'], true) || ! is_array($ids)) {
                    throw ValidationException::withMessages(['classification.'.$key => 'Selecione categorias de despesa da sua conta.']);
                }
                $modality = $key === 'NONE' ? null : Purpose::from($key)->value;
                $explicit = array_filter($explicit, fn ($value) => $value !== $modality);
            }

            foreach ($fields as $key => $ids) {
                $modality = $key === 'NONE' ? null : Purpose::from($key)->value;
                foreach ($ids as $id) {
                    if (! in_array($id, $allowed, true) || array_key_exists($id, $explicit)) {
                        throw ValidationException::withMessages(['classification.'.$key => 'Cada categoria deve ser uma despesa da sua conta e pertencer a uma única modalidade.']);
                    }
                    $explicit[$id] = $modality;
                }
            }

            DB::table('contribution_categories')
                ->whereIn('category_id', Category::query()->where('user_id', $user->id)->select('id'))
                ->delete();
            foreach ($explicit as $id => $value) {
                DB::table('contribution_categories')->insert(['category_id' => $id, 'modality' => $value]);
            }
        });
    }
}
