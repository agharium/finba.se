<?php

use App\Filament\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\FinancialAccounts as AccountPage;
use App\Filament\Pages\Profile;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\Loans\LoanResource;
use App\Filament\Resources\People\Pages\ManagePeople;
use App\Filament\Resources\People\PersonResource;
use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Filament\Support\FinancialAccountSelection;
use App\Filament\Widgets\MonthlyKpiWidget;
use App\Models\Category;
use App\Models\Person;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FinancialAccountContext;
use App\Services\FinancialAccountInvitations;
use App\Services\FinancialAccounts;
use App\Services\TransactionService;
use App\Support\MoneyFormatter;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('switches accounts on clean URLs and rejects stale and revoked Livewire snapshots', function () {
    $owner = User::factory()->create(['email_verified_at' => now(), 'onboarding_completed_at' => now()]);
    $member = User::factory()->create(['email_verified_at' => now(), 'onboarding_completed_at' => now()]);
    $this->actingAs($owner);
    $personal = $owner->personalFinancialAccount();
    $this->get('/')->assertOk()->assertSee($personal->name);

    Filament::setTenant($personal);
    Livewire::test(AccountPage::class)->callAction('createAccount', data: ['name' => 'Grupo Financeiro']);
    $shared = $owner->financialAccounts()->where('financial_accounts.name', 'Grupo Financeiro')->sole();
    $invites = app(FinancialAccountInvitations::class);
    $token = $invites->issue($owner, $shared, $member->email);
    $transactions = TransactionResource::getUrl();
    expect($transactions)->toBe(url('/transactions'));
    $this->actingAs($member)->post(route('financial-account.select'), ['account' => $shared->id])->assertNotFound();
    $this->post(route('financial-account-invitations.accept', $token))->assertRedirect(AccountPage::getUrl());

    $this->actingAs($owner)->get('/')->assertOk()->assertSee('Grupo Financeiro');
    Filament::setTenant($shared);
    Livewire::test(ManageCategories::class)->callAction('create', data: ['name' => 'Receita compartilhada', 'types' => ['INCOME']])->assertHasNoErrors();
    $category = Category::query()->where('financial_account_id', $shared->id)->sole();
    Livewire::test(ManagePeople::class)->callAction('create', data: ['name' => 'Pessoa compartilhada', 'types' => ['INCOME']])->assertHasNoErrors();
    $person = Person::query()->where('financial_account_id', $shared->id)->sole();
    Livewire::test(ManageTransactions::class)->callAction('create', data: [
        'type' => 'INCOME', 'amount' => '150.00', 'date' => today()->toDateString(),
        'description' => 'Registro compartilhado', 'parent_category_id' => $category->id, 'person_id' => $person->id,
    ])->assertHasNoErrors();
    $entry = Transaction::query()->where('financial_account_id', $shared->id)->sole();

    $response = $this->actingAs($member)->get($transactions)->assertOk()->assertSee('Registro compartilhado');
    $this->get(CategoryResource::getUrl())->assertOk()->assertSee('Receita compartilhada');
    $this->get(PersonResource::getUrl())->assertOk()->assertSee('Pessoa compartilhada');
    $this->post(route('financial-account.select'), [
        'account' => $member->personalFinancialAccount()->id, 'page' => TransactionResource::getRouteBaseName().'.index',
    ])->assertStatus(303)->assertRedirect($transactions);
    $this->get($transactions)->assertOk()->assertDontSee('Registro compartilhado');
    $this->post(route('financial-account.select'), ['account' => $shared->id])->assertStatus(303)->assertHeader('Location', url('/'));
    $this->get('/contas/invalida')->assertNotFound();
    Filament::setTenant($shared);
    Livewire::test(ManageTransactions::class)->mountAction(TestAction::make('edit')->table($entry))
        ->fillForm(['description' => 'Alterado pelo membro'])
        ->callMountedAction()->assertHasNoErrors();
    expect($entry->fresh()->description)->toBe('Alterado pelo membro')
        ->and($entry->fresh()->updated_by)->toBe($member->id)
        ->and(Transaction::query()->where('financial_account_id', $personal->id)->count())->toBe(0);

    $this->actingAs($owner)->get($transactions)->assertOk()->assertSee('Alterado pelo membro');
    $response = $this->actingAs($member)->get($transactions)->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $response->getContent(), $matches);
    $snapshot = collect($matches[1])->map(fn (string $value) => html_entity_decode($value, ENT_QUOTES))
        ->first(fn (string $value) => (json_decode($value, true)['memo']['name'] ?? '') === ManageTransactions::class);
    expect($snapshot)->not->toBeNull();
    $mount = ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [
        ['path' => '', 'method' => 'mountAction', 'params' => ['edit', [], ['recordKey' => $entry->id, 'table' => true]]],
    ]]]];
    $modal = $this->actingAs($member)->withHeader('X-Livewire', 'true')->postJson(app('livewire')->getUpdateUri(), $mount)->assertOk();
    $modalSnapshot = $modal->json('components.0.snapshot');
    expect(data_get(json_decode($modalSnapshot, true), 'data.mountedActions.0.0.0.name'))->toBe('edit');
    $payload = ['components' => [['snapshot' => $modalSnapshot, 'updates' => [
        'mountedActions.0.data.description' => 'Gravação da aba antiga',
    ], 'calls' => [['path' => '', 'method' => 'callMountedAction', 'params' => []]]]]];

    $this->post(route('financial-account.select'), ['account' => $member->personalFinancialAccount()->id])->assertStatus(303);
    $this->postJson(app('livewire')->getUpdateUri(), $payload)->assertStatus(409)->assertJsonPath('message', FinancialAccountSelection::RELOAD)->assertHeader('X-Financial-Selection-Changed', '1');
    config(['app.debug' => false]);
    $forged = json_decode($modalSnapshot, true);
    $forged['memo']['financial_selection'] = session()->get('active_financial_account.'.$member->id);
    $forgedPayload = $payload;
    $forgedPayload['components'][0]['snapshot'] = json_encode($forged, JSON_THROW_ON_ERROR);
    $this->postJson(app('livewire')->getUpdateUri(), $forgedPayload)->assertStatus(419);
    $this->post(route('financial-account.select'), ['account' => $shared->id])->assertStatus(303);
    $this->postJson(app('livewire')->getUpdateUri(), $payload)->assertStatus(409);
    expect($entry->fresh()->description)->toBe('Alterado pelo membro');

    app(FinancialAccounts::class)->removeMember($owner, $shared, $member);
    $this->postJson(app('livewire')->getUpdateUri(), $payload)->assertStatus(409);
    $this->get($transactions)->assertOk()->assertDontSee('Alterado pelo membro');
    $this->post(route('financial-account.select'), ['account' => $shared->id])->assertNotFound();
});

it('shows audit metadata only while the selected account has accepted participants', function () {
    $owner = User::factory()->create(['email_verified_at' => now(), 'name' => 'Maria Silva']);
    $member = User::factory()->create(['email_verified_at' => now()]);
    $this->actingAs($owner);
    $personal = $owner->personalFinancialAccount();
    $category = FinancialAccountContext::forPersonalAccount($owner)->createRecord(Category::class, [
        'name' => 'Antes do compartilhamento', 'types' => ['INCOME'],
    ]);
    $shown = fn () => Livewire::test(ManageCategories::class)->mountAction(TestAction::make('view')->table($category));

    $shown()->assertMountedActionModalDontSee('Atualizado por');
    expect($category->fresh()->updated_by)->toBe($owner->id);
    $invitations = app(FinancialAccountInvitations::class);
    $token = $invitations->issue($owner, $personal, $member->email);
    $shown()->assertMountedActionModalDontSee('Atualizado por');
    $invitations->accept($member, $token);
    $shown()->assertMountedActionModalSee('Atualizado por Maria Silva');

    $this->actingAs($member);
    Filament::setTenant($personal);
    $shown()->assertMountedActionModalSee('Atualizado por Maria Silva');

    $this->actingAs($owner);
    app(FinancialAccounts::class)->removeMember($owner, $personal, $member);
    $shown()->assertMountedActionModalDontSee('Atualizado por');
    expect($category->fresh()->updated_by)->toBe($owner->id);
});

it('restricts financial settings and matches indicators for authorized members', function () {
    prepareGeoTestEnvironment();
    fakeGeoContractApi();
    $master = User::factory()->create(['email_verified_at' => now(), 'geo_city_id' => 1001]);
    $member = User::factory()->create(['email_verified_at' => now(), 'geo_city_id' => 1001]);
    $account = app(FinancialAccounts::class)->create($master, 'Equipe');
    $invitations = app(FinancialAccountInvitations::class);
    $invitations->accept($member, $invitations->issue($master, $account, $member->email));

    $this->actingAs($master);
    Filament::setTenant($account);
    Livewire::test(Profile::class)
        ->set('data.contributions.enabled', true)->set('data.contributions.tithes', true)
        ->call('save')->assertRedirect();
    expect($account->fresh()->settings['contributions']['enabled'])->toBeTrue();

    $context = new FinancialAccountContext($master, $account);
    app(TransactionService::class)->create($context, ['type' => 'INCOME', 'amount' => '325.00', 'date' => today()]);
    $widget = MonthlyKpiWidget::class;
    Livewire::test($widget)->assertSee(MoneyFormatter::format(325));

    $this->actingAs($member);
    Filament::setTenant($account);
    Livewire::test($widget)->assertSee(MoneyFormatter::format(325));
    Livewire::test(Profile::class)
        ->set('data.contributions.enabled', false)->call('save')->assertForbidden();
    expect($account->fresh()->settings['contributions']['enabled'])->toBeTrue();

    Filament::setTenant($member->personalFinancialAccount());
    Livewire::test($widget)->assertDontSee(MoneyFormatter::format(325));
});

it('rejects a category from another accessible tenant in a transaction form', function () {
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $this->actingAs($owner);
    $external = FinancialAccountContext::forPersonalAccount($owner)->createRecord(Category::class, [
        'name' => 'Categoria pessoal', 'types' => ['INCOME'],
    ]);
    $account = app(FinancialAccounts::class)->create($owner, 'Equipe');
    Filament::setTenant($account);
    $component = Livewire::test(ManageTransactions::class)->mountAction('create');
    $component->assertMountedActionModalDontSee('Categoria pessoal');
    $component->fillForm([
        'type' => 'INCOME', 'amount' => '50.00', 'date' => today()->toDateString(), 'parent_category_id' => $external->id,
    ])->callMountedAction()->assertHasErrors();
    expect(Transaction::query()->where('financial_account_id', $account->id)->count())->toBe(0);
});

it('selects the personal account on login and restores a remembered authorized account', function () {
    $user = User::factory()->create(['email_verified_at' => now(), 'onboarding_completed_at' => now()]);
    $shared = app(FinancialAccounts::class)->create($user, 'Outra conta');
    $personalUrl = url('/');
    $sharedUrl = url('/');

    Livewire::test(Login::class)->fillForm(['login' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertRedirect($personalUrl);
    $this->get($personalUrl)->assertOk()->assertSessionHas('active_financial_account.'.$user->id.'.account', $user->personalFinancialAccount()->id);
    $this->post(route('financial-account.select'), ['account' => $shared->id])->assertStatus(303);
    $this->get($sharedUrl)->assertOk();

    auth()->logout();
    $this->app['session']->flush();
    Filament::setTenant(null);
    Livewire::test(Login::class)->fillForm(['login' => $user->email, 'password' => 'password'])
        ->call('authenticate')->assertRedirect($sharedUrl);
    $this->get($sharedUrl)->assertOk()->assertSessionHas('active_financial_account.'.$user->id.'.account', $shared->id);
});

it('generates clean panel URLs with a tenant set and rejects tenant query parameters', function () {
    $user = User::factory()->create(['email_verified_at' => now(), 'onboarding_completed_at' => now()]);
    $account = app(FinancialAccounts::class)->create($user, 'Outra conta');
    $this->actingAs($user)->get('/')->assertOk();

    expect(Dashboard::getUrl())->toBe(url('/'))
        ->and(Dashboard::getUrl(['tenant' => $account->id, 'month' => 5], tenant: $account))->toBe(url('/').'?month=5')
        ->and(CategoryResource::getUrl(tenant: $account))->toBe(url('/categories'))
        ->and(PersonResource::getUrl(parameters: ['tenant' => $account->id]))->toBe(url('/people'))
        ->and(LoanResource::getUrl(tenant: $account))->toBe(url('/loans'))
        ->and(Filament::getUrl())->toBe(url('/'));

    $this->get('/transactions?tenant='.$account->id)->assertBadRequest()
        ->assertSessionHas('active_financial_account.'.$user->id.'.account', $user->personalFinancialAccount()->id);
    $this->postJson(app('livewire')->getUpdateUri().'?tenant='.$account->id, [])->assertBadRequest();
});

it('redirects Google login to a clean URL when the session contains a legacy tenant query', function () {
    $user = User::factory()->create();
    $google = (new GoogleUser)->setRaw(['verified_email' => true])->map([
        'id' => 'google-user', 'email' => $user->email,
    ]);
    Socialite::shouldReceive('driver->user')->once()->andReturn($google);

    $this->withSession(['url.intended' => url('/transactions').'?tenant='.$user->personalFinancialAccount()->id])
        ->get('/auth/google/callback')->assertRedirect('/')->assertHeader('Location', url('/'));
    $this->assertAuthenticatedAs($user);
});
