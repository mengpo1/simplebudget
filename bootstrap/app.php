<?php

use App\Http\Middleware\EnsureAccountIsUsable;
use App\Http\Middleware\SetSecurityHeaders;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Log;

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

        // On every answer, whatever the route — a page that does not exist and an error included. First of
        // all: what another global middleware refuses (a request too large, the maintenance mode) passes here too.
        $middleware->prepend(SetSecurityHeaders::class);

        // No reverse proxy is trusted here: the framework reads the declared ones from config/trustedproxy.php
        // (TRUSTED_PROXIES), and without any it ignores every X-Forwarded-* header.
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A database error is logged without the values of its query, nor the message of the
        // database, which quotes them: they may be bank labels and amounts, and those never go
        // to a technical log. This holds when the error comes wrapped in another one (a view, a job).
        $exceptions->report(function (Throwable $failure): ?bool {
            for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof QueryException) {
                    Log::error('Database error', [
                        'sqlstate' => $cause->getCode(), 'connection' => $cause->getConnectionName(), 'sql' => $cause->getSql(),
                        'reported_as' => $failure::class,
                    ]);

                    return false;   // nothing else is logged for this error
                }
            }

            return null;
        });

        // A second factor that the key of this installation cannot read — APP_KEY changed, or a backup restored
        // under another key — is said to the person in plain words rather than as a server error. The error
        // itself still goes to the log, where the administrator of the server finds it.
        $exceptions->render(function (DecryptException $unreadable, Request $request) {
            if (! $request->routeIs('two-factor.login.store')) {
                return null;
            }

            return redirect()->route('login')->withErrors([
                'username' => 'La double authentification de ce compte est illisible sur cette installation. Adressez-vous à un administrateur : il peut la retirer, et vous pourrez la réactiver.',
            ]);
        });
    })->create();
