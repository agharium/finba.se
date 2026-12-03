<?php

use App\Enums\IncomePaymentMode;
use App\Enums\LoanStatus;
use App\Enums\LoanType;
use App\Enums\TransactionType;
use App\Exceptions\ReceivableSaleException;
use App\Models\Loan;
use App\Models\Person;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FinancialAccountContext;
use App\Services\ReceivableSaleService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function createReceivableUser(array $settings = []): User
{
    return User::factory()->create([
        'name' => 'Receivable User',
        'email' => fake()->unique()->safeEmail(),
        'password' => 'password',
        'email_verified_at' => now(),
        'settings' => array_merge([
            'advanced' => true,
            'tither' => false,
            'accounts_receivable' => true,
        ], $settings),
    ]);
}

function receivableFormData(User $user, Person $person, array $overrides = []): array
{
    return array_merge([
        'type' => TransactionType::INCOME->value,
        'payment_mode' => IncomePaymentMode::LATER->value,
        'amount' => 250.50,
        'description' => 'Venda de produtos',
        'person_id' => $person->id,
        'financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id,
        'status' => 'PAID',
        'date' => now()->toDateString(),
    ], $overrides);
}

function createPerson(User $user, array $attributes = []): Person
{
    return Person::query()->create(array_merge([
        'name' => fake()->name(),
        'types' => ['CONTACT'],
        'financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id,
    ], $attributes));
}

it('creates a receivable loan when payment mode is later', function () {
    $user = createReceivableUser();
    $person = createPerson($user);

    $loan = app(ReceivableSaleService::class)->create(
        FinancialAccountContext::forPersonalAccount($user),
        receivableFormData($user, $person),
    );

    expect($loan)->toBeInstanceOf(Loan::class)
        ->and($loan->type)->toBe(LoanType::RECEIVABLE)
        ->and($loan->status)->toBe(LoanStatus::OPEN)
        ->and($loan->original_amount)->toBe('250.50')
        ->and($loan->person_id)->toBe($person->id)
        ->and($loan->user_id)->toBe($user->id)
        ->and($loan->description)->toBe('Venda de produtos');

    expect(Loan::query()->count())->toBe(1);
});

it('does not create a transaction for receivable sales', function () {
    $user = createReceivableUser();
    $person = createPerson($user);

    app(ReceivableSaleService::class)->create(
        FinancialAccountContext::forPersonalAccount($user),
        receivableFormData($user, $person),
    );

    expect(Transaction::query()->count())->toBe(0);
});

it('uses default description when receivable sale has no description', function () {
    $user = createReceivableUser();
    $person = createPerson($user);

    $loan = app(ReceivableSaleService::class)->create(
        FinancialAccountContext::forPersonalAccount($user),
        receivableFormData($user, $person, ['description' => null]),
    );

    expect($loan->description)->toBe('Venda a prazo');
});

it('still creates a transaction for immediate income', function () {
    $user = createReceivableUser();

    $transaction = Transaction::query()->create(
        app(TransactionService::class)->prepareAttributes([
            'type' => TransactionType::INCOME->value,
            'payment_mode' => IncomePaymentMode::NOW->value,
            'amount' => 180,
            'description' => 'Receita imediata',
            'financial_account_id' => $user->personalFinancialAccount()->id, 'user_id' => $user->id,
            'status' => 'PAID',
            'date' => now()->toDateString(),
        ]),
    );

    expect($transaction)->toBeInstanceOf(Transaction::class)
        ->and($transaction->amount)->toBe('180.00')
        ->and(Loan::query()->count())->toBe(0)
        ->and(Transaction::query()->count())->toBe(1);
});

it('persists person_id on receivable loans', function () {
    $user = createReceivableUser();
    $person = createPerson($user, ['name' => 'Cliente A']);

    app(ReceivableSaleService::class)->create(
        FinancialAccountContext::forPersonalAccount($user),
        receivableFormData($user, $person),
    );

    $loan = Loan::query()->first();

    expect($loan?->person_id)->toBe($person->id)
        ->and($loan?->person?->name)->toBe('Cliente A');
});

it('stores receivable value in original_amount', function () {
    $user = createReceivableUser();
    $person = createPerson($user);

    app(ReceivableSaleService::class)->create(
        FinancialAccountContext::forPersonalAccount($user),
        receivableFormData($user, $person, ['amount' => 999.99]),
    );

    expect(Loan::query()->value('original_amount'))->toBe('999.99');
});

it('blocks receivable sales for users without accounts receivable', function () {
    $user = User::factory()->create([
        'name' => 'Basic User',
        'email' => fake()->unique()->safeEmail(),
        'password' => 'password',
        'email_verified_at' => now(),
        'settings' => [
            'advanced' => true,
            'tither' => false,
            'accounts_receivable' => false,
        ],
    ]);
    $person = createPerson($user);

    expect(fn () => app(ReceivableSaleService::class)->create(
        FinancialAccountContext::forPersonalAccount($user),
        receivableFormData($user, $person),
    ))->toThrow(ReceivableSaleException::class, 'Vendas a prazo não estão habilitadas para este usuário.');

    expect(Loan::query()->count())->toBe(0);
});

it('requires a person for receivable sales', function () {
    $user = createReceivableUser();

    expect(fn () => app(ReceivableSaleService::class)->create(
        FinancialAccountContext::forPersonalAccount($user),
        receivableFormData($user, createPerson($user), ['person_id' => null]),
    ))->toThrow(ReceivableSaleException::class, 'Selecione uma pessoa para criar a conta a receber.');
});

it('requires a positive amount for receivable sales', function () {
    $user = createReceivableUser();
    $person = createPerson($user);

    expect(fn () => app(ReceivableSaleService::class)->create(
        FinancialAccountContext::forPersonalAccount($user),
        receivableFormData($user, $person, ['amount' => 0]),
    ))->toThrow(ReceivableSaleException::class, 'Informe um valor válido para a venda a prazo.');
});

it('strips payment_mode before persisting transactions', function () {
    $attributes = app(TransactionService::class)->prepareAttributes([
        'type' => TransactionType::INCOME->value,
        'payment_mode' => IncomePaymentMode::NOW->value,
        'amount' => 50,
        'user_id' => 'user-id',
        'status' => 'PAID',
        'date' => now()->toDateString(),
    ]);

    expect($attributes)->not->toHaveKey('payment_mode');
});
