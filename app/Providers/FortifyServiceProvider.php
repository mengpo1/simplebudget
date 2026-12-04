<?php

namespace App\Providers;

use App\Actions\Fortify\UpdateUserPassword;
use App\Models\User;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        Fortify::loginView(fn () => view('auth.login'));
        Fortify::twoFactorChallengeView(fn () => view('auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));

        // A disabled user is refused exactly like a wrong password. Every failed attempt lasts one
        // second, well above the cost of a password check, so response times do not reveal which
        // identifiers exist.
        Fortify::authenticateUsing(fn (Request $request) => (new Timebox)->call(function (Timebox $timebox) use ($request) {
            [$username, $password] = [$request->input('username'), $request->input('password')];
            $user = is_string($username) && is_string($password)
                ? User::query()->where('username', Str::lower($username))->first()
                : null;

            if ($user !== null && ! $user->isDisabled() && Hash::check($password, $user->password)) {
                $timebox->returnEarly();

                return $user;
            }

            return null;
        }, microseconds: 1_000_000));

        // Five attempts per minute for an identifier from an address, and for a pending two-factor login.
        RateLimiter::for('login', function (Request $request) {
            $identifier = $request->input(Fortify::username());
            $throttleKey = Str::transliterate(Str::lower(is_string($identifier) ? $identifier : '').'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by($request->session()->get('login.id')));

        // When the code of the second factor is asked:
        //  - "Rester connecté" does not exist for such an account: the choice made on the sign-in form is dropped,
        //    so no cookie follows it (User::getRememberToken() refuses such a token anyway);
        //  - the sign-in keeps the state of the account it was granted for, and ends if the account changes
        //    before the code is given (EnsureAccountIsUsable).
        Event::listen(TwoFactorAuthenticationChallenged::class, function (TwoFactorAuthenticationChallenged $event) {
            Session::forget('login.remember');
            Session::put('login.account', $event->user instanceof User ? $event->user->signInStamp() : null);
        });

        // After a sign-out no browser holds the token any more (the framework has just replaced it): none is kept,
        // so that the next "Rester connecté" starts thirty days of its own instead of ending those of a token
        // dated at the sign-out.
        Event::listen(Logout::class, function (Logout $event) {
            if ($event->user instanceof User) {
                $event->user->forgetRememberToken();
            }
        });

        // A second factor now protects the account: what was granted without it ends — the token of "Rester
        // connecté" and every session but the one that has just confirmed the code.
        Event::listen(TwoFactorAuthenticationConfirmed::class, function (TwoFactorAuthenticationConfirmed $event) {
            if ($event->user instanceof User) {
                $event->user->revokeAccess(exceptSession: Session::getId());
            }
        });
    }
}
