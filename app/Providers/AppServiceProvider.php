<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Managing users and households. This ability is about administration only:
        // no financial rule ever checks it (see App\Models\Scopes\VisibleToCurrentUser).
        Gate::define('admin', fn (User $user) => $user->is_admin);

        Password::defaults(fn () => Password::min(12));
    }
}
