<?php

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
});

function check(bool $valid, string $message): void
{
    if (! $valid) {
        throw new RuntimeException($message);
    }
}

class RedisIntegrationProbe implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $key, public bool $fail = false) {}

    public function handle(): void
    {
        if ($this->fail) {
            throw new RuntimeException('Intentional Redis integration failure.');
        }

        Cache::put($this->key, 'processed', 60);
    }
}

check($app->environment('testing') && extension_loaded('redis') && config('database.redis.client') === 'phpredis'
    && config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:'
    && ! config('database.connections.sqlite.url') && getenv('FINBA_DISPOSABLE_REDIS') === '1', 'Use the disposable Redis test setup.');
check(config('session.driver') === 'redis' && config('session.block_store') === 'redis-locks'
    && config('cache.default') === 'redis' && config('queue.default') === 'redis', 'Redis drivers must be active.');
foreach (['cache' => 11, 'sessions' => 12, 'locks' => 13, 'queue' => 14] as $connection => $database) {
    check(config("database.redis.{$connection}.host") === '127.0.0.1'
        && config("database.redis.{$connection}.database") === $database, 'Unexpected Redis test database.');
    check((bool) Redis::connection($connection)->ping(), "Could not connect to {$connection}.");
}

function sessionRequest(string $id): Request
{
    $request = Request::create('/', 'GET', [], [config('session.cookie') => $id]);
    $request->setRouteResolver(fn () => new Route(['GET'], '/', fn () => response('test')));

    return $request;
}

$id = Str::random(40);
$probe = 'integration:'.Str::uuid();
app(StartSession::class)->handle(sessionRequest($id), function (Request $request) {
    $request->session()->put('count', 0);

    return response('created');
});

foreach (['cache', 'sessions', 'locks', 'queue'] as $connection) {
    Redis::purge($connection);
}
$children = [];
foreach ([0, 1] as $index) {
    $pid = pcntl_fork();
    check($pid >= 0, 'Could not fork PHP.');
    if ($pid === 0) {
        app('session')->forgetDrivers();
        app(StartSession::class)->handle(sessionRequest($id), function (Request $request) {
            $count = $request->session()->get('count');
            usleep(150000);
            $request->session()->put('count', $count + 1);

            return response('updated');
        });
        exit(0);
    }
    $children[] = $pid;
}
foreach ($children as $pid) {
    pcntl_waitpid($pid, $status);
    check(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'A session request failed.');
}
app('session')->forgetDrivers();
app(StartSession::class)->handle(sessionRequest($id), function (Request $request) {
    check($request->session()->get('count') === 2, 'Concurrent session writes did not serialize.');

    return response('read');
});

check(Artisan::call('migrate', ['--force' => true]) === 0, Artisan::output());
$queue = 'probe-'.Str::uuid();
Queue::push(new RedisIntegrationProbe($probe), queue: $queue);
Queue::push(new RedisIntegrationProbe($probe, fail: true), queue: $queue);
$lock = Cache::lock($probe, 30);
check($lock->get(), 'Could not acquire the lock.');
Cache::put($probe, 'cache', 60);
check(Artisan::call('cache:clear', ['store' => 'redis']) === 0, Artisan::output());
check(Cache::get($probe) === null, 'Cache was not cleared.');
check(! Cache::lock($probe, 30)->get(), 'Clearing cache released a live lock.');
check(Queue::size($queue) === 2, 'Clearing cache removed queued jobs.');
app('session')->forgetDrivers();
app(StartSession::class)->handle(sessionRequest($id), function (Request $request) {
    check($request->session()->get('count') === 2, 'Clearing cache removed the session.');

    return response('read');
});
$lock->release();

for ($index = 0; $index < 2; $index++) {
    Artisan::call('queue:work', ['connection' => 'redis', '--queue' => $queue, '--once' => true, '--tries' => 1, '--timeout' => 30]);
}
check(Cache::get($probe) === 'processed', 'The worker did not execute the job.');
check(DB::table('failed_jobs')->where('queue', $queue)->count() === 1, 'The failed job was not recorded.');

$client = Redis::connection('locks')->client();
$maxmemory = $client->rawCommand('CONFIG', 'GET', 'maxmemory')[1];
$executed = false;
config(['session.block_wait_seconds' => 1]);
try {
    check($client->rawCommand('CONFIG', 'SET', 'maxmemory', '1') === true
        || $client->rawCommand('CONFIG', 'GET', 'maxmemory')[1] === '1', 'Could not set the disposable Redis memory limit.');
    try {
        app(StartSession::class)->handle(sessionRequest($id), function () use (&$executed) {
            $executed = true;

            return response('unexpected');
        });
        throw new RuntimeException('A saturated Redis did not interrupt the request.');
    } catch (RedisException|LockTimeoutException) {
        check(! $executed, 'A request ran while Redis was refusing lock writes.');
    }
} finally {
    $client->rawCommand('CONFIG', 'SET', 'maxmemory', $maxmemory);
}
echo "Redis memory exhaustion rejects new session locks.\n";

config(['database.redis.locks.port' => 1]);
Redis::clearResolvedInstance('redis');
app()->forgetInstance('redis');
Cache::forgetDriver('redis-locks');
$executed = false;
try {
    app(StartSession::class)->handle(sessionRequest($id), function () use (&$executed) {
        $executed = true;

        return response('unexpected');
    });
    throw new RuntimeException('An unavailable lock backend did not interrupt the request.');
} catch (RedisException) {
    check(! $executed, 'A request ran without acquiring the Redis lock.');
}
echo "PhpRedis sessions, concurrent session locks, cache isolation, queue worker, failed jobs and unavailable-lock checks passed.\n";
