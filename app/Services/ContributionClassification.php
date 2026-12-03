<?php

namespace App\Services;

use App\Enums\Purpose;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContributionClassification
{
    public function explicitFor(FinancialAccountContext $context): array
    {
        $context->authorize();

        return DB::table('contribution_categories')
            ->join('categories', 'categories.id', '=', 'contribution_categories.category_id')
            ->where('categories.financial_account_id', $context->account->id)
            ->pluck('modality', 'category_id')->all();
    }

    public function effectiveFor(FinancialAccountContext $context): array
    {
        $context->authorize();

        $categories = $context->records(Category::class)->get()->keyBy('id');
        $explicit = $this->explicitFor($context);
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

    public function save(FinancialAccountContext $context, array $fields): void
    {
        $context->write(function () use ($context, $fields): void {
            $original = $explicit = $this->explicitFor($context);
            $allowed = $context->records(Category::class)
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

            $removed = array_diff_key($original, $explicit);
            if ($removed !== []) {
                DB::table('contribution_categories')->whereIn('category_id', array_keys($removed))->delete();
            }
            foreach ($explicit as $id => $value) {
                if (! array_key_exists($id, $original)) {
                    DB::table('contribution_categories')->insert(['category_id' => $id, 'modality' => $value]);
                } elseif ($original[$id] !== $value) {
                    DB::table('contribution_categories')->where('category_id', $id)->update(['modality' => $value]);
                }
            }
        }, master: true);
    }
}
