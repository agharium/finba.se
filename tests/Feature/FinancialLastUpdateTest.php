<?php

use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Support\LastFinancialUpdate;
use App\Models\Category;
use App\Models\User;
use App\Services\FinancialAccountContext;
use App\Services\FinancialAccountInvitations;
use App\Services\FinancialAccounts;
use App\Services\FinancialWriteAudit;
use Filament\Actions\Testing\TestAction;
use Filament\Actions\ViewAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function shareAuditAccount(User $owner): void
{
    $member = User::factory()->create(['email_verified_at' => now()]);
    $invites = app(FinancialAccountInvitations::class);
    $invites->accept($member, $invites->issue($owner, $owner->personalFinancialAccount(), $member->email));
}

it('audits effective changes by members and system operations without trusting supplied attribution', function () {
    $this->travelTo(now()->setTime(11, 0));
    $owner = User::factory()->create();
    $member = User::factory()->create(['email_verified_at' => now()]);
    $accounts = app(FinancialAccounts::class);
    $shared = $accounts->create($owner, 'Compartilhada');
    $invites = app(FinancialAccountInvitations::class);
    $invites->accept($member, $invites->issue($owner, $shared, $member->email));
    $master = new FinancialAccountContext($owner, $shared);
    $participant = new FinancialAccountContext($member, $shared);
    $record = $master->createRecord(Category::class, ['name' => 'Receitas', 'types' => ['INCOME'], 'updated_by' => $member->id])->refresh();

    expect($record->updated_by)->toBe($owner->id)
        ->and($record->updated_at->toDateTimeString())->toBe(now()->toDateTimeString());
    $this->travel(1)->minutes();
    $participant->updateRecord($record, ['name' => 'Receitas']);
    expect($record->fresh()->updated_by)->toBe($owner->id)
        ->and($record->fresh()->updated_at->equalTo($record->updated_at))->toBeTrue();

    $participant->write(fn () => DB::table('categories')->where('id', $record->id)->update([
        'name' => 'Salário', 'updated_by' => $owner->id,
    ]));
    $record->refresh();
    expect($record->updated_by)->toBe($member->id)
        ->and($record->updated_at->toDateTimeString())->toBe(now()->toDateTimeString());

    $accounts->removeMember($owner, $shared, $member);
    expect($record->updatedBy->name)->toBe($member->name)
        ->and(fn () => $participant->updateRecord($record, ['name' => 'Acesso revogado']))->toThrow(AuthorizationException::class)
        ->and(fn () => FinancialAccountContext::forPersonalAccount($member)->updateRecord($record, ['name' => 'Outra conta']))
        ->toThrow(ModelNotFoundException::class);

    $this->travel(1)->minutes();
    DB::table('categories')->where('id', $record->id)->update(['name' => 'Processado pelo sistema']);
    expect($record->fresh()->updated_by)->toBeNull()
        ->and($record->fresh()->updated_at->toDateTimeString())->toBe(now()->toDateTimeString());
});

it('shows the attribution label after the fields of edit and view modals and omits it from creation', function () {
    $owner = User::factory()->create(['email_verified_at' => now(), 'name' => 'Maria Silva', 'timezone' => 'America/Sao_Paulo']);
    shareAuditAccount($owner);
    $this->actingAs($owner);
    $context = FinancialAccountContext::forPersonalAccount($owner);
    $record = $context->createRecord(Category::class, ['name' => 'Receitas', 'types' => ['INCOME']]);
    $systemRecord = Category::query()->create([...$context->recordAttributes(), 'name' => 'Sistema', 'types' => ['INCOME']]);

    Livewire::test(ManageCategories::class)->mountAction('create')->assertMountedActionModalDontSee('Atualizado por');
    $view = Livewire::test(ManageCategories::class)->mountAction(TestAction::make('view')->table($record));
    $view->assertMountedActionModalSee('Atualizado por Maria Silva');
    expect($view->getMountedActionModalHtml())->toMatch('/<small[^>]*>Atualizado por Maria Silva em \d{2}\/\d{2}\/\d{4} às \d{2}:\d{2}<\/small>.*<\/form>/s');
    Livewire::test(ManageCategories::class)->mountAction(TestAction::make('view')->table($systemRecord))
        ->assertMountedActionModalSee('Atualizado por Sistema');

    $edit = Livewire::test(ManageCategories::class)->mountAction(TestAction::make('edit')->table($systemRecord))
        ->assertMountedActionModalSee('Atualizado por Sistema');
    $edit->fillForm(['name' => 'Atualizado'])->callMountedAction()->assertHasNoErrors();
    expect($systemRecord->fresh()->updated_by)->toBe($owner->id);
    $edit->mountAction(TestAction::make('edit')->table($systemRecord))->assertMountedActionModalSee('Atualizado por Maria Silva');
});

it('identifies an automated command change without inheriting the last human actor', function () {
    $owner = User::factory()->create();
    $context = FinancialAccountContext::forPersonalAccount($owner);
    $record = $context->createRecord(Category::class, ['name' => 'Receita', 'types' => ['INCOME']]);
    expect($record->updated_by)->toBe($owner->id);

    Artisan::command('test:financial-audit {category}', function (): void {
        DB::table('categories')->where('id', $this->argument('category'))->update(['name' => 'Rotina financeira']);
    });
    $this->artisan('test:financial-audit', ['category' => $record->id])->assertSuccessful();
    expect($record->fresh()->updated_by)->toBeNull();
});

it('does not load authors on the list and displays Sistema when the related user is unavailable', function () {
    $owner = User::factory()->create(['email_verified_at' => now()]);
    shareAuditAccount($owner);
    $this->actingAs($owner);
    $context = FinancialAccountContext::forPersonalAccount($owner);
    foreach (range(1, 5) as $index) {
        $context->createRecord(Category::class, ['name' => 'Categoria '.$index, 'types' => ['INCOME']]);
    }
    DB::enableQueryLog();
    DB::flushQueryLog();
    Livewire::test(ManageCategories::class)->assertSee('Categoria 5');
    $authorQueries = array_filter(DB::getQueryLog(), fn (array $query) => preg_match('/select "id", "name" from "users"/i', $query['query']));
    DB::disableQueryLog();
    expect($authorQueries)->toBeEmpty();

    $projected = new Category;
    $projected->forceFill(['updated_by' => $owner->id, 'updated_at' => now()]);
    $projected->setRelation('updatedBy', null);
    $record = Mockery::mock(Category::class)->makePartial();
    $record->forceFill(['financial_account_id' => $context->account->id]);
    $record->shouldReceive('fresh')->with(['updatedBy'])->andReturn($projected);
    $action = ViewAction::make()->record($record);
    LastFinancialUpdate::apply($action);
    expect($action->getModalContentFooter()->render())->toContain('<small', 'Atualizado por Sistema');
});

class FinancialAuditSystemJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $categoryId) {}

    public function handle(): void
    {
        app(FinancialWriteAudit::class)->asSystem(
            fn () => DB::table('categories')->where('id', $this->categoryId)->update(['name' => 'Alterado pelo job']),
        );
    }
}

it('records a job change as system and refreshes the currently mounted modal', function () {
    $owner = User::factory()->create(['email_verified_at' => now()]);
    shareAuditAccount($owner);
    $this->actingAs($owner);
    $context = FinancialAccountContext::forPersonalAccount($owner);
    $category = $context->createRecord(Category::class, ['name' => 'Receita', 'types' => ['INCOME']]);
    $page = Livewire::test(ManageCategories::class)->mountAction(TestAction::make('edit')->table($category))
        ->assertMountedActionModalSee('Atualizado por '.$owner->name);

    $html = $page->getMountedActionModalHtml();
    expect(strpos($html, '<small class="block text-right'))->toBeLessThan(strpos($html, 'type="submit"'));

    dispatch_sync(new FinancialAuditSystemJob($category->id));
    $page->call('$refresh')->assertMountedActionModalSee('Atualizado por Sistema');
    expect($category->fresh()->updated_by)->toBeNull();
});
