<?php

use App\Enums\Purpose;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FirstfruitsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function createFirstfruitsIncome(User $user, float $amount, Carbon $date, array $attributes = []): void
{
    Transaction::query()->create([
        'user_id' => $user->id,
        'type' => 'INCOME',
        'amount' => $amount,
        'date' => $date,
        'status' => 'PAID',
        ...$attributes,
    ]);
}

it('calculates firstfruits using the year of the selected month', function (int $year, string $expected) {
    $user = User::factory()->create();
    $month = Carbon::create($year, 2, 15);

    createFirstfruitsIncome($user, 200.01, $month->copy()->startOfMonth(), ['purpose' => Purpose::TITHE]);
    createFirstfruitsIncome($user, 800, $month->copy()->endOfMonth(), ['purpose' => Purpose::TITHE]);

    expect(app(FirstfruitsService::class)->forMonth($user->id, $month))->toBe($expected)
        ->and($month->day)->toBe(15)
        ->and(Transaction::query()->count())->toBe(2);
})->with([[2025, '328.77'], [2024, '327.87']]);

it('ignores offerings, other income, unpaid tithes, expenses, other months and other owners', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $month = Carbon::create(2025, 1, 15);

    createFirstfruitsIncome($user, 100, $month, ['purpose' => Purpose::OFFERING]);
    createFirstfruitsIncome($user, 100, $month);
    createFirstfruitsIncome($user, 100, $month, ['purpose' => Purpose::TITHE, 'status' => 'PENDING']);
    createFirstfruitsIncome($user, 100, $month, ['type' => 'EXPENSE', 'purpose' => Purpose::TITHE]);
    createFirstfruitsIncome($user, 100, $month->copy()->addMonth(), ['purpose' => Purpose::TITHE]);
    createFirstfruitsIncome($other, 365, $month, ['purpose' => Purpose::TITHE]);

    $service = app(FirstfruitsService::class);
    expect($service->forMonth($user->id, $month))->toBe('0.00')
        ->and($service->forMonth($other->id, $month))->toBe('120.00');
});

it('rejects firstfruits for new categories and keeps legacy data readable', function () {
    $user = User::factory()->create();
    $attributes = ['user_id' => $user->id, 'name' => 'Categoria', 'types' => ['INCOME']];
    $category = Category::query()->create($attributes);

    expect(array_keys(Purpose::categoryOptions()))->toBe(['TITHE', 'OFFERING'])
        ->and(fn () => Category::query()->create([...$attributes, 'purpose' => Purpose::FIRSTFRUITS]))
        ->toThrow(ValidationException::class);

    DB::table('categories')->where('id', $category->id)->update(['purpose' => 'FIRSTFRUITS']);
    $category->refresh()->update(['name' => 'Legado']);

    expect($category->fresh()->purpose)->toBe(Purpose::FIRSTFRUITS);
});
