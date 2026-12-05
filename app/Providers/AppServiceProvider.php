<?php

namespace App\Providers;

use App\Filament\Pages\Changelog;
use App\Filament\Pages\SendFeedback;
use App\Filament\Support\FinancialAccountSelection;
use App\Http\Middleware\ResolveFinancialAccount;
use App\Models\FinancialAccount;
use App\Models\User;
use App\Services\FinancialWriteAudit;
use Filament\Facades\Filament;
use Filament\Forms\Components\Toggle;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;
use Pdo\Sqlite;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(FinancialWriteAudit::class);
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            if ($event->connection->getDriverName() === 'sqlite') {
                $registered = new \WeakMap;
                $event->connection->beforeExecuting(function ($query, $bindings, $connection) use ($registered): void {
                    $pdo = $connection->getPdo();
                    if (isset($registered[$pdo])) {
                        return;
                    }

                    $functions = [
                        'finba_audit_actor' => fn () => app(FinancialWriteAudit::class)->actor(),
                        'finba_audit_time' => fn () => now()->toDateTimeString(),
                    ];
                    foreach ($functions as $name => $function) {
                        if ($pdo instanceof Sqlite) {
                            $pdo->createFunction($name, $function, 0);
                        } else {
                            $pdo->sqliteCreateFunction($name, $function, 0);
                        }
                    }
                    $registered[$pdo] = true;
                });
            }
        });

        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn () => view('filament.components.financial-selection-reload'),
        );

        FilamentView::registerRenderHook(PanelsRenderHook::TOPBAR_START, function (): ?View {
            $account = Filament::getTenant();
            $user = Filament::auth()->user();

            return $account instanceof FinancialAccount && $user
                ? view('filament.components.financial-account-menu', ['account' => $account, 'accounts' => $user->getTenants(Filament::getCurrentOrDefaultPanel())])
                : null;
        });

        FilamentView::registerRenderHook(
            'panels::auth.login.form.after',
            fn () => view('auth.socialite.google')
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::TOPBAR_BEFORE,
            fn (): ?\Illuminate\Contracts\View\View => auth()->check()
                ? view('filament.components.alpha-banner', [
                    'changelogUrl' => Changelog::getUrl(),
                    'feedbackUrl' => SendFeedback::getUrl(),
                ])
                : null,
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::USER_MENU_BEFORE,
            fn (): ?\Illuminate\Contracts\View\View => auth()->check()
                ? view('filament.components.pwa-install-button')
                : null,
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): ?\Illuminate\Contracts\View\View => auth()->check()
                ? view('filament.components.pwa-shell')
                : null,
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::FOOTER,
            fn (): ?\Illuminate\Contracts\View\View => auth()->check()
                ? view('filament.components.project-footer')
                : null,
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn () => new HtmlString('
                <meta name="referrer" content="no-referrer">
                <meta name="theme-color" content="#0f1115">
                <meta name="mobile-web-app-capable" content="yes">
                <meta name="apple-mobile-web-app-capable" content="yes">
                <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
                <meta name="apple-mobile-web-app-title" content="Finba.se">
                <link rel="icon" href="/favicon.ico" sizes="any">
                <link rel="icon" type="image/svg+xml" href="/favicon.svg">
                <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
                <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">
                <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
                <link rel="mask-icon" href="/safari-pinned-tab.svg" color="#16c04b">
                <link rel="manifest" href="/manifest.webmanifest">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/transactions.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/loans.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/dashboard.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/profile.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/onboarding.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/alpha-banner.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/changelog.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/roadmap.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/feedback.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/about.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/pwa.css').'">
                <link rel="stylesheet" href="'.Vite::asset('resources/css/filament/ui.css').'">
                <script type="module" src="'.Vite::asset('resources/js/pwa-manager.js').'"></script>
            ')
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Toggle::configureUsing(fn (Toggle $toggle): Toggle => $toggle->onColor('success')->offColor('gray'));

        \Livewire\on('dehydrate', function ($component, $context): void {
            if ($selection = request()->attributes->get(ResolveFinancialAccount::SELECTION)) {
                $context->addMemo('financial_selection', $selection);
            }
        });

        \Livewire\on('snapshot-verified', function (array $snapshot): void {
            $current = request()->attributes->get(ResolveFinancialAccount::SELECTION);
            $original = $snapshot['memo']['financial_selection'] ?? null;
            if ($current !== null || $original !== null) {
                $actor = request()->user();
                $latest = $actor instanceof User ? FinancialAccountSelection::current($actor) : null;
                abort_unless(
                    $current !== null && $current === $original && $current === $latest,
                    409, FinancialAccountSelection::RELOAD, FinancialAccountSelection::CONFLICT_HEADERS,
                );
            }
        });

        Event::listen(DiagnosingHealth::class, function (): void {
            if (config('session.driver') === 'redis') {
                Redis::connection('sessions')->ping();
                Redis::connection('locks')->ping();
            }
            if (config('cache.default') === 'redis') {
                Redis::connection('cache')->ping();
            }
            if (config('queue.default') === 'redis') {
                Redis::connection('queue')->ping();
            }
        });

        $this->validateRedisSeparation();

        if (app()->environment('production')) {
            URL::forceScheme('https');
        }
    }

    private function validateRedisSeparation(): void
    {
        $redisSessions = config('session.driver') === 'redis';
        if (! $redisSessions && config('cache.default') !== 'redis' && config('queue.default') !== 'redis') {
            return;
        }

        $databases = array_map(
            fn (string $connection) => config("database.redis.{$connection}.database"),
            ['cache', 'sessions', 'locks', 'queue'],
        );
        if (count(array_unique($databases)) !== count($databases)) {
            throw new \LogicException('Redis cache, sessions, locks and queue require distinct logical databases.');
        }

        if (($redisSessions && (config('session.connection') !== 'sessions' || config('session.block_store') !== 'redis-locks'
                || ! in_array(config('session.store'), [null, 'redis'], true)))
            || config('cache.stores.redis.connection') !== 'cache'
            || config('cache.stores.redis.lock_connection') !== 'locks'
            || config('queue.connections.redis.connection') !== 'queue') {
            throw new \LogicException('Redis stores must use their dedicated connections.');
        }
    }
}
