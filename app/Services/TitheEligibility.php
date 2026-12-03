<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Category;

class TitheEligibility
{
    public static function forContext(FinancialAccountContext $context, ?string $categoryId, TransactionType|string|null $type): bool
    {
        $category = $context->records(Category::class)->find($categoryId);

        return self::forCategory($category, $type);
    }

    public static function forCategory(?Category $category, TransactionType|string|null $type): bool
    {
        if (! $category || ! ($type = TransactionType::fromState($type))) {
            return false;
        }

        $key = $type === TransactionType::INCOME ? 'tithe_income_default' : 'tithe_expense_default';

        return in_array($type->value, $category->types ?? [], true) && (bool) $category->$key;
    }
}
