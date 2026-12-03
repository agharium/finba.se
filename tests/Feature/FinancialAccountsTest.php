<?php

use App\Models\Category;
use App\Models\Person;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\FinancialAccountInvitation;
use App\Services\ContributionClassification;
use App\Services\ContributionMetrics;
use App\Services\ContributionSettings;
use App\Services\FinancialAccountContext;
use App\Services\FinancialAccountInvitations;
use App\Services\FinancialAccounts;
use App\Services\InstallmentGroupService;
use App\Services\LoanBalanceService;
use App\Services\LoanOriginationService;
use App\Services\LoanPaymentService;
use App\Services\ReceivablePaymentService;
use App\Services\ReceivableSaleService;
use App\Services\TitheBase;
use App\Services\TitheClosingService;
use App\Services\TransactionService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('provisions a personal master membership and authorizes writes only to the selected account', function () {
    $owner = User::factory()->create();
    $accounts = app(FinancialAccounts::class);
    $personal = $accounts->personal($owner);
    $additional = $accounts->create($owner, 'Família');

    expect($owner->financialAccounts()->count())->toBe(2)
        ->and($personal->members()->firstOrFail()->pivot->role)->toBe('MASTER')
        ->and($accounts->personal($owner)->id)->toBe($personal->id);

    $context = new FinancialAccountContext($owner, $additional);
    $category = $context->createRecord(Category::class, ['name' => 'Contribuições', 'types' => ['EXPENSE']]);
    expect($category->financial_account_id)->toBe($additional->id);
    expect(fn () => (new FinancialAccountContext(User::factory()->create(), $additional))
        ->createRecord(Category::class, ['name' => 'Outra', 'types' => ['EXPENSE']]))->toThrow(AuthorizationException::class);
    expect(fn () => $accounts->removeMember($owner, $personal, $owner))->toThrow(ValidationException::class);
    expect(fn () => $accounts->authorize(User::factory()->create(), $additional))->toThrow(AuthorizationException::class);
});

it('accepts one verified invitation and keeps membership administration with the master', function () {
    $owner = User::factory()->create();
    $invited = User::factory()->create();
    $stranger = User::factory()->create();
    $accounts = app(FinancialAccounts::class);
    $invitations = app(FinancialAccountInvitations::class);
    $account = $accounts->create($owner, 'Família');
    $token = $invitations->issue($owner, $account, strtoupper($invited->email));

    expect(DB::table('financial_account_invitations')->value('token_hash'))->toBe(hash('sha256', $token));
    expect(fn () => $invitations->accept($stranger, $token))->toThrow(ValidationException::class);
    expect(fn () => $invitations->accept($invited, $token))->toThrow(ValidationException::class);

    $invited->forceFill(['email_verified_at' => now()])->save();
    expect($invitations->accept($invited, $token)->id)->toBe($account->id);
    expect(fn () => $invitations->accept($invited, $token))->toThrow(ValidationException::class);
    expect(fn () => $invitations->issue($invited, $account, $stranger->email))->toThrow(AuthorizationException::class);
    $accounts->removeMember($owner, $account, $invited);
    expect(fn () => $accounts->authorize($invited, $account))->toThrow(AuthorizationException::class);
});

it('rejects replaced, revoked and expired invitations', function () {
    $owner = User::factory()->create();
    $invited = User::factory()->create(['email_verified_at' => now()]);
    $account = app(FinancialAccounts::class)->create($owner, 'Família');
    $invitations = app(FinancialAccountInvitations::class);
    $replaced = $invitations->issue($owner, $account, $invited->email);
    $revoked = $invitations->issue($owner, $account, $invited->email);
    $invitationId = DB::table('financial_account_invitations')->where('token_hash', hash('sha256', $revoked))->value('id');
    $invitations->revoke($owner, $account, $invitationId);
    $expired = $invitations->issue($owner, $account, $invited->email);

    $this->travel(8)->days();

    foreach ([$replaced, $revoked, $expired] as $token) {
        expect(fn () => $invitations->accept($invited, $token))->toThrow(ValidationException::class);
    }
    expect($account->members()->count())->toBe(1);
});

it('provisions a separate personal account for an invitee who registers after the invitation', function () {
    $owner = User::factory()->create();
    $accounts = app(FinancialAccounts::class);
    $invitations = app(FinancialAccountInvitations::class);
    $shared = $accounts->create($owner, 'Família');
    $email = 'new-member@example.test';
    $token = $invitations->issue($owner, $shared, $email);

    $newUser = User::factory()->create(['email' => $email, 'email_verified_at' => now()]);
    $personal = $accounts->personal($newUser);
    $invitations->accept($newUser, $token);

    expect($newUser->financialAccounts()->count())->toBe(2)
        ->and($personal->members()->whereKey($newUser->id)->firstOrFail()->pivot->role)->toBe('MASTER')
        ->and($shared->members()->whereKey($newUser->id)->firstOrFail()->pivot->role)->toBe('MEMBER');
});

it('accepts a verified invitation only through a state changing request and rejects a different identity', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create(['email_verified_at' => now()]);
    $outsider = User::factory()->create(['email_verified_at' => now()]);
    $account = app(FinancialAccounts::class)->create($owner, 'Família');
    $token = app(FinancialAccountInvitations::class)->issue($owner, $account, $member->email);
    $path = route('financial-account-invitations.show', $token);

    $this->get($path)->assertRedirect('/login');
    $this->actingAs($outsider)->post($path)->assertSessionHasErrors('invite');
    $this->actingAs($member)->get($path)->assertOk()->assertSee('Aceitar convite');
    expect($account->members()->count())->toBe(1);
    $this->post($path)->assertRedirect(App\Filament\Pages\FinancialAccounts::getUrl());
    expect($account->members()->count())->toBe(2);
    $this->post($path)->assertSessionHasErrors('invite');
});

it('authorizes each account contribution read and protects classification after membership revocation', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create(['email_verified_at' => now()]);
    $accounts = app(FinancialAccounts::class);
    $account = $accounts->personal($owner);
    $invitations = app(FinancialAccountInvitations::class);
    $invitations->accept($member, $invitations->issue($owner, $account, $member->email));
    $category = Category::query()->create(['name' => 'Dízimos', 'types' => ['EXPENSE'], 'financial_account_id' => $owner->personalFinancialAccount()->id, 'user_id' => $owner->id]);
    $ownerContext = new FinancialAccountContext($owner, $account);
    $memberContext = new FinancialAccountContext($member, $account);
    $classification = app(ContributionClassification::class);

    $classification->save($ownerContext, ['TITHE' => [$category->id]]);
    expect($classification->effectiveFor($memberContext))->toBe($classification->effectiveFor($ownerContext))
        ->and($classification->effectiveFor(FinancialAccountContext::forPersonalAccount($member)))->toBe([]);
    expect(fn () => $classification->save($memberContext, ['TITHE' => []]))->toThrow(AuthorizationException::class);
    $accounts->removeMember($owner, $account, $member);
    expect(fn () => $classification->effectiveFor($memberContext))->toThrow(AuthorizationException::class);
});

it('rejects cross-account relations and account changes in direct database writes', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $category = Category::query()->create(['name' => 'Receita', 'types' => ['INCOME'], 'financial_account_id' => $owner->personalFinancialAccount()->id, 'user_id' => $owner->id]);
    $otherCategory = Category::query()->create(['name' => 'Personal', 'types' => ['INCOME'], 'financial_account_id' => $other->personalFinancialAccount()->id, 'user_id' => $other->id]);

    expect(fn () => DB::transaction(fn () => DB::table('categories')->where('id', $category->id)->update(['parent_id' => $otherCategory->id])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('categories')->where('id', $category->id)->update(['financial_account_id' => $otherCategory->financial_account_id])))
        ->toThrow(QueryException::class);
    expect($category->fresh()->parent_id)->toBeNull();
});

it('allows a member to modify a shared movement using an explicit context and revokes existing contexts', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create(['email_verified_at' => now()]);
    $account = $owner->personalFinancialAccount();
    $invitations = app(FinancialAccountInvitations::class);
    $invitations->accept($member, $invitations->issue($owner, $account, $member->email));
    $transactions = app(TransactionService::class);
    $entry = Transaction::query()->create([
        'type' => 'INCOME', 'status' => 'PAID', 'amount' => '150.00', 'date' => today(), 'financial_account_id' => $owner->personalFinancialAccount()->id, 'user_id' => $owner->id,
    ]);
    $context = new FinancialAccountContext($member, $account);

    expect($transactions->forAccount($context)->sole()->id)->toBe($entry->id);
    expect($transactions->update($context, $entry, ['amount' => '170.00'])->amount)->toBe('170.00');
    expect(fn () => $transactions->update(FinancialAccountContext::forPersonalAccount($member), $entry, ['amount' => '180.00']))
        ->toThrow(ModelNotFoundException::class);
    $authorizedQuery = $transactions->forAccount($context);
    app(FinancialAccounts::class)->removeMember($owner, $account, $member);
    expect($authorizedQuery->count())->toBe(0);
    expect(fn () => $transactions->delete($context, $entry))->toThrow(AuthorizationException::class);
    expect($entry->fresh()->amount)->toBe('170.00');
});

it('requires verification again after the invitee changes the account email', function () {
    $owner = User::factory()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $email = 'invite-target@example.test';
    $invitations = app(FinancialAccountInvitations::class);
    $invitation = $invitations->issue($owner, $owner->personalFinancialAccount(), $email);

    $user->update(['email' => $email]);
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
    expect(fn () => $invitations->accept($user, $invitation))->toThrow(ValidationException::class);
});

it('manages invitations and revokes member access from the Filament account page', function () {
    Notification::fake();
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $member = User::factory()->create(['email_verified_at' => now()]);
    $outsider = User::factory()->create(['email_verified_at' => now()]);
    $this->actingAs($owner);

    $creation = Livewire::test(App\Filament\Pages\FinancialAccounts::class)
        ->callAction('createAccount', data: ['name' => 'Família'])->assertHasNoErrors();
    $account = $owner->financialAccounts()->where('financial_accounts.name', 'Família')->sole();
    $url = App\Filament\Pages\FinancialAccounts::getUrl();
    $creation->assertRedirect($url);
    Filament::setTenant($account);
    $page = Livewire::test(App\Filament\Pages\FinancialAccounts::class)
        ->callAction('inviteMember', data: ['email' => $member->email])->assertHasNoErrors();
    $path = null;
    Notification::assertSentOnDemand(
        FinancialAccountInvitation::class,
        function ($notification, $channels, $notifiable) use ($member, &$path) {
            $path = $notification->toMail($notifiable)->actionUrl;

            return $notifiable->routes['mail'] === $member->email;
        },
    );

    $this->actingAs($member)->post($path)->assertRedirect(App\Filament\Pages\FinancialAccounts::getUrl());
    $this->get($url)->assertOk()->assertSee($owner->name);
    $this->actingAs($owner);
    Filament::setTenant($account);
    $page->call('removeMember', $member->id)->assertHasNoErrors();
    $this->actingAs($member)->get($url)->assertOk()->assertDontSee($owner->name);
    $this->actingAs($outsider)->post(route('financial-account.select'), ['account' => $account->id])->assertNotFound();
});

it('operates the whole financial domain in a shared account without a panel session', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create(['email_verified_at' => now()]);
    $accounts = app(FinancialAccounts::class);
    $account = $accounts->create($owner, 'Compartilhada');
    $invites = app(FinancialAccountInvitations::class);
    $invites->accept($member, $invites->issue($owner, $account, $member->email));
    $master = new FinancialAccountContext($owner, $account);
    $participant = new FinancialAccountContext($member, $account);
    $tx = app(TransactionService::class);
    $closing = app(TitheClosingService::class);
    $metrics = app(ContributionMetrics::class);
    $month = Carbon::parse('2025-02-01');
    $date = $month->toDateString();
    $request = fn () => (string) Str::uuid();

    ContributionSettings::save($master, ['enabled' => true, 'tithes' => true]);
    $accounts->setAccountsReceivable($master, true);
    expect(fn () => ContributionSettings::save($participant, ['enabled' => false]))->toThrow(AuthorizationException::class);
    expect(fn () => $accounts->setAccountsReceivable($participant, false))->toThrow(AuthorizationException::class);

    $income = $master->createRecord(Category::class, ['name' => 'Rendimento', 'types' => ['INCOME'], 'tithe_income_default' => true]);
    $expenses = $participant->createRecord(Category::class, ['name' => 'Contribuições', 'types' => ['EXPENSE']]);
    $delivery = $participant->createRecord(Category::class, [
        'name' => 'Entregas', 'parent_id' => $expenses->id, 'types' => ['EXPENSE'],
    ]);
    $debtor = $master->createRecord(Person::class, ['name' => 'Cliente', 'types' => ['EXPENSE']]);
    $contact = $participant->createRecord(Person::class, ['name' => 'Contato', 'types' => ['INCOME']]);
    $participant->syncPersonCategories($debtor, [$expenses->id]);
    expect($debtor->categories()->sole()->id)->toBe($expenses->id);

    $entry = $tx->create($participant, ['type' => 'INCOME', 'amount' => '1000.00', 'date' => $date, 'category_id' => $income->id])->record;
    $tx->create($master, ['type' => 'EXPENSE', 'amount' => '5.00', 'date' => $date]);
    $recurrence = $master->createRecord(RecurringTransaction::class, [
        'name' => 'Mensal', 'type' => 'EXPENSE', 'frequency' => 'MONTHLY',
        'next_occurrence_at' => $date, 'amount' => '12.00', 'person_id' => $contact->id,
    ]);
    expect($participant->updateRecord($recurrence, ['amount' => '15.00'])->amount)->toBe('15.00');
    $installments = app(InstallmentGroupService::class)->create($participant, [
        'type' => 'EXPENSE', 'amount' => '20.01', 'date' => $date, 'installments_count' => 2, 'person_id' => $debtor->id,
    ]);
    expect($installments->transactions)->toHaveCount(2)
        ->and($installments->group->financial_account_id)->toBe($account->id);

    $loan = app(LoanOriginationService::class)->create($master, [
        'type' => 'LENT', 'original_amount' => '200.00', 'person_id' => $debtor->id, 'date' => $date,
        'installments_count' => 2, 'first_due_date' => $date,
    ]);
    $payment = app(LoanPaymentService::class)->registerPayment($participant, $loan->loan, [
        'amount' => '60.00', 'date' => $date, 'commitment_id' => $loan->commitments->first()->id,
    ]);
    expect($payment->allocations->first()['amount'])->toBe('60.00')
        ->and(app(LoanBalanceService::class)->remainingBalance($master, $loan->loan))->toBe('140.00');

    $receivable = app(ReceivableSaleService::class)->create($participant, [
        'type' => 'INCOME', 'payment_mode' => 'later', 'amount' => '50.00', 'person_id' => $debtor->id, 'date' => $date,
    ]);
    $received = app(ReceivablePaymentService::class)->registerPayment($master, $receivable, ['amount' => '50.00', 'date' => $date]);
    expect($received->financial_account_id)->toBe($account->id)
        ->and($received->loan_id)->toBe($receivable->id);
    expect(fn () => $participant->createRecord(Category::class, [
        'name' => 'Inválida', 'types' => ['EXPENSE'],
        'parent_id' => FinancialAccountContext::forPersonalAccount($owner)->createRecord(Category::class, ['name' => 'Pessoal', 'types' => ['EXPENSE']])->id,
    ]))->toThrow(ValidationException::class);

    app(ContributionClassification::class)->save($master, ['TITHE' => [$expenses->id]]);
    $calculation = $closing->open($master, $month, $request());
    $partial = $tx->create($master, ['type' => 'EXPENSE', 'amount' => '40.00', 'date' => $date, 'category_id' => $delivery->id])->record;
    expect($closing->confirm($participant, $calculation->id, [$partial->id], $request())->state)->toBe('OPEN');
    $completion = $closing->register($participant, $calculation->id, ['amount' => '60.00', 'date' => $date, 'category_id' => $delivery->id], $request());
    expect($completion->state)->toBe('COMPLETED')->and($completion->completed_by)->toBe($member->id)
        ->and($entry->fresh()->tithed)->toBeTrue();
    $masterSummary = $metrics->forMonth($master, $month);
    $memberSummary = $metrics->forMonth($participant, $month);
    expect($memberSummary['base'])->toBe($masterSummary['base'])
        ->and($memberSummary['delivered'])->toBe($masterSummary['delivered']);
    expect($tx->forAccount(FinancialAccountContext::forPersonalAccount($owner))->count())->toBe(0)
        ->and($tx->forAccount(FinancialAccountContext::forPersonalAccount($member))->count())->toBe(0);
    expect(fn () => $tx->update(FinancialAccountContext::forPersonalAccount($member), $entry, ['description' => 'Externamente']))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => $participant->syncPersonCategories(
        FinancialAccountContext::forPersonalAccount($member)->createRecord(Person::class, ['name' => 'Pessoal', 'types' => ['INCOME']]),
        [$income->id],
    ))->toThrow(AuthorizationException::class);

    $this->artisan('finance:contributions', ['account' => $account->id, 'actor' => $member->id, 'month' => '2025-02'])->assertSuccessful();
    $pendingQuery = app(TitheBase::class)->realized($participant, $month);
    $accounts->removeMember($owner, $account, $member);
    expect($pendingQuery->count())->toBe(0);
    expect(fn () => $tx->create($participant, ['type' => 'INCOME', 'date' => $date, 'amount' => '1.00']))
        ->toThrow(AuthorizationException::class);
    $this->artisan('finance:contributions', ['account' => $account->id, 'actor' => $member->id, 'month' => '2025-02'])->assertFailed();
});

it('isolates tithe request keys by account and still replays pre-migration requests', function () {
    $owner = User::factory()->create();
    $accounts = app(FinancialAccounts::class);
    $closing = app(TitheClosingService::class);
    $transactions = app(TransactionService::class);
    $month = Carbon::parse('2025-02-01');
    $key = (string) Str::uuid();
    $personal = FinancialAccountContext::forPersonalAccount($owner);
    $additional = new FinancialAccountContext($owner, $accounts->create($owner, 'Outra conta'));

    foreach ([$personal, $additional] as $context) {
        ContributionSettings::save($context, ['enabled' => true, 'tithes' => true]);
        $transactions->create($context, [
            'type' => 'INCOME', 'amount' => '300.00', 'date' => $month->toDateString(), 'tithe_eligible' => true,
        ]);
    }

    $first = $closing->open($personal, $month, $key);
    $second = $closing->open($additional, $month, $key);
    expect($first->id)->not->toBe($second->id)
        ->and($closing->open($additional, $month, $key)->id)->toBe($second->id);

    $oldHash = hash('sha256', json_encode([$owner->id, 'OPENED', null, ['month' => '2025-02']], JSON_THROW_ON_ERROR));
    DB::table('tithe_calculation_events')->where('financial_account_id', $personal->account->id)->where('request_id', $key)
        ->update(['intent_hash' => $oldHash]);
    expect($closing->open($personal, $month, $key)->id)->toBe($first->id);
});
