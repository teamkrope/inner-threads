<?php

declare(strict_types=1);

namespace Unknown017\Messages;

use Illuminate\Support\ServiceProvider;
use Unknown017\Messages\Console\ReencryptBodies;
use Unknown017\Messages\Contracts\UserDirectory;
use Unknown017\Messages\Support\BodyCipher;
use Unknown017\Messages\Support\Realtime;

final class MessagesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! $this->app->configurationIsCached()) {
            $config = $this->app['config'];
            $defaults = require __DIR__.'/../config/unknown017-messages.php';
            $config->set('unknown017-messages', $this->merge($defaults, $config->get('unknown017-messages', [])));
        }

        $this->app->bind(UserDirectory::class, fn ($app) => $app->make(config('unknown017-messages.directory')));
        $this->app->scoped(BodyCipher::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'unknown017-messages');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'unknown017-messages');

        if (config('unknown017-messages.enabled')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/messages.php');

            if (config('unknown017-messages.realtime.enabled')) {
                Realtime::register();
            }
        }

        if ($this->app->runningInConsole()) {
            $this->commands([ReencryptBodies::class]);
            $this->publishes([
                __DIR__.'/../config/unknown017-messages.php' => config_path('unknown017-messages.php'),
            ], 'unknown017-messages-config');
            $this->publishes([
                __DIR__.'/../resources/assets' => public_path(config('unknown017-messages.widget.asset_path')),
            ], 'unknown017-messages-assets');
            $this->publishes([
                __DIR__.'/../resources/lang' => $this->app->langPath('vendor/unknown017-messages'),
            ], 'unknown017-messages-lang');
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
