<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Category;

class TitheEligibility
{
    public static function categoryDefault(?string $userId, ?string $categoryId, TransactionType|string|null $type): bool
    {
        if (! $userId || ! $categoryId || ! ($type = TransactionType::fromState($type))) {
            return false;
        }

        $category = Category::query()->where('user_id', $userId)->find($categoryId);
        $key = $type === TransactionType::INCOME ? 'tithe_income_default' : 'tithe_expense_default';

        return in_array($type->value, $category?->types ?? [], true) && (bool) $category->$key;
    }
}
