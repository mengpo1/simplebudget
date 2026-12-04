<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every request the application answers — pages, Livewire updates, downloads, refusals and errors.
 * A second barrier, should a page ever show something it did not escape: the browser runs no script but the
 * files of the application itself and evaluates no text as code (Livewire's own script is the one built for
 * that, config/livewire.php), loads nothing from elsewhere, sends forms nowhere else and never shows the
 * application inside another site.
 *
 * Styles stay allowed inline: Livewire adds a style element of its own, and the bars of the analyses are
 * widths written in attributes. Strict-Transport-Security is left to the HTTPS reverse proxy: the
 * application is also served over plain HTTP on its own machine.
 */
class SetSecurityHeaders
{
    public const CONTENT_SECURITY_POLICY = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
        ."img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Content-Security-Policy', self::CONTENT_SECURITY_POLICY);

        return $response;
    }
}
