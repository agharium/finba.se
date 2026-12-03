<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
});

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

check($app->environment('testing') && getenv('FINBA_DISPOSABLE_POSTGRES') === '1'
    && config('database.default') === 'pgsql'
    && config('database.connections.pgsql.host') === '127.0.0.1'
    && config('database.connections.pgsql.database') === 'finba_migrations_validation'
    && config('database.connections.pgsql.search_path') === 'public'
    && ! config('database.connections.pgsql.url'), 'Use the dedicated disposable PostgreSQL database.');
check(DB::getSchemaBuilder()->getTables('public') === []
    && (int) DB::scalar("SELECT count(*) FROM pg_proc WHERE pronamespace = 'public'::regnamespace") === 0, 'The validation database must start empty.');

function runMigration(string $command, array $parameters = []): void
{
    $exit = Artisan::call($command, ['--force' => true, ...$parameters]);
    check($exit === 0, $command.PHP_EOL.Artisan::output());
}

function checkObjects(int $functions, int $triggers): void
{
    check((int) DB::scalar(<<<'SQL'
        SELECT count(*) FROM pg_proc p
        JOIN pg_namespace n ON n.oid = p.pronamespace
        WHERE n.nspname = current_schema() AND p.proname LIKE 'finba_%'
        SQL) === $functions, 'Unexpected number of Finba functions.');
    check((int) DB::scalar(<<<'SQL'
        SELECT count(*) FROM pg_trigger t
        JOIN pg_class c ON c.oid = t.tgrelid
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = current_schema() AND NOT t.tgisinternal AND t.tgname LIKE 'finba_%'
        SQL) === $triggers, 'Unexpected number of Finba triggers.');
}

runMigration('migrate');
checkObjects(16, 35);
$functionOid = DB::scalar("SELECT 'public.finba_guard_category_history()'::regprocedure::oid");
DB::statement('CREATE FUNCTION public.migration_sentinel() RETURNS integer LANGUAGE sql AS $$ SELECT 42 $$');
DB::statement('CREATE SCHEMA migration_support');
DB::statement('CREATE FUNCTION migration_support.finba_guard_category_history() RETURNS integer LANGUAGE sql AS $$ SELECT 84 $$');

for ($replay = 0; $replay < 2; $replay++) {
    runMigration('migrate:fresh');
    checkObjects(16, 35);
    check(DB::scalar("SELECT 'public.finba_guard_category_history()'::regprocedure::oid") === $functionOid, 'Replay replaced the identity of the existing function.');
    check((int) DB::scalar('SELECT public.migration_sentinel()') === 42, 'Replay altered an independent function.');
    check((int) DB::scalar('SELECT migration_support.finba_guard_category_history()') === 84, 'Replay touched a same-named function in another schema.');
}
echo "PostgreSQL empty migration and two consecutive fresh replays passed.\n";

// Remove the dependent FK migration before reverting the audit migration.
runMigration('migrate:rollback', ['--step' => 2]);
checkObjects(15, 16);
check(! Schema::hasColumn('transactions', 'updated_by'), 'The audit column survived rollback.');
runMigration('migrate');
checkObjects(16, 35);

DB::statement('CREATE SCHEMA migration_rollback');
config(['database.connections.pgsql.search_path' => 'migration_rollback']);
DB::purge('pgsql');
$staged = array_map(
    fn (string $path) => 'database/migrations/'.basename($path),
    array_filter(glob(database_path('migrations/*.php')), fn (string $path) => strcmp(basename($path), '2026_12_02_150400') < 0),
);
runMigration('migrate', ['--path' => array_values($staged)]);
checkObjects(15, 16);
runMigration('migrate:rollback', ['--step' => 1]);
checkObjects(2, 3);
runMigration('migrate:rollback', ['--step' => 3]);
checkObjects(1, 1);
runMigration('migrate:rollback', ['--step' => 1]);
checkObjects(0, 0);
check(! Schema::hasColumn('categories', 'archived_at'), 'Confirmation metadata survived rollback.');
runMigration('migrate');
checkObjects(16, 35);
check((int) DB::scalar('SELECT public.migration_sentinel()') === 42, 'Rollback affected a function in another schema.');
echo "PostgreSQL function and trigger rollback/reapplication checks passed.\n";
