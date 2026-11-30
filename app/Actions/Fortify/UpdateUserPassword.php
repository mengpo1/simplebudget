<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    /**
     * Validates and updates the user's password. Choosing one's own password also lifts the
     * obligation set when an administrator created the account or reset its password.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            // "bail": a value that is not a string never reaches the rules that expect one.
            'current_password' => ['bail', 'required', 'string', 'current_password:web'],
            'password' => ['bail', 'required', 'string', Password::default(), 'confirmed', 'different:current_password'],
        ])->validateWithBag('updatePassword');

        $user->forceFill([
            'password' => $input['password'],
            'password_change_required' => false,
        ])->save();
    }
}
