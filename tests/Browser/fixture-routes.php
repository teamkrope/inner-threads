<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;

Route::prefix('_messages-smoke')->group(function (): void {
    $guardFixture = static function (Request $request): void {
        abort_unless(app()->isLocal() && in_array($request->ip(), ['127.0.0.1', '::1'], true), 404);
    };

    Route::get('login', function (Request $request) use ($guardFixture): string {
        $guardFixture($request);

        return Blade::render(<<<'BLADE'
            <!doctype html>
            <html lang="en">
              <head><title>Messages smoke test sign-in</title></head>
              <body>
                <form action="/_messages-smoke/login" method="post">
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

        return redirect('/_messages-smoke/widget');
    });

    Route::get('widget', function (Request $request) use ($guardFixture): string {
        $guardFixture($request);
        $mode = $request->query('mode') === 'inline' ? 'inline' : 'floating';

        return Blade::render(<<<'BLADE'
            <!doctype html>
            <html lang="en">
              <head>
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <meta name="csrf-token" content="{{ csrf_token() }}">
                <title>Unknown017 Messages smoke test</title>
              </head>
              <body style="background: #edeee8; color: #203930; font: 15px system-ui; margin: 0">
                <main style="max-width: 960px; margin: 35px auto; padding: 0 18px">
                    <h1>Messages sandbox</h1>
                    <p>{{ auth()->user()->name }}</p>
                    <x-unknown017-messages::widget :mode="$mode" />
                </main>
              </body>
            </html>
        BLADE, ['mode' => $mode]);
    })->middleware('auth');
});
