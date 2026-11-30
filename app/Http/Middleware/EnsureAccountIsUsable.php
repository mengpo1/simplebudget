<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every web request of a signed-in user.
 *  - A user disabled by an administrator is signed out at once, whatever session they still hold.
 *  - A user whose password was set by an administrator must choose their own before anything else.
 */
class EnsureAccountIsUsable
{
    private const ALLOWED_WHILE_PASSWORD_CHANGE_IS_REQUIRED = ['profile.security', 'user-password.update', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if ($user->isDisabled()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['username' => __('auth.failed')]);
        }

        if ($user->password_change_required && ! $request->routeIs(...self::ALLOWED_WHILE_PASSWORD_CHANGE_IS_REQUIRED)) {
            return redirect()->route('profile.security')
                ->with('status', 'Choisissez votre propre mot de passe avant de continuer.');
        }

        return $next($request);
    }
}
