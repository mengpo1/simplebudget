<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every web request.
 *  - A user disabled by an administrator is signed out at once, whatever session they still hold.
 *  - A user whose password was set by an administrator must choose their own before anything else.
 *  - A sign-in that waits for its second factor ends if the accesses of its account were revoked, or its
 *    password or its second factor changed, since the password was given.
 */
class EnsureAccountIsUsable
{
    private const ALLOWED_WHILE_PASSWORD_CHANGE_IS_REQUIRED = ['profile.security', 'user-password.update', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            $this->endOutdatedSignIn($request);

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

    /**
     * Between the password and the code of the second factor, the session belongs to no one yet: disabling the
     * account, enabling it again or setting its password cannot find it (User::revokeAccess()). It keeps the
     * generation of accesses, the password and the second factor it was granted for (FortifyServiceProvider,
     * User::signInStamp()) and is forgotten here when the account has left them: the person gives the password
     * again.
     */
    private function endOutdatedSignIn(Request $request): void
    {
        if (! $request->hasSession() || ! $request->session()->has('login.id')) {
            return;
        }

        $account = User::query()->find($request->session()->get('login.id'));

        if ($account?->signInStamp() !== $request->session()->get('login.account')) {
            $request->session()->forget(['login.id', 'login.remember', 'login.account']);
        }
    }
}
