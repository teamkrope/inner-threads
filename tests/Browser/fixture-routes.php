<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;

Route::prefix('_inner-threads-smoke')->group(function (): void {
    $guardFixture = static function (Request $request): void {
        abort_unless(app()->isLocal() && in_array($request->ip(), ['127.0.0.1', '::1'], true), 404);
    };

    Route::get('login', function (Request $request) use ($guardFixture): string {
        $guardFixture($request);

        return Blade::render(<<<'BLADE'
            <!doctype html>
            <html lang="en">
              <head><title>Inner Threads smoke test sign-in</title></head>
              <body>
                <form action="/_inner-threads-smoke/login" method="post">
                  @csrf
                  <label>Email <input name="email" type="email" required></label>
                  <label>Password <input name="password" type="password" required></label>
                  <button type="submit">Sign in</button>
                </form>
              </body>
            </html>
        BLADE);
    })->name('login');

    Route::post('login', function (Request $request) use ($guardFixture) {
        $guardFixture($request);
        $credentials = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        abort_unless(Auth::attempt($credentials), 401);
        $request->session()->regenerate();

        return redirect('/_inner-threads-smoke/widget');
    });

    Route::get('widget', function (Request $request) use ($guardFixture): string {
        $guardFixture($request);
        $mode = $request->query('mode') === 'inline' ? 'inline' : 'floating';
        $customLauncher = $mode === 'floating' && $request->query('launcher') === 'custom';

        return Blade::render(<<<'BLADE'
            <!doctype html>
            <html lang="en">
              <head>
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <meta name="csrf-token" content="{{ csrf_token() }}">
                <title>Inner Threads smoke test</title>
              </head>
              <body style="background: #edeee8; color: #203930; font: 15px system-ui; margin: 0">
                <main style="max-width: 960px; margin: 35px auto; padding: 0 18px">
                    <h1>Inner Threads sandbox</h1>
                    <p>{{ auth()->user()->name }}</p>
                    @if ($customLauncher)
                        <button type="button" id="nav-messages" data-inner-threads-trigger="staff-chat">
                            Messages <span data-inner-threads-unread hidden></span>
                        </button>
                    @endif
                    <x-inner-threads::widget id="staff-chat" :mode="$mode" :show-launcher="! $customLauncher" />
                </main>
              </body>
            </html>
        BLADE, ['mode' => $mode, 'customLauncher' => $customLauncher]);
    })->middleware('auth');
});
