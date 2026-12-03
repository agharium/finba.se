<?php

use App\Enums\Purpose;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Models\Category;
use App\Models\Person;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    prepareGeoTestEnvironment();
    fakeGeoContractApi();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['settings' => ['advanced' => true, 'tither' => true]]));
});

it('quick creates and selects a person without changing the transaction draft or its location', function (bool $editing) {
    $category = Category::query()->create(['name' => 'Compra', 'types' => ['EXPENSE'], 'financial_account_id' => auth()->user()->personalFinancialAccount()->id, 'user_id' => auth()->id()]);
    $record = Transaction::query()->create(['financial_account_id' => auth()->user()->personalFinancialAccount()->id, 'user_id' => auth()->id(), 'type' => 'EXPENSE', 'amount' => '20.00', 'date' => now()]);
    $page = Livewire::test(ManageTransactions::class)->set('activeTab', 'expenses');
    $page->mountAction($editing ? TestAction::make('edit')->table($record) : 'create');
    $page->fillForm([
        'type' => 'EXPENSE',
        'description' => 'Rascunho',
        'amount' => '123.45',
        'parent_category_id' => $category->id,
        'geo_country_code' => 'BR',
        'geo_region_id' => 2021,
        'geo_city_id' => 1001,
    ]);
    $draft = $page->get('mountedActions.0.data');
    $action = TestAction::make('createPerson')->schemaComponent('person_id', 'mountedActionSchema0');

    expect((string) $page->instance()->getSchema('mountedActionSchema0')->toHtmlString())->toContain(__('contributions.quick_create_person'));
    $page->mountAction($action)
        ->assertSchemaStateSet(['types' => ['EXPENSE']])
        ->unmountAction()
        ->assertSet('mountedActions.0.data', $draft);

    $page->mountAction($action)
        ->fillForm(['name' => 'Pessoa rápida', 'categories' => [$category->id]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $person = Person::query()->where('name', 'Pessoa rápida')->sole();
    $page->assertSet('mountedActions.0.data', [...$draft, 'person_id' => $person->id])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($person->user_id)->toBe(auth()->id())
        ->and($person->categories()->pluck('categories.id')->all())->toBe([$category->id])
        ->and(Transaction::query()->where('description', 'Rascunho')->sole()->person_id)->toBe($person->id);
})->with(['create' => false, 'edit' => true]);

it('appends a quick-created person to the category selection', function () {
    $existing = Person::factory()->create(['financial_account_id' => auth()->user()->personalFinancialAccount()->id, 'user_id' => auth()->id(), 'types' => ['EXPENSE']]);
    $action = TestAction::make('createPerson')->schemaComponent('people', 'mountedActionSchema0');

    $page = Livewire::test(ManageCategories::class)
        ->mountAction('create')
        ->fillForm(['name' => 'Categoria', 'types' => ['EXPENSE'], 'people' => [$existing->id]])
        ->mountAction($action)
        ->fillForm(['name' => 'Nova pessoa'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $new = Person::query()->where('name', 'Nova pessoa')->sole();
    $page->assertSchemaStateSet(['name' => 'Categoria', 'people' => [$existing->id, $new->id]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(Category::query()->sole()->people()->pluck('people.id')->all())->toEqualCanonicalizing([$existing->id, $new->id]);
});

it('rejects cross-account categories without changing the transaction draft', function () {
    $foreignOwner = User::factory()->create();
    $foreign = Category::query()->create([
        'name' => 'Categoria externa', 'types' => ['EXPENSE'], 'financial_account_id' => $foreignOwner->personalFinancialAccount()->id, 'user_id' => $foreignOwner->id,
    ]);

    $page = Livewire::test(ManageTransactions::class)
        ->set('activeTab', 'expenses')
        ->mountAction('create')
        ->fillForm(['description' => 'Rascunho', 'amount' => '12.34']);
    $draft = $page->get('mountedActions.0.data');

    $page->mountAction(TestAction::make('createPerson')->schemaComponent('person_id', 'mountedActionSchema0'))
        ->fillForm(['name' => 'Pessoa externa', 'categories' => [$foreign->id]])
        ->callMountedAction()
        ->assertHasFormErrors(['categories'])
        ->assertSet('mountedActions.0.data', $draft);

    expect(Person::query()->count())->toBe(0);
});

it('prevents quick registration when the person field is unavailable', function () {
    auth()->user()->update(['settings' => ['advanced' => false]]);

    $page = Livewire::test(ManageTransactions::class)
        ->set('activeTab', 'expenses')
        ->mountAction('create')
        ->mountAction(TestAction::make('createPerson')->schemaComponent('person_id', 'mountedActionSchema0'));

    expect($page->get('mountedActions'))->toHaveCount(1)
        ->and(Person::query()->count())->toBe(0);
});

it('accepts separate eligibility defaults for a mixed category', function () {
    Livewire::test(ManageCategories::class)
        ->mountAction('create')
        ->fillForm(['name' => 'Mista', 'types' => ['INCOME', 'EXPENSE'],
            'tithe_income_default' => true, 'tithe_expense_default' => false])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(Category::query()->sole()->tithe_income_default)->toBeTrue()
        ->and(Category::query()->sole()->tithe_expense_default)->toBeFalse();
});

it('preserves a legacy purpose when editing unrelated category fields', function () {
    $category = Category::query()->create(['name' => 'Legado', 'types' => ['INCOME'], 'financial_account_id' => auth()->user()->personalFinancialAccount()->id, 'user_id' => auth()->id()]);
    DB::table('categories')->where('id', $category->id)->update(['purpose' => 'FIRSTFRUITS']);

    Livewire::test(ManageCategories::class)
        ->mountAction(TestAction::make('edit')->table($category))
        ->fillForm(['name' => 'Legado atualizado'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($category->fresh()->name)->toBe('Legado atualizado')
        ->and($category->fresh()->purpose)->toBe(Purpose::FIRSTFRUITS);
});
