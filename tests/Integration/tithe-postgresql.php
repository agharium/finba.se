<?php

use App\Models\Category;
use App\Models\TitheCalculation;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ContributionClassification;
use App\Services\ContributionMetrics;
use App\Services\TitheClosingService;
use App\Services\TransactionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
    && config('database.connections.pgsql.database') === 'finba_tithe_test'
    && config('database.connections.pgsql.host') === '127.0.0.1'
    && ! config('database.connections.pgsql.url'), 'Configure the isolated PostgreSQL test database.');
check(Artisan::call('migrate', ['--force' => true]) === 0, Artisan::output());

function race(Closure $operation): array
{
    DB::purge();
    $barrier = tempnam(sys_get_temp_dir(), 'finba-race-');
    $children = [];
    foreach ([0, 1] as $index) {
        $pid = pcntl_fork();
        check($pid !== -1, 'Unable to fork.');
        if ($pid === 0) {
            while (filesize($barrier) === 0) {
                clearstatcache(true, $barrier);
                usleep(1000);
            }
            try {
                $operation($index);
                exit(0);
            } catch (QueryException $exception) {
                if ($exception->getCode() === '23505') {
                    exit(10);
                }
                if ($exception->getCode() === '23503') {
                    exit(12);
                }
                fwrite(STDERR, $exception->getMessage().PHP_EOL);
                exit(20);
            } catch (ValidationException) {
                exit(11);
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception->getMessage().PHP_EOL);
                exit(21);
            }
        }
        $children[] = $pid;
    }
    file_put_contents($barrier, 'go');
    $codes = [];
    foreach ($children as $child) {
        pcntl_waitpid($child, $status);
        $codes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 22;
    }
    unlink($barrier);
    sort($codes);

    return $codes;
}

$user = User::factory()->create(['settings' => ['tither' => true]]);
$category = Category::query()->create(['user_id' => $user->id, 'name' => 'Tithe', 'types' => ['EXPENSE']]);
app(ContributionClassification::class)->save($user, ['TITHE' => [$category->id]]);
$month = Carbon::parse('2025-02-01');
$entry = fn (string $type, string $amount, array $extra = []) => Transaction::query()->create([
    'user_id' => $user->id, 'type' => $type, 'amount' => $amount, 'date' => '2025-02-02',
    'status' => 'PAID', 'tithe_eligible' => true, ...$extra,
]);
$income = $entry('INCOME', '800.05');
$deduction = $entry('EXPENSE', '0.00');
$payment = $entry('EXPENSE', '30.01', ['category_id' => $category->id]);
$id = (string) Str::uuid();
check(race(fn () => app(TitheClosingService::class)->open($user, $month, $id)) === [0, 0], 'Concurrent opening failed.');
$open = TitheCalculation::query()->sole();
check($open->tithe_amount === '80.01' && ! $income->tithed && ! $deduction->tithed, 'Incorrect decimal rounding or reservation.');
check(DB::table('tithe_calculation_items')->count() === 2, 'Duplicate reservation.');
$id = (string) Str::uuid();
check(race(fn () => app(TitheClosingService::class)->confirm($user, $open->id, [$payment->id], $id)) === [0, 0], 'Concurrent confirmation failed.');
check($open->remaining() === '50.00' && $open->activeAllocations()->count() === 1, 'Duplicate allocation or incorrect balance.');

$summary = app(ContributionMetrics::class)->forMonth($user, $month);
check($summary['reserved_base'] === '800.05' && $summary['open_tithe_balance'] === '50.00'
    && $summary['available_base'] === '0.00' && $summary['delivered']['TITHE'] === '30.01', 'Incorrect PostgreSQL dashboard summary.');

$unused = $entry('EXPENSE', '90.00', ['category_id' => $category->id]);
$unreserved = $entry('INCOME', '100.00');
$other = $open->replicate();
$other->save();
$ids = [$open->id, $other->id];
check(race(fn (int $index) => DB::transaction(fn () => DB::table('tithe_calculation_items')->insert([
    'tithe_calculation_id' => $ids[$index], 'transaction_id' => $unreserved->id, 'role' => 'INCOME', 'amount' => '100.00',
]))) === [0, 10], 'The reservation index failed to reject a concurrent duplicate.');
check(race(fn (int $index) => DB::transaction(fn () => DB::table('tithe_delivery_allocations')->insert([
    'id' => (string) Str::uuid(), 'tithe_calculation_id' => $ids[$index], 'transaction_id' => $unused->id,
    'amount' => '0.01', 'confirmed_by' => $user->id, 'confirmed_at' => now(),
]))) === [0, 10], 'The delivery index failed to reject a concurrent duplicate.');

$service = app(TitheClosingService::class);
$id = (string) Str::uuid();
$data = ['amount' => $open->remaining(), 'date' => '2025-02-03', 'category_id' => $category->id];
$count = Transaction::query()->count();
check(race(fn () => app(TitheClosingService::class)->register($user, $open->id, $data, $id)) === [0, 0], 'Concurrent registration failed.');
check(Transaction::query()->count() === $count + 1 && $open->fresh()->state === 'COMPLETED' && $income->tithed, 'Registration or completion was not atomic.');
$service->reopen($user, $open->id, 'Review', (string) Str::uuid());
check(! $income->tithed && $income->activeTitheReservations()->exists(), 'Reopening did not retain the reservation.');
$service->cancel($user, $open->id, 'Cancel', (string) Str::uuid());
check(! $income->activeTitheReservations()->exists() && Transaction::query()->count() === $count + 1, 'Cancellation altered the ledger or kept an active reservation.');
$key = fn (): string => (string) Str::uuid();
$fixture = function () use ($month): array {
    $owner = User::factory()->create(['settings' => ['tither' => true]]);
    $category = Category::query()->create(['user_id' => $owner->id, 'name' => 'Tithe', 'types' => ['EXPENSE']]);
    app(ContributionClassification::class)->save($owner, ['TITHE' => [$category->id]]);
    $make = fn (array $attributes = []) => Transaction::query()->create([
        'user_id' => $owner->id, 'type' => 'INCOME', 'amount' => '1000.00', 'date' => $month->toDateString(),
        'status' => 'PAID', 'tithe_eligible' => true, ...$attributes,
    ]);

    return [$owner, $category, $make];
};

[$owner, $category, $make] = $fixture();
$make();
check(race(fn () => app(TitheClosingService::class)->open($owner, $month, $key())) === [0, 11], 'Two different requests reserved the same base.');
$first = TitheCalculation::where('user_id', $owner->id)->sole();
$make();
$second = $service->open($owner, $month, $key());
$delivery = $make(['type' => 'EXPENSE', 'category_id' => $category->id, 'amount' => '125.00']);
$obligations = [$first->id, $second->id];
check(race(fn (int $index) => app(TitheClosingService::class)->confirm($owner, $obligations[$index], [$delivery->id], $key())) === [0, 11], 'Two different confirmations allocated the same delivery.');
check(DB::table('tithe_delivery_allocations')->where('transaction_id', $delivery->id)->value('amount') === '100.00', 'Excess was improperly applied.');

[$owner, $category, $make] = $fixture();
$income = $make();
$result = race(fn (int $index) => $index === 0
    ? app(TitheClosingService::class)->open($owner, $month, $key())
    : app(TransactionService::class)->update($income, ['amount' => '1100.00']));
check(in_array($result, [[0, 0], [0, 11]], true), 'Edit/open race failed.');
$closing = TitheCalculation::where('user_id', $owner->id)->sole();
check($closing->base_amount === $income->fresh()->amount, 'Edit/open produced a stale snapshot.');
$payment = $make(['type' => 'EXPENSE', 'category_id' => $category->id, 'amount' => $closing->tithe_amount]);
$service->confirm($owner, $closing->id, [$payment->id], $key());
check(race(fn (int $index) => $index === 0
    ? app(TitheClosingService::class)->reopen($owner, $closing->id, 'Review', $key())
    : app(TransactionService::class)->update($income, ['amount' => '1500.00'])) === [0, 11], 'Reopen/edit allowed a protected update.');
$result = race(fn (int $index) => $index === 0
    ? app(TitheClosingService::class)->cancel($owner, $closing->id, 'Cancel', $key())
    : app(TitheClosingService::class)->confirm($owner, $closing->id, [], $key()));
check(in_array($result, [[0, 0], [0, 11]], true) && $closing->fresh()->state === 'CANCELLED'
    && ! $payment->activeTitheDeliveries()->exists(), 'Cancel/confirm left an active allocation.');

foreach (['classification', 'hierarchy', 'deletion'] as $change) {
    [$owner, $category, $make] = $fixture();
    $child = Category::query()->create([
        'user_id' => $owner->id, 'name' => 'Child', 'types' => ['EXPENSE'], 'parent_id' => $category->id,
    ]);
    $make();
    $closing = $service->open($owner, $month, $key());
    $payment = $make(['type' => 'EXPENSE', 'category_id' => $child->id, 'amount' => '100.00']);
    $result = race(function (int $index) use ($change, $owner, $child, $closing, $payment, $key) {
        if ($index === 0) {
            app(TitheClosingService::class)->confirm($owner, $closing->id, [$payment->id], $key());

            return;
        }

        match ($change) {
            'classification' => app(ContributionClassification::class)->save($owner, ['TITHE' => []]),
            'hierarchy' => $child->update(['parent_id' => null]),
            'deletion' => DB::table('categories')->where('id', $child->id)->delete(),
        };
    });
    check(in_array($result, $change === 'deletion' ? [[0, 12]] : [[0, 0], [0, 11]], true), 'Unexpected category/settlement race.');
    if ($closing->fresh()->state === 'COMPLETED') {
        check(DB::table('tithe_delivery_allocations')->where('transaction_id', $payment->id)->value('confirmed_classification_source_id')
            === $category->id, 'A confirmed historical classification was lost.');
    }
}

[$owner, $category, $make] = $fixture();
$make();
$keyForOpen = $key();
check(race(fn () => app(TitheClosingService::class)->open($owner, $month, $keyForOpen)) === [0, 0], 'Equivalent retry failed.');
try {
    $service->open($owner, $month->copy()->addMonth(), $keyForOpen);
    check(false, 'A conflicting key was accepted.');
} catch (ValidationException) {
    check(TitheCalculation::where('user_id', $owner->id)->count() === 1, 'Conflicting key wrote another calculation.');
}

[$owner, $category, $make] = $fixture();
$make();
check(race(function (int $index) use ($owner, $month, $key): void {
    if ($index === 0) {
        app(TitheClosingService::class)->open($owner, $month, $key());

        return;
    }
    for ($read = 0; $read < 8; $read++) {
        $summary = app(ContributionMetrics::class)->forMonth($owner, $month);
        check(bcadd($summary['available_base'], $summary['reserved_base'], 2) === '1000.00', 'Read mixed different transaction snapshots.');
    }
}) === [0, 0], 'Concurrent dashboard query failed.');

echo 'PostgreSQL migrations, decimal precision, concurrent reservations/allocations/registration, reopening, cancellation, mutation races, request conflicts and coherent reads passed.'.PHP_EOL;
