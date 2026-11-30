<?php

namespace App\Providers;

use App\Actions\Fortify\UpdateUserPassword;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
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
    }
}
