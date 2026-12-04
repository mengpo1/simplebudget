<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Component;
use Livewire\Livewire;
use ReflectionNamedType;
use ReflectionProperty;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Managing users and households. This ability is about administration only:
        // no financial rule ever checks it (see App\Models\Scopes\VisibleToCurrentUser).
        Gate::define('admin', fn (User $user) => $user->is_admin);

        Password::defaults(fn () => Password::min(12));

        // A forged request may send nothing for a property of a screen that always holds a value, or an
        // empty text for a list. Livewire then leaves the property without any value and the screen fails
        // when it reads it (error 500). One listener for every screen: such a request is "not found".
        Livewire::listen('update', function (Component $component, string $path, mixed $value): void {
            if (($value !== null && $value !== '') || str_contains($path, '.') || ! property_exists($component, $path)) {
                return;
            }
            $type = (new ReflectionProperty($component, $path))->getType();
            abort_if($type instanceof ReflectionNamedType && ! $type->allowsNull() && ($value === null || $type->getName() === 'array'), 404);
        });
    }
}
