<?php

namespace App\Console\Commands;

use App\Enums\AdminActionType;
use App\Households\Transition;
use App\Models\AdminAction;
use App\Models\Household;
use App\Models\User;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;

class CreateAdmin extends Command
{
    protected $signature = 'app:create-admin
        {username : Identifier used to sign in}
        {name : Displayed name}
        {--household= : Household of this administrator, created if needed (the administration page never lets administrators set their own)}';

    protected $description = 'Create an administrator (there is no public registration)';

    public function handle(): int
    {
        $input = [
            'username' => Str::lower((string) $this->argument('username')),
            'name' => (string) $this->argument('name'),
            'password' => password('Mot de passe (12 caractères au moins)', required: true),
        ];
        $householdName = trim((string) $this->option('household'));

        $validator = Validator::make([...$input, 'household' => $householdName], [
            'username' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', Password::default()],
            'household' => ['nullable', 'string', 'max:255', Household::NAME_WITHOUT_JOURNAL_MARKS],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        // Written to the journal like any administrative action; its author is the command line.
        try {
            $user = DB::transaction(function () use ($input, $householdName) {
                $household = $householdName === '' ? null : Household::query()->firstOrCreate(['name' => $householdName]);

                $user = new User($input);
                $user->is_admin = true;
                $user->household_id = $household?->id;
                $user->save();

                AdminAction::record(AdminActionType::UserCreated, $user, $household === null ? 'administrateur' : "administrateur ; foyer « {$household->name} »");
                if ($household !== null) {
                    AdminAction::recordNewHouseholdMember($household, $user);
                    Transition::arrived($household, $user);
                }

                return $user;
            });
        } catch (DomainException $refusal) {
            // A household its last member left takes back that person alone: nobody is created, nothing is written.
            $this->error($refusal->getMessage());

            return self::FAILURE;
        }
        $this->info("Administrateur « {$user->username} » créé.");

        return self::SUCCESS;
    }
}
