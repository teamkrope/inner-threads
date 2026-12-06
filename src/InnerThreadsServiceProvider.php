<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use TeamKrope\InnerThreads\Console\Doctor;
use TeamKrope\InnerThreads\Console\PurgeInstallation;
use TeamKrope\InnerThreads\Console\ReencryptBodies;
use TeamKrope\InnerThreads\Contracts\UserDirectory;
use TeamKrope\InnerThreads\Http\AssetController;
use TeamKrope\InnerThreads\Support\BodyCipher;
use TeamKrope\InnerThreads\Support\Realtime;

final class InnerThreadsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! $this->app->configurationIsCached()) {
            $config = $this->app['config'];
            $defaults = require __DIR__.'/../config/inner-threads.php';
            $config->set('inner-threads', $this->merge($defaults, $config->get('inner-threads', [])));
        }

        $this->app->bind(UserDirectory::class, fn ($app) => $app->make(config('inner-threads.directory')));
        $this->app->scoped(BodyCipher::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'inner-threads');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'inner-threads');

        if (config('inner-threads.enabled')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/inner-threads.php');

            if (! $this->app->routesAreCached() && config('inner-threads.widget.serve_assets')) {
                Route::get('inner-threads/assets/{revision}/{file}', AssetController::class)
                    ->where('revision', '[a-f0-9]{16}')
                    ->name('inner-threads.assets');
            }

            if (config('inner-threads.realtime.enabled')) {
                Realtime::register();
            }
        }

        if ($this->app->runningInConsole()) {
            $this->commands([Doctor::class, PurgeInstallation::class, ReencryptBodies::class]);
            $this->publishes([
                __DIR__.'/../config/inner-threads.php' => config_path('inner-threads.php'),
            ], 'inner-threads-config');
            $this->publishes([
                __DIR__.'/../resources/assets' => public_path(config('inner-threads.widget.asset_path')),
            ], 'inner-threads-assets');
            $this->publishes([
                __DIR__.'/../resources/lang' => $this->app->langPath('vendor/inner-threads'),
            ], 'inner-threads-lang');
        }
    }

    private function merge(array $defaults, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            $default = $defaults[$key] ?? null;
            $defaults[$key] = is_array($value) && is_array($default) && ! array_is_list($default)
                ? $this->merge($default, $value)
                : $value;
        }

        return $defaults;
    }
}
