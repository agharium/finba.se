<?php

use App\Filament\Widgets\TitheSummaryWidget;
use App\Models\Category;
use App\Models\TitheCalculation;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ContributionClassification;
use App\Services\ContributionMetrics;
use App\Services\FinancialAccountContext;
use App\Services\TitheClosingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function closingId(): string
{
    return (string) Str::uuid();
}

function closingEntry(User $user, string $type, string $amount, array $attributes = []): Transaction
{
    return Transaction::query()->create([
        'financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'type' => $type, 'date' => '2025-02-02', 'status' => 'PAID',
        'amount' => $amount, 'tithe_eligible' => true, ...$attributes,
    ]);
}

it('reserves the base, confirms partial and excess deliveries, and replays a new delivery without duplicating it', function () {
    $user = User::factory()->create(['settings' => ['tither' => true]]);
    $month = Carbon::parse('2025-02-01');
    $income = closingEntry($user, 'INCOME', '1000.00');
    $deduction = closingEntry($user, 'EXPENSE', '200.00');
    $category = Category::query()->create(['financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'name' => 'Dízimo', 'types' => ['EXPENSE']]);
    app(ContributionClassification::class)->save(FinancialAccountContext::forPersonalAccount($user), ['TITHE' => [$category->id]]);
    $existing = closingEntry($user, 'EXPENSE', '30.00', ['category_id' => $category->id]);

    $service = app(TitheClosingService::class);
    $openId = closingId();
    $calculation = $service->open(FinancialAccountContext::forPersonalAccount($user), $month, $openId);
    expect($service->open(FinancialAccountContext::forPersonalAccount($user), $month, $openId)->id)->toBe($calculation->id)
        ->and($income->tithed)->toBeFalse()
        ->and($income->activeTitheReservations()->exists())->toBeTrue()
        ->and($service->suggestions(FinancialAccountContext::forPersonalAccount($user), $calculation->id))->toHaveKey($existing->id)
        ->and(fn () => $service->open(FinancialAccountContext::forPersonalAccount($user), $month, closingId()))->toThrow(ValidationException::class)
        ->and(Transaction::query()->count())->toBe(3);

    $calculation = $service->confirm(FinancialAccountContext::forPersonalAccount($user), $calculation->id, [$existing->id], closingId());
    $summary = app(ContributionMetrics::class)->forMonth(FinancialAccountContext::forPersonalAccount($user), $month);
    expect($calculation->remaining())->toBe('50.00')
        ->and($calculation->state)->toBe('OPEN')
        ->and($summary['available_base'])->toBe('0.00')
        ->and($summary['reserved_base'])->toBe('800.00')
        ->and($summary['open_tithe_balance'])->toBe('50.00')
        ->and($deduction->tithed)->toBeFalse();

    $request = closingId();
    $data = ['amount' => '65.00', 'date' => '2025-02-03', 'category_id' => $category->id];
    $calculation = $service->register(FinancialAccountContext::forPersonalAccount($user), $calculation->id, $data, $request);
    $service->register(FinancialAccountContext::forPersonalAccount($user), $calculation->id, $data, $request);
    $summary = app(ContributionMetrics::class)->forMonth(FinancialAccountContext::forPersonalAccount($user), $month);
    expect($calculation->state)->toBe('COMPLETED')
        ->and($calculation->remaining())->toBe('0.00')
        ->and($income->tithed)->toBeTrue()
        ->and($deduction->tithed)->toBeTrue()
        ->and($summary['delivered']['TITHE'])->toBe('95.00')
        ->and(Transaction::query()->count())->toBe(4);

    closingEntry($user, 'INCOME', '500.00');
    closingEntry($user, 'EXPENSE', '150.00');
    $next = $service->open(FinancialAccountContext::forPersonalAccount($user), $month, closingId());
    expect($next->tithe_amount)->toBe('35.00')
        ->and($service->suggestions(FinancialAccountContext::forPersonalAccount($user), $next->id))->toBe([])
        ->and(fn () => $service->confirm(FinancialAccountContext::forPersonalAccount($user), $next->id, [$existing->id], closingId()))->toThrow(ValidationException::class);
});

it('reopens with the base reserved, preserves confirmed classification and cancels without removing financial records', function () {
    $user = User::factory()->create(['settings' => ['tither' => true]]);
    $income = closingEntry($user, 'INCOME', '800.00');
    $category = Category::query()->create(['financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'name' => 'Dízimo', 'types' => ['EXPENSE']]);
    $classification = app(ContributionClassification::class);
    $classification->save(FinancialAccountContext::forPersonalAccount($user), ['TITHE' => [$category->id]]);
    $expense = closingEntry($user, 'EXPENSE', '80.00', ['category_id' => $category->id]);

    $service = app(TitheClosingService::class);
    $calculation = $service->open(FinancialAccountContext::forPersonalAccount($user), Carbon::parse('2025-02-01'), closingId());
    $service->confirm(FinancialAccountContext::forPersonalAccount($user), $calculation->id, [$expense->id], closingId());
    $classification->save(FinancialAccountContext::forPersonalAccount($user), ['TITHE' => []]);
    $reopened = $service->reopen(FinancialAccountContext::forPersonalAccount($user), $calculation->id, 'Conferência', closingId());
    expect($reopened->state)->toBe('OPEN')->and($reopened->remaining())->toBe('0.00')
        ->and($income->tithed)->toBeFalse()->and($income->activeTitheReservations()->exists())->toBeTrue()
        ->and($expense->activeTitheDeliveries()->exists())->toBeTrue();

    $service->confirm(FinancialAccountContext::forPersonalAccount($user), $calculation->id, [], closingId());
    $service->reopen(FinancialAccountContext::forPersonalAccount($user), $calculation->id, 'Revisão de vínculo válido', closingId());
    expect($expense->activeTitheDeliveries()->exists())->toBeTrue()
        ->and($income->tithed)->toBeFalse();
    $service->confirm(FinancialAccountContext::forPersonalAccount($user), $calculation->id, [], closingId());
    $cancelled = $service->cancel(FinancialAccountContext::forPersonalAccount($user), $calculation->id, 'Cancelamento auditado', closingId());
    expect($cancelled->state)->toBe('CANCELLED')->and($income->activeTitheReservations()->exists())->toBeFalse()
        ->and(Transaction::query()->count())->toBe(2)
        ->and(DB::table('tithe_delivery_allocations')->where('tithe_calculation_id', $calculation->id)->count())->toBe(1)
        ->and(DB::table('tithe_calculation_events')->where('action', 'CANCELLED')->count())->toBe(1);
});

it('opens and settles a calculation through the dashboard actions', function () {
    $user = User::factory()->create(['settings' => ['tither' => true]]);
    closingEntry($user, 'INCOME', '300.00');
    $category = Category::query()->create(['financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'name' => 'Dízimo', 'types' => ['EXPENSE']]);
    app(ContributionClassification::class)->save(FinancialAccountContext::forPersonalAccount($user), ['TITHE' => [$category->id]]);
    $expense = closingEntry($user, 'EXPENSE', '30.00', ['category_id' => $category->id]);
    $this->actingAs($user);
    $component = Livewire::test(TitheSummaryWidget::class, [
        'pageFilters' => ['year' => 2025, 'month' => 2],
    ])->callAction('openCalculation')->assertHasNoErrors();
    $calculation = TitheCalculation::query()->sole();
    $component->callAction('confirmDeliveries', data: ['deliveries' => [$expense->id]], arguments: ['id' => $calculation->id])
        ->assertHasNoErrors();

    expect($calculation->fresh()->state)->toBe('COMPLETED')
        ->and(Transaction::query()->count())->toBe(2);
});

it('settles a prior competence without shifting cash dates and rejects divergent idempotent requests', function () {
    $user = User::factory()->create(['settings' => ['tither' => true]]);
    closingEntry($user, 'INCOME', '5000.00');
    $category = Category::query()->create(['financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'name' => 'Dízimo', 'types' => ['EXPENSE']]);
    app(ContributionClassification::class)->save(FinancialAccountContext::forPersonalAccount($user), ['TITHE' => [$category->id]]);
    $early = closingEntry($user, 'EXPENSE', '100.00', ['category_id' => $category->id]);
    $late = closingEntry($user, 'EXPENSE', '150.00', ['category_id' => $category->id, 'date' => '2025-03-03']);
    $advance = closingEntry($user, 'EXPENSE', '900.00', ['category_id' => $category->id, 'date' => '2025-01-03']);
    $service = app(TitheClosingService::class);
    $february = Carbon::parse('2025-02-01');
    $march = Carbon::parse('2025-03-01');
    $key = closingId();
    $calculation = $service->open(FinancialAccountContext::forPersonalAccount($user), $february, $key);
    expect(fn () => $service->open(FinancialAccountContext::forPersonalAccount($user), $march, $key))->toThrow(ValidationException::class)
        ->and($service->suggestions(FinancialAccountContext::forPersonalAccount($user), $calculation->id))->toHaveKey($late->id)->not->toHaveKey($advance->id);
    $key = closingId();
    $service->confirm(FinancialAccountContext::forPersonalAccount($user), $calculation->id, [$early->id, $late->id], $key);
    $service->confirm(FinancialAccountContext::forPersonalAccount($user), $calculation->id, [$late->id, $early->id, $late->id], $key);
    expect(fn () => $service->confirm(FinancialAccountContext::forPersonalAccount($user), $calculation->id, [$early->id], $key))->toThrow(ValidationException::class)
        ->and($calculation->remaining())->toBe('250.00');
    $data = ['category_id' => $category->id, 'amount' => '250', 'date' => '2025-03-04'];
    $key = closingId();
    $service->register(FinancialAccountContext::forPersonalAccount($user), $calculation->id, $data, $key);
    $service->register(FinancialAccountContext::forPersonalAccount($user), $calculation->id, [...$data, 'amount' => '250.00'], $key);
    expect(fn () => $service->register(FinancialAccountContext::forPersonalAccount($user), $calculation->id, [...$data, 'amount' => '251.00'], $key))->toThrow(ValidationException::class)
        ->and($calculation->fresh()->state)->toBe('COMPLETED')
        ->and(app(ContributionMetrics::class)->forMonth(FinancialAccountContext::forPersonalAccount($user), $february)['delivered']['TITHE'])->toBe('100.00')
        ->and(app(ContributionMetrics::class)->forMonth(FinancialAccountContext::forPersonalAccount($user), $march)['delivered']['TITHE'])->toBe('400.00')
        ->and(fn () => $category->delete())->toThrow(ValidationException::class);
    $category->archive();
    expect($late->fresh()->category_id)->toBe($category->id)
        ->and($late->activeTitheDeliveries()->exists())->toBeTrue();
});

it('does not open or reserve a base without positive tithe due', function (string $income, string $expenses) {
    $user = User::factory()->create(['settings' => ['tither' => true]]);
    foreach (['INCOME' => $income, 'EXPENSE' => $expenses] as $type => $value) {
        if ($value !== '0') {
            closingEntry($user, $type, $value);
        }
    }
    $month = Carbon::parse('2025-02-01');
    expect(app(ContributionMetrics::class)->forMonth(FinancialAccountContext::forPersonalAccount($user), $month)['tithe_due'])->toBe('0.00')
        ->and(fn () => app(TitheClosingService::class)->open(FinancialAccountContext::forPersonalAccount($user), $month, closingId()))->toThrow(ValidationException::class)
        ->and(DB::table('tithe_calculation_items')->count())->toBe(0)
        ->and(TitheCalculation::count())->toBe(0);
})->with([['1000', '1500'], ['1000', '1000'], ['0', '100'], ['0', '0']]);

it('reclassifies historical reporting on changes to hierarchy without rewriting a confirmed source', function () {
    $user = User::factory()->create(['settings' => ['tither' => true]]);
    $root = Category::query()->create(['financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'name' => 'Dízimo', 'types' => ['EXPENSE']]);
    $child = Category::query()->create([
        'financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'name' => 'Filha', 'types' => ['EXPENSE'], 'parent_id' => $root->id,
    ]);
    $classification = app(ContributionClassification::class);
    $classification->save(FinancialAccountContext::forPersonalAccount($user), ['TITHE' => [$root->id]]);
    closingEntry($user, 'INCOME', '1000.00');
    $expense = closingEntry($user, 'EXPENSE', '100.00', ['category_id' => $child->id]);
    $month = Carbon::parse('2025-02-01');
    $service = app(TitheClosingService::class);
    $calculation = $service->open(FinancialAccountContext::forPersonalAccount($user), $month, closingId());
    $service->confirm(FinancialAccountContext::forPersonalAccount($user), $calculation->id, [$expense->id], closingId());
    $child->update(['parent_id' => null]);
    $classification->save(FinancialAccountContext::forPersonalAccount($user), ['OFFERING' => [$child->id]]);
    $summary = app(ContributionMetrics::class)->forMonth(FinancialAccountContext::forPersonalAccount($user), $month);

    expect($summary['delivered']['TITHE'])->toBe('0.00')
        ->and($summary['delivered']['OFFERING'])->toBe('100.00')
        ->and($calculation->fresh()->state)->toBe('COMPLETED')
        ->and($calculation->activeAllocations()->value('confirmed_classification_source_id'))->toBe($root->id)
        ->and($calculation->activeAllocations()->value('confirmed_modality'))->toBe('TITHE');
});
