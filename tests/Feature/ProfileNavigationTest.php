<?php

use App\Filament\Pages\Profile;
use App\Filament\Resources\Loans\LoanResource;
use App\Filament\Resources\People\PersonResource;
use App\Models\Category;
use App\Models\User;
use App\Services\ContributionClassification;
use App\Services\FinancialAccountContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    prepareGeoTestEnvironment();
    fakeGeoContractApi();
});

function profileNavigationUser(array $settings = []): User
{
    $user = User::factory()->create([
        'name' => 'Profile Navigation User',
        'email' => fake()->unique()->safeEmail(),
        'password' => 'password',
        'email_verified_at' => now(),
        'settings' => array_merge([
            'advanced' => false,
            'tither' => false,
            'accounts_receivable' => false,
            'locale' => 'pt_BR',
        ], $settings),
        'locale' => 'pt_BR',
    ]);

    $user->update(['geo_city_id' => 1001]);

    return $user->fresh();
}

it('clears accounts receivable in profile form when advanced mode is disabled', function () {
    $user = profileNavigationUser([
        'advanced' => true,
        'accounts_receivable' => true,
    ]);

    $this->actingAs($user);

    Livewire::test(Profile::class)
        ->set('data.advanced', false)
        ->assertSet('data.accounts_receivable', false);
});

it('redirects with full reload after profile save', function () {
    $user = profileNavigationUser(['advanced' => false]);

    $this->actingAs($user);

    Livewire::test(Profile::class)
        ->set('data.advanced', true)
        ->set('data.accounts_receivable', true)
        ->call('save')
        ->assertRedirect(Profile::getUrl());

    $fresh = $user->fresh();

    expect($fresh->hasAdvancedMode())->toBeTrue()
        ->and($fresh->usesAccountsReceivable())->toBeTrue();
});

it('reflects advanced navigation visibility after profile settings change', function () {
    $user = profileNavigationUser(['advanced' => false]);

    $this->actingAs($user);

    expect(PersonResource::shouldRegisterNavigation())->toBeFalse()
        ->and(LoanResource::shouldRegisterNavigation())->toBeFalse();

    $user->update([
        'settings' => [
            'advanced' => true,
            'tither' => false,
            'accounts_receivable' => true,
        ],
    ]);

    $account = $user->personalFinancialAccount();
    $account->update(['settings' => [...$account->settings, 'accounts_receivable' => true]]);
    $this->actingAs($user->fresh());

    expect(PersonResource::shouldRegisterNavigation())->toBeTrue()
        ->and(LoanResource::shouldRegisterNavigation())->toBeTrue();
});

it('does not register city management in filament navigation', function () {
    $user = profileNavigationUser(['advanced' => true]);

    $this->actingAs($user);

    $resourceClasses = Filament::getPanel('admin')->getResources();

    $cityResources = collect($resourceClasses)
        ->filter(fn (string $class): bool => str_contains($class, 'Cities\\'))
        ->values()
        ->all();

    expect($cityResources)->toBeEmpty();

    $navigationLabels = collect(Filament::getNavigation())
        ->map(fn ($item): string => (string) $item->getLabel())
        ->all();

    expect($navigationLabels)->not->toContain('Cidades');
});

it('hides accounts receivable navigation when child flag is disabled', function () {
    $user = profileNavigationUser([
        'advanced' => true,
        'accounts_receivable' => false,
    ]);

    $this->actingAs($user);

    expect(LoanResource::shouldRegisterNavigation())->toBeFalse();
});

it('shows tither state from refreshed user after profile save', function () {
    $user = profileNavigationUser(['tither' => false]);

    $this->actingAs($user);

    Livewire::test(Profile::class)
        ->set('data.contributions.enabled', true)
        ->call('save')
        ->assertRedirect(Profile::getUrl());

    expect(auth()->user()->isTither())->toBeTrue();
});

it('saves contribution categories and preserves their classification when turning tracking off', function () {
    $user = profileNavigationUser(['tither' => true]);
    $category = Category::query()->create([
        'financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'name' => 'Doações', 'types' => ['EXPENSE'],
    ]);

    $this->actingAs($user);

    Livewire::test(Profile::class)
        ->assertSet('data.contributions.offerings', true)
        ->set('data.classification.OFFERING', [$category->id])
        ->call('save')->assertHasNoErrors()->assertRedirect(Profile::getUrl());

    $this->actingAs($user->fresh());

    Livewire::test(Profile::class)
        ->set('data.contributions.enabled', false)
        ->call('save')->assertRedirect(Profile::getUrl());

    expect($user->fresh()->isTither())->toBeFalse()
        ->and(app(ContributionClassification::class)->explicitFor(FinancialAccountContext::forPersonalAccount($user)))
        ->toBe([$category->id => 'OFFERING']);
});

it('shows each contribution setting under its enabled parent', function () {
    $user = profileNavigationUser();
    $this->actingAs($user);
    $profile = Livewire::test(Profile::class)
        ->assertDontSee('Acompanhar ofertas')
        ->assertDontSee('Gênesis')
        ->set('data.contributions.enabled', true)
        ->assertSee('Acompanhar ofertas')
        ->assertDontSee('Acompanhar primícias')
        ->assertDontSee('Gênesis')
        ->set('data.contributions.tithes', true)
        ->set('data.contributions.offerings', true)
        ->assertSee('fi-toggle-on fi-color fi-color-success')
        ->assertSee('fi-toggle-off');

    $dom = new DOMDocument;
    $dom->loadHTML($profile->html(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    foreach (['enabled' => 0, 'tithes' => 1, 'firstfruits' => 2, 'offerings' => 1, 'offering_goal' => 2] as $field => $depth) {
        expect($xpath->evaluate("count(//button[@id='form.contributions.{$field}']/ancestor::*[contains(@class, 'finba-nested-toggle-group')])"))
            ->toBe((float) $depth);
    }

    expect(strip_tags($profile->html()))->toMatch(
        '/Acompanhar contribuições religiosas.*Acompanhar dízimos.*Acompanhar primícias.*Equivalente a um dia de rendimento, calculado sobre a base mensal do dízimo\..*Acompanhar ofertas.*Exibir meta voluntária de ofertas de 10%.*Gênesis/s'
    );

    $profile->set('data.contributions.offerings', false)
        ->assertDontSee('Exibir meta voluntária de ofertas de 10%')
        ->assertDontSee('Gênesis')
        ->assertSee('Acompanhar primícias')
        ->set('data.contributions.tithes', false)
        ->assertDontSee('Acompanhar primícias');
});

it('saves multiple expense categories for each contribution modality and rejects conflicting or income categories', function () {
    $user = profileNavigationUser(['tither' => true]);
    $values = [];
    foreach (['TITHE', 'OFFERING', 'FIRSTFRUITS'] as $modality) {
        for ($index = 1; $index <= 2; $index++) {
            $values[$modality][] = Category::query()->create([
                'financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'name' => $modality.$index, 'types' => ['EXPENSE'],
            ])->id;
        }
    }

    $this->actingAs($user);

    $profile = Livewire::test(Profile::class);
    foreach ($values as $modality => $ids) {
        $profile->set('data.classification.'.$modality, $ids);
    }
    $profile->call('save')->assertHasNoErrors()->assertRedirect(Profile::getUrl());
    $classification = app(ContributionClassification::class);
    expect($classification->explicitFor(FinancialAccountContext::forPersonalAccount($user)))->toHaveCount(6);

    $income = Category::query()->create(['financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id, 'name' => 'Receita', 'types' => ['INCOME']]);
    expect(fn () => $classification->save(FinancialAccountContext::forPersonalAccount($user), ['TITHE' => [$income->id]]))
        ->toThrow(ValidationException::class);
    $this->actingAs($user->fresh());
    Livewire::test(Profile::class)
        ->set('data.classification.OFFERING', $values['TITHE'])
        ->call('save')->assertHasErrors();
    expect($classification->explicitFor(FinancialAccountContext::forPersonalAccount($user)))->toHaveCount(6);
});
