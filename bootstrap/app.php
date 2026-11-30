<?php

use App\Http\Middleware\EnsureAccountIsUsable;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Session\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // On every web route, including those registered by Fortify and Livewire.
        // AuthenticateSession signs out every other session of a user whose password has changed.
        $middleware->web(append: [AuthenticateSession::class, EnsureAccountIsUsable::class]);

        // The application is meant to sit behind a reverse proxy on the same host or private network:
        // trust its forwarded scheme and client address (HTTPS links, per-address sign-in throttling).
        $middleware->trustProxies(at: ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
