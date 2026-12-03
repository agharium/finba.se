<?php

use App\Enums\Purpose;
use App\Models\Category;
use App\Models\User;
use App\Services\FirstfruitsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('calculates firstfruits from historical tithe due using the days of the competence year', function (int $year, string $expected) {
    expect(app(FirstfruitsService::class)->calculate('800.00', Carbon::create($year, 2, 15)))->toBe($expected);
})->with([[2025, '263.01'], [2024, '262.30']]);

it('rejects firstfruits for new categories and keeps legacy data readable', function () {
    $user = User::factory()->create();
    $attributes = ['financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'name' => 'Categoria', 'types' => ['INCOME']];
    $category = Category::query()->create($attributes);

    expect(array_keys(Purpose::categoryOptions()))->toBe(['TITHE', 'OFFERING'])
        ->and(fn () => Category::query()->create([...$attributes, 'purpose' => Purpose::FIRSTFRUITS]))
        ->toThrow(ValidationException::class);

    DB::table('categories')->where('id', $category->id)->update(['purpose' => 'FIRSTFRUITS']);
    $category->refresh()->update(['name' => 'Legado']);

    expect($category->fresh()->purpose)->toBe(Purpose::FIRSTFRUITS);
});
