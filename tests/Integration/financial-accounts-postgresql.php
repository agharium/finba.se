<?php

use App\Models\User;
use App\Services\FinancialAccountInvitations;
use App\Services\FinancialAccounts;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

check($app->environment('testing') && config('database.default') === 'pgsql'
    && config('database.connections.pgsql.database') === 'finba_accounts_validation'
    && config('database.connections.pgsql.host') === '127.0.0.1'
    && config('database.connections.pgsql.search_path') === 'finba_accounts_legacy'
    && ! config('database.connections.pgsql.url'), 'Configure the isolated PostgreSQL test schema.');
check(! Schema::hasTable('migrations'), 'The fixture requires an empty schema.');

$legacy = array_map(
    fn (string $file) => 'database/migrations/'.basename($file),
    array_filter(glob(database_path('migrations/*.php')), fn (string $file) => strcmp(basename($file), '2026_12_02_150000') < 0),
);
check(Artisan::call('migrate', ['--path' => array_values($legacy), '--force' => true]) === 0, Artisan::output());

$ownerId = (string) Str::uuid();
$otherId = (string) Str::uuid();
$categoryId = (string) Str::uuid();
$transactionId = (string) Str::uuid();
DB::table('users')->insert([
    ['id' => $ownerId, 'email' => 'owner@example.test', 'settings' => '{"tither":true,"accounts_receivable":true}', 'email_verified_at' => now()],
    ['id' => $otherId, 'email' => 'member@example.test', 'settings' => '{}', 'email_verified_at' => now()],
]);
DB::table('categories')->insert(['id' => $categoryId, 'user_id' => $ownerId, 'name' => 'Receita', 'types' => '["INCOME"]']);
DB::table('transactions')->insert([
    'id' => $transactionId, 'user_id' => $otherId, 'category_id' => $categoryId,
    'type' => 'INCOME', 'amount' => '123.45', 'date' => '2026-11-30',
]);

try {
    Artisan::call('migrate', ['--force' => true]);
    throw new RuntimeException('The cross-owner fixture should block migration.');
} catch (RuntimeException $exception) {
    check(str_contains($exception->getMessage(), 'transactions.category_id'), $exception->getMessage());
}
check(! Schema::hasColumn('transactions', 'financial_account_id'), 'The failed migration must not add ownership columns.');
DB::table('transactions')->where('id', $transactionId)->update(['user_id' => $ownerId]);
$transition = array_map(fn (string $file) => 'database/migrations/'.basename($file), glob(database_path('migrations/2026_12_02_150[012]00_*.php')));
check(Artisan::call('migrate', ['--path' => $transition, '--force' => true]) === 0, Artisan::output());
check(Schema::hasColumn('transactions', 'financial_account_id'), 'The transition schema is missing.');
DB::table('transactions')->where('id', $transactionId)->update(['financial_account_id' => null]);
check(Artisan::call('migrate', ['--force' => true]) === 0, Artisan::output());

$owner = User::query()->findOrFail($ownerId);
$member = User::query()->findOrFail($otherId);
$account = app(FinancialAccounts::class)->personal($owner);
$transaction = DB::table('transactions')->where('id', $transactionId)->first();
$unsafeForeignKeys = DB::selectOne(<<<'SQL'
    SELECT COUNT(*) AS total FROM pg_constraint c
    JOIN pg_attribute a ON a.attrelid = c.conrelid AND c.conkey = ARRAY[a.attnum]
    WHERE c.connamespace = current_schema()::regnamespace AND c.confrelid = 'users'::regclass
      AND c.contype = 'f' AND c.confdeltype = 'c' AND a.attname = 'user_id'
      AND c.conrelid::regclass::text IN ('categories', 'people', 'category_person', 'loans', 'commitments',
          'installment_groups', 'recurring_transactions', 'transactions', 'tithe_calculations')
    SQL);
check((int) $unsafeForeignKeys->total === 0, 'A legacy owner FK still cascades deletion.');
check($transaction->updated_by === null, 'Migration attributed a historical transaction to a user.');
check($transaction->financial_account_id === $account->id && $transaction->user_id === $ownerId
    && $transaction->category_id === $categoryId && $transaction->amount === '123.45', 'Backfill changed transaction data.');
check(DB::table('categories')->where('id', $categoryId)->value('financial_account_id') === $account->id, 'Category account mismatch.');
check($account->settings['contributions']['tithes'] === true && $account->settings['accounts_receivable'] === true, 'Legacy financial settings were not preserved.');

check(! isset($owner->settings['tither'], $owner->settings['accounts_receivable']), 'Legacy financial settings remained on the user.');
$otherAccount = $member->personalFinancialAccount();
$otherCategory = (string) Str::uuid();
DB::table('categories')->insert([
    'id' => $otherCategory, 'user_id' => $otherId, 'financial_account_id' => $otherAccount->id,
    'name' => 'Outra receita', 'types' => '["INCOME"]',
]);
foreach ([
    ['category_id' => $otherCategory],
    ['financial_account_id' => $otherAccount->id],
    ['financial_account_id' => null],
] as $change) {
    try {
        DB::transaction(fn () => DB::table('transactions')->where('id', $transactionId)->update($change));
        throw new RuntimeException('PostgreSQL accepted an invalid transaction ownership change.');
    } catch (QueryException $exception) {
        check($exception->getCode() === '23514', $exception->getMessage());
    }
}

$invites = app(FinancialAccountInvitations::class);
$token = $invites->issue($owner, $account, $member->email);
$invites->accept($member, $token);
check($account->members()->whereKey($otherId)->firstOrFail()->pivot->role === 'MEMBER', 'Invitation assigned the wrong role.');

try {
    DB::transaction(fn () => $account->members()->detach($ownerId));
    throw new RuntimeException('PostgreSQL allowed a masterless account.');
} catch (PDOException $exception) {
    check($exception->getCode() === '23514', $exception->getMessage());
}
check($account->members()->wherePivot('role', 'MASTER')->count() === 1, 'Master membership was lost.');
echo "PostgreSQL legacy and transition migrations, backfill, cross-account constraints, invitation and deferred master constraint passed.\n";
