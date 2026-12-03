<?php

namespace Database\Factories;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Transaction>
 */
class TransactionFactory extends Factory
{
    protected $model = Transaction::class;

    public function definition(): array
    {
        return [
            'amount' => fake()->randomFloat(2, 10, 5_000),
            'type' => fake()->randomElement(TransactionType::cases())->value,
            'description' => fake()->optional()->sentence(),
            'user_id' => User::factory(),
            'financial_account_id' => fn (array $attributes) => User::query()->findOrFail($attributes['user_id'])->personalFinancialAccount()->id,
            'category_id' => null,
            'person_id' => null,
            'loan_id' => null,
            'installment' => null,
        ];
    }
}
