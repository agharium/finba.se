<?php

use App\Models\Category;
use App\Models\TitheCalculation;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ContributionClassification;
use App\Services\ContributionMetrics;
use App\Services\TransactionService;
use App\Support\DashboardMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function contributionEntry(User $user, string $type, string $amount, array $extra = []): Transaction
{
    return Transaction::query()->create([
        'user_id' => $user->id, 'type' => $type, 'amount' => $amount, 'status' => 'PAID',
        'date' => '2025-01-02', 'tithe_eligible' => true, ...$extra,
    ]);
}

it('keeps completed income and deductions out of new obligations without subtracting past deliveries', function () {
    $user = User::factory()->create(['settings' => ['tither' => true]]);
    $other = User::factory()->create();
    $month = Carbon::parse('2025-01-01');
    $income = contributionEntry($user, 'INCOME', '1000.00');
    $expense = contributionEntry($user, 'EXPENSE', '200.00');
    $category = Category::query()->create(['user_id' => $user->id, 'name' => 'Dízimo', 'types' => ['EXPENSE']]);
    app(ContributionClassification::class)->save($user, ['TITHE' => [$category->id]]);
    contributionEntry($user, 'EXPENSE', '80.00', ['category_id' => $category->id]);
    $calculation = TitheCalculation::query()->create([
        'user_id' => $user->id, 'period_start' => $month, 'period_end' => $month->copy()->endOfMonth(),
        'base_amount' => '800.00', 'tithe_amount' => '80.00', 'offering_target_amount' => '0.00',
        'offering_paid_amount' => '0.00', 'firstfruits_amount' => '0.00',
    ]);
    DB::table('tithe_calculations')->where('id', $calculation->id)->update(['state' => 'COMPLETED']);
    foreach ([[$income, 'INCOME'], [$expense, 'DEDUCTION']] as [$entry, $role]) {
        DB::table('tithe_calculation_items')->insert([
            'tithe_calculation_id' => $calculation->id, 'transaction_id' => $entry->id, 'role' => $role, 'amount' => $entry->amount,
        ]);
    }
    contributionEntry($user, 'INCOME', '500.00');
    contributionEntry($user, 'EXPENSE', '150.00');
    contributionEntry($other, 'INCOME', '900.00');
    contributionEntry($user, 'INCOME', '900.00', ['status' => 'PENDING']);
    contributionEntry($user, 'INCOME', '900.00', ['date' => '2025-01-30']);
    $summary = app(ContributionMetrics::class)->forMonth($user, $month, Carbon::parse('2025-01-20'));

    expect($summary['pending_base'])->toBe('350.00')
        ->and($summary['tithe_pending'])->toBe('35.00')
        ->and($summary['base'])->toBe('1150.00')
        ->and($summary['delivered']['TITHE'])->toBe('80.00')
        ->and(Transaction::query()->count())->toBe(8)
        ->and($income->tithed)->toBeTrue()->and($expense->tithed)->toBeTrue()
        ->and(fn () => $expense->delete())->toThrow(ValidationException::class);
    expect((new DashboardMetrics($user->id, $month))->monthlyTotals()['expense'])->toBe(430.0);
});

it('resolves classification dynamically with inheritance, override and explicit interruption', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $parent = Category::query()->create(['user_id' => $user->id, 'name' => 'Pai', 'types' => ['EXPENSE']]);
    $child = Category::query()->create(['user_id' => $user->id, 'name' => 'Filha', 'types' => ['EXPENSE'], 'parent_id' => $parent->id]);
    $foreign = Category::query()->create(['user_id' => $other->id, 'name' => 'Externa', 'types' => ['EXPENSE']]);
    $service = app(ContributionClassification::class);
    $service->save($user, ['TITHE' => [$parent->id]]);
    expect($service->effectiveFor($user)[$child->id])->toBe(['modality' => 'TITHE', 'source' => $parent->id]);
    $service->save($user, ['OFFERING' => [$child->id]]);
    expect($service->effectiveFor($user)[$child->id]['modality'])->toBe('OFFERING');
    $service->save($user, ['NONE' => [$child->id], 'OFFERING' => []]);
    expect($service->effectiveFor($user))->not->toHaveKey($child->id)
        ->and(fn () => $service->save($user, ['FIRSTFRUITS' => [$parent->id]]))->toThrow(ValidationException::class)
        ->and(fn () => $service->save($user, ['FIRSTFRUITS' => [$foreign->id]]))->toThrow(ValidationException::class);
});

it('uses historical tithe due for firstfruits and treats the offering target as voluntary', function () {
    $user = User::factory()->create(['settings' => ['tither' => true]]);
    $month = Carbon::parse('2025-01-01');
    contributionEntry($user, 'INCOME', '10000.00');
    contributionEntry($user, 'EXPENSE', '2000.00');

    foreach (['TITHE' => '500.00', 'OFFERING' => '300.00', 'FIRSTFRUITS' => '100.00'] as $modality => $amount) {
        $category = Category::query()->create(['user_id' => $user->id, 'name' => $modality, 'types' => ['EXPENSE']]);
        app(ContributionClassification::class)->save($user, [$modality => [$category->id]]);
        contributionEntry($user, 'EXPENSE', $amount, ['category_id' => $category->id]);
    }

    $metrics = app(ContributionMetrics::class);
    $summary = $metrics->forMonth($user, $month);
    expect($summary['tithe_due'])->toBe('800.00')
        ->and($summary['firstfruits'])->toBe('263.01')
        ->and($summary['offering_goal'])->toBe('800.00')
        ->and($summary['offering_progress'])->toBe('37.50')
        ->and($summary['delivered']['FIRSTFRUITS'])->toBe('100.00');

    $user->update(['settings' => ['tither' => true, 'contributions' => ['offering_goal' => false]]]);
    expect($metrics->forMonth($user, $month)['offering_goal'])->toBeNull();
});

it('freezes independent category defaults and distinguishes legacy null from an explicit override', function () {
    $user = User::factory()->create();
    $category = Category::query()->create([
        'user_id' => $user->id, 'name' => 'Mista', 'types' => ['INCOME', 'EXPENSE'],
        'tithe_income_default' => true, 'tithe_expense_default' => false,
    ]);

    $income = contributionEntry($user, 'INCOME', '50.00', ['tithe_eligible' => null, 'category_id' => $category->id]);
    $expense = contributionEntry($user, 'EXPENSE', '10.00', ['tithe_eligible' => null, 'category_id' => $category->id]);
    $category->update(['tithe_income_default' => false]);
    expect($income->fresh()->tithe_eligible)->toBeTrue()->and($expense->fresh()->tithe_eligible)->toBeFalse();

    DB::table('transactions')->where('id', $income->id)->update(['tithe_eligible' => null]);
    app(TransactionService::class)->update($income->fresh(), ['description' => 'Legado']);
    expect($income->fresh()->tithe_eligible)->toBeNull();
    app(TransactionService::class)->update($income->fresh(), ['tithe_eligible' => false]);
    expect($income->fresh()->tithe_eligible)->toBeFalse();
});

it('leaves voluntary progress undefined at zero and permits reaching or exceeding the goal', function (string $deductions, string $offered, ?string $progress) {
    $user = User::factory()->create(['settings' => ['tither' => true]]);
    $month = Carbon::parse('2025-01-01');
    $category = Category::query()->create(['user_id' => $user->id, 'name' => 'Oferta', 'types' => ['EXPENSE']]);
    app(ContributionClassification::class)->save($user, ['OFFERING' => [$category->id]]);
    contributionEntry($user, 'INCOME', '1000.00');
    contributionEntry($user, 'EXPENSE', $deductions);
    contributionEntry($user, 'EXPENSE', $offered, ['category_id' => $category->id]);

    $metrics = app(ContributionMetrics::class);
    expect($metrics->forMonth($user, $month)['offering_progress'])->toBe($progress)
        ->and($metrics->forMonth($user, $month->copy()->addMonth())['tithe_due'])->toBe('0.00');
})->with([
    ['0.00', '100.00', '100.00'],
    ['0.00', '120.00', '120.00'],
    ['1000.00', '10.00', null],
    ['1100.00', '10.00', null],
]);
