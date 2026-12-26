<?php

use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetLocale;
use App\Support\Permissions;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [EnsureActiveUser::class, SetLocale::class, HandleInertiaRequests::class]);
        $middleware->validateCsrfTokens(except: ['webhooks/whatsapp']);
        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'active' => EnsureActiveUser::class,
            'permission' => EnsurePermission::class,
        ]);
        $middleware->redirectUsersTo(fn (Request $request) => $request->user()?->hasPermission(Permissions::Dashboard)
            ? route('dashboard') : route('profile.edit'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['access_token', 'app_secret', 'verify_token']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
