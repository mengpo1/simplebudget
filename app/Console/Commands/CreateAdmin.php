<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;

class CreateAdmin extends Command
{
    protected $signature = 'app:create-admin {username : Identifier used to sign in} {name : Displayed name}';

    protected $description = 'Create an administrator (there is no public registration)';

    public function handle(): int
    {
        $input = [
            'username' => Str::lower((string) $this->argument('username')),
            'name' => (string) $this->argument('name'),
            'password' => password('Mot de passe (12 caractères au moins)', required: true),
        ];

        $validator = Validator::make($input, [
            'username' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', Password::default()],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $user = new User($input);
        $user->is_admin = true;
        $user->save();
        $this->info("Administrateur « {$user->username} » créé.");

        return self::SUCCESS;
    }
}
