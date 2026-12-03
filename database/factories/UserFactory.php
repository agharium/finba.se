<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function configure(): static
    {
        return $this->afterCreating(function (User $user): void {
            $settings = $user->settings ?? [];
            if (! array_intersect(['tither', 'contributions', 'accounts_receivable'], array_keys($settings))) {
                return;
            }

            $account = $user->personalFinancialAccount();
            $legacy = (bool) ($settings['tither'] ?? false);
            $account->update(['settings' => [
                ...$account->settings,
                'contributions' => array_replace(array_fill_keys(
                    ['enabled', 'tithes', 'offerings', 'firstfruits', 'offering_goal'], $legacy,
                ), $settings['contributions'] ?? []),
                'accounts_receivable' => (bool) ($settings['accounts_receivable'] ?? false),
            ]]);

            unset($settings['tither'], $settings['contributions'], $settings['accounts_receivable']);
            $user->update(['settings' => $settings]);
        });
    }

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'username' => null,
            'password' => static::$password ??= Hash::make('password'),
            'avatar' => null,
            'locale' => 'en',
        ];
    }
}
