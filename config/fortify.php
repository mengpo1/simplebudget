<?php

use Laravel\Fortify\Features;

/*
 * Authentication (DF-034): identifier + password, optional TOTP two-factor authentication.
 * There is no public registration, no e-mail and no self-service password reset:
 * users are created and helped by an administrator (DF-025).
 */
return [

    'guard' => 'web',
    'passwords' => 'users',

    // Users sign in with their identifier, stored in lower case.
    'username' => 'username',
    'email' => 'email',
    'lowercase_usernames' => true,

    'home' => '/',
    'prefix' => '',
    'domain' => null,
    'middleware' => ['web'],

    // Named rate limiters, defined in App\Providers\FortifyServiceProvider.
    'limiters' => [
        'login' => 'login',
        'two-factor' => 'two-factor',
    ],

    'views' => true,

    'features' => [
        Features::updatePasswords(),
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]),
    ],

];
