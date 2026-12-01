<?php

namespace Tests\Feature\Admin;

use App\Enums\AdminActionType;
use App\Livewire\Admin\Users;
use App\Models\AdminAction;
use App\Models\Household;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Journal of the sensitive administrative actions and in-application alert (docs/SECURITY.md §1 bis):
 * every such action leaves a line that the person concerned can read and that nobody can remove.
 */
class AdminJournalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['username' => 'admin', 'name' => 'Camille Durand']);
        $this->alice = User::factory()->create(['username' => 'alice']);
    }

    private function administration(): Testable
    {
        return Livewire::actingAs($this->admin)->test(Users::class);
    }

    /**
     * The journal as plain rows: [actor, subject, action, details], oldest first.
     *
     * @return list<array{string|null, string, string, string|null}>
     */
    private function journal(): array
    {
        $usernames = User::query()->pluck('username', 'id');

        return AdminAction::query()->orderBy('id')->get()
            ->map(fn (AdminAction $line) => [$usernames[$line->actor_id] ?? null, $usernames[$line->subject_id], $line->action->value, $line->details])
            ->all();
    }

    public function test_every_sensitive_action_is_recorded_with_its_author_and_the_person_concerned(): void
    {
        $this->alice->forceFill(['two_factor_secret' => encrypt('SECRETSECRETSECR'), 'two_factor_confirmed_at' => now()])->save();
        $household = Household::factory()->create(['name' => 'Foyer Martin']);
        $other = Household::factory()->create(['name' => 'Foyer Durand']);
        $start = now()->subSecond();

        $component = $this->administration();
        $component->call('resetPassword', $this->alice->id);
        $component->call('resetTwoFactor', $this->alice->id);
        $component->call('assignHousehold', $this->alice->id, (string) $household->id);
        $component->call('assignHousehold', $this->alice->id, (string) $other->id);
        $component->call('assignHousehold', $this->alice->id, '');
        $component->call('toggleAdmin', $this->alice->id);
        $component->call('toggleAdmin', $this->alice->id);
        $component->call('disable', $this->alice->id);
        $component->call('enable', $this->alice->id)->assertHasNoErrors();

        $this->assertSame([
            ['admin', 'alice', 'password_reset', null],
            ['admin', 'alice', 'two_factor_removed', null],
            ['admin', 'alice', 'household_changed', 'aucun foyer → « Foyer Martin »'],
            ['admin', 'alice', 'household_changed', '« Foyer Martin » → « Foyer Durand »'],
            ['admin', 'alice', 'household_changed', '« Foyer Durand » → aucun foyer'],
            ['admin', 'alice', 'admin_granted', null],
            ['admin', 'alice', 'admin_revoked', null],
            ['admin', 'alice', 'user_disabled', null],
            ['admin', 'alice', 'user_enabled', null],
        ], $this->journal());
        $this->assertSame(9, AdminAction::query()->whereBetween('created_at', [$start, now()->addSecond()])->count(), 'Each line is dated.');
    }

    public function test_creating_a_user_is_recorded_too(): void
    {
        $household = Household::factory()->create(['name' => 'Foyer Martin']);

        $this->administration()->set('name', 'Bob Martin')->set('username', 'bob')->call('createUser')->assertHasNoErrors();
        $this->administration()->set('name', 'Dana Martin')->set('username', 'dana')->set('isAdmin', true)->set('householdId', $household->id)
            ->call('createUser')->assertHasNoErrors();

        $this->assertSame([
            ['admin', 'bob', 'user_created', null],
            ['admin', 'dana', 'user_created', 'administrateur ; foyer « Foyer Martin »'],
        ], $this->journal());
    }

    public function test_the_journal_holds_no_secret(): void
    {
        $this->alice->forceFill([
            'two_factor_secret' => encrypt('SECRETSECRETSECR'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-one'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $component = $this->administration()->call('resetPassword', $this->alice->id);
        $temporaryPassword = $component->get('temporaryPassword');
        $component->call('resetTwoFactor', $this->alice->id);

        $this->assertSame(16, strlen($temporaryPassword));
        $stored = json_encode(DB::table('admin_actions')->get());
        foreach ([$temporaryPassword, $this->alice->refresh()->password, 'SECRETSECRETSECR', 'recovery-code-one'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        // Nothing but who, whom, what and when, plus the date the person concerned was first shown
        // the line; these two actions need no further detail.
        $this->assertSame(
            ['id', 'actor_id', 'subject_id', 'action', 'details', 'created_at', 'first_shown_at'],
            array_keys((array) DB::table('admin_actions')->first()),
        );
        $this->assertSame(2, DB::table('admin_actions')->whereNull('details')->count());
    }

    public function test_the_person_concerned_is_alerted_and_can_read_the_journal(): void
    {
        $today = now();
        $this->administration()->call('resetPassword', $this->alice->id);
        $this->alice->refresh();

        // The temporary password must be replaced first: that page shows the journal.
        $this->actingAs($this->alice)->get('/')->assertRedirect('/profil/securite');
        $this->get('/profil/securite')
            ->assertOk()
            ->assertSee('Mot de passe réinitialisé, sessions fermées')
            ->assertSee('Camille Durand (admin)');

        // Once that is done, the home page announces the action; nothing dismisses it.
        $this->alice->forceFill(['password_change_required' => false])->save();
        $this->get('/')
            ->assertOk()
            ->assertSee('Actions récentes de l\'administration vous concernant', false)
            ->assertSee('Mot de passe réinitialisé, sessions fermées')
            ->assertSee('Camille Durand (admin)');

        // It stays for 30 days after that first display, then goes away; the journal stays.
        $this->travelTo($today->copy()->addDays(29));
        $this->actingAs($this->alice)->get('/')->assertSee('Mot de passe réinitialisé, sessions fermées');
        $this->travelTo($today->copy()->addDays(31));
        $this->actingAs($this->alice)->get('/')->assertOk()->assertDontSee('sessions fermées');
        $this->get('/profil/securite')->assertSee('Mot de passe réinitialisé, sessions fermées');
    }

    public function test_an_alert_does_not_expire_before_the_person_has_seen_it(): void
    {
        $household = Household::factory()->create(['name' => 'Foyer Martin']);
        $this->alice->forceFill(['household_id' => $household->id])->save();
        $today = now();
        $this->administration()->set('name', 'Inconnu')->set('username', 'puppet')->set('householdId', $household->id)->call('createUser');

        // Alice does not sign in for 45 days. Reading her journal meanwhile would not start the delay:
        // only the alert itself, on the home page, does.
        $this->travelTo($today->copy()->addDays(45));
        $this->actingAs($this->alice)->get('/profil/securite')->assertSee('puppet a rejoint le foyer « Foyer Martin »');
        $this->assertNull(AdminAction::query()->where('subject_id', $this->alice->id)->sole()->first_shown_at);
        $this->get('/')->assertSee('administration vous concernant')->assertSee('puppet a rejoint le foyer « Foyer Martin »');

        // From that first display: still there 29 days later, gone after 31.
        $this->travelTo($today->copy()->addDays(45 + 29));
        $this->actingAs($this->alice)->get('/')->assertSee('puppet a rejoint le foyer « Foyer Martin »');
        $this->travelTo($today->copy()->addDays(45 + 31));
        $this->actingAs($this->alice)->get('/')->assertOk()->assertDontSee('puppet');

        // The person just created has an alert of their own, still waiting for their first visit.
        $puppet = User::query()->where('username', 'puppet')->sole();
        $puppet->forceFill(['password_change_required' => false])->save();
        session()->flush();   // another person, another device
        $this->actingAs($puppet)->get('/')->assertOk()->assertSee('Compte utilisateur créé');
    }

    public function test_nobody_reads_the_lines_of_someone_else(): void
    {
        $bob = User::factory()->create(['username' => 'bob']);
        $carol = User::factory()->create(['username' => 'carol']);
        $otherAdmin = User::factory()->admin()->create(['username' => 'second']);
        $this->administration()->call('resetPassword', $this->alice->id);
        $this->administration()->call('toggleAdmin', $this->alice->id);
        $this->administration()->call('disable', $bob->id);
        $this->administration()->call('enable', $bob->id);
        $this->alice->refresh()->forceFill(['is_admin' => false, 'password_change_required' => false])->save();
        $signedInAs = function (User $user) {
            session()->flush();   // each person on their own device

            return $this->actingAs($user);
        };

        // Alice and Bob each read their own lines, in the journal and in the alert, and not the other's.
        foreach (['/profil/securite', '/'] as $page) {
            $signedInAs($this->alice)->get($page)->assertOk()
                ->assertSee('Mot de passe réinitialisé')->assertSee('Rôle administrateur accordé')
                ->assertDontSee('Compte désactivé')->assertDontSee('Compte réactivé');
            $signedInAs($bob)->get($page)->assertOk()
                ->assertSee('Compte désactivé')->assertSee('Compte réactivé')
                ->assertDontSee('Mot de passe réinitialisé')->assertDontSee('Rôle administrateur accordé')->assertDontSee('alice');
        }

        // Carol is not concerned: neither alert nor journal line, and no access to the administration.
        $signedInAs($carol)->get('/')->assertOk()->assertDontSee('administration vous concernant')->assertDontSee('sessions fermées');
        $this->get('/profil/securite')->assertOk()->assertSee('Aucune action enregistrée')->assertDontSee('sessions fermées')->assertDontSee('Compte réactivé');
        $this->get('/administration/utilisateurs')->assertForbidden();
        $this->assertSame(0, $carol->adminActions()->count());
        $this->assertSame(0, AdminAction::alertsFor($carol)->count());

        // Nor are administrators, be they the author of the lines or not: no page lists them.
        foreach ([$this->admin, $otherAdmin] as $administrator) {
            $signedInAs($administrator)->get('/administration/utilisateurs')
                ->assertOk()
                ->assertDontSee('sessions fermées')
                ->assertDontSee('Rôle administrateur accordé')
                ->assertDontSee('Compte réactivé');
            $this->get('/')->assertDontSee('administration vous concernant');
            $this->get('/profil/securite')->assertSee('Aucune action enregistrée')->assertDontSee('sessions fermées');
        }
    }

    public function test_a_household_name_cannot_blur_a_line_of_the_journal(): void
    {
        // Names are quoted between « » and separated by → in the journal.
        foreach (['aucun foyer » (annulé) → « Foyer Martin', 'Foyer « Martin', 'A → B'] as $name) {
            $this->administration()->set('householdName', $name)->call('createHousehold')->assertHasErrors('householdName');
            $this->artisan('app:create-admin', ['username' => 'root', 'name' => 'Sam', '--household' => $name])
                ->expectsQuestion('Mot de passe (12 caractères au moins)', 'a long enough passphrase')
                ->assertFailed();
        }

        $this->assertSame(0, Household::query()->count());
        $this->assertSame(0, User::query()->where('username', 'root')->count());
    }

    public function test_an_administrator_cannot_set_their_own_household(): void
    {
        $household = Household::factory()->create();
        $secondAdmin = User::factory()->admin()->create(['username' => 'second']);

        // The page offers the choice for the others only, and the action itself refuses.
        $this->administration()
            ->assertSeeHtml('aria-label="Foyer de second"')
            ->assertDontSeeHtml('aria-label="Foyer de admin"')
            ->call('assignHousehold', $this->admin->id, (string) $household->id)->assertHasErrors('users');
        $this->assertNull($this->admin->refresh()->household_id);
        $this->assertSame([], $this->journal(), 'A refused action leaves no line.');

        // Nor leave it. Another administrator can do both, and it is recorded under their name.
        Livewire::actingAs($secondAdmin)->test(Users::class)->call('assignHousehold', $this->admin->id, (string) $household->id)->assertHasNoErrors();
        $this->assertSame($household->id, $this->admin->refresh()->household_id);
        $this->administration()->call('assignHousehold', $this->admin->id, '')->assertHasErrors('users');
        $this->assertSame($household->id, $this->admin->refresh()->household_id);
        $this->assertSame([['second', 'admin', 'household_changed', "aucun foyer → « {$household->name} »"]], $this->journal());
    }

    public function test_the_members_of_a_household_are_told_when_someone_joins_it(): void
    {
        $household = Household::factory()->create(['name' => 'Foyer Martin']);
        $this->alice->forceFill(['household_id' => $household->id])->save();
        $bob = User::factory()->create(['username' => 'bob']);

        // An existing user is moved in, and a new one is created in it: both widen who sees the joint accounts.
        $this->administration()->call('assignHousehold', $bob->id, (string) $household->id);
        $this->administration()->set('name', 'Eve')->set('username', 'eve')->set('householdId', $household->id)->call('createUser');

        $this->assertSame([
            ['admin', 'bob', 'household_changed', 'aucun foyer → « Foyer Martin »'],
            ['admin', 'alice', 'household_member_added', 'bob a rejoint le foyer « Foyer Martin »'],
            ['admin', 'eve', 'user_created', 'foyer « Foyer Martin »'],
            ['admin', 'alice', 'household_member_added', 'eve a rejoint le foyer « Foyer Martin »'],
            ['admin', 'bob', 'household_member_added', 'eve a rejoint le foyer « Foyer Martin »'],
        ], $this->journal());

        $this->actingAs($this->alice)->get('/')
            ->assertSee('Nouveau membre dans le foyer')
            ->assertSee('eve a rejoint le foyer « Foyer Martin »');
    }

    public function test_an_action_without_effect_or_refused_leaves_no_line(): void
    {
        $household = Household::factory()->create();
        $this->alice->forceFill(['household_id' => $household->id])->save();

        $component = $this->administration();
        $component->call('enable', $this->alice->id);                                        // not disabled
        $component->call('resetTwoFactor', $this->alice->id);                                // no second factor
        $component->call('assignHousehold', $this->alice->id, (string) $household->id);     // same household
        $component->call('toggleAdmin', $this->admin->id)->assertHasErrors('users');         // last administrator
        $component->call('disable', $this->admin->id)->assertHasErrors('users');             // own account

        $this->assertSame([], $this->journal());
    }

    public function test_the_journal_cannot_be_altered_or_emptied(): void
    {
        $this->administration()->call('resetPassword', $this->alice->id);
        $line = AdminAction::query()->sole();

        $attempts = [
            'model deletion' => fn () => $line->delete(),
            'model update' => fn () => $line->forceFill(['details' => 'rewritten'])->save(),
            'bulk deletion' => fn () => DB::table('admin_actions')->delete(),
            'bulk update' => fn () => DB::table('admin_actions')->update(['subject_id' => $this->admin->id]),
            'truncation' => fn () => DB::table('admin_actions')->truncate(),
            // The one write allowed is the date of the first display: once, alone, and after the action.
            'display date before the action' => fn () => DB::table('admin_actions')->update(['first_shown_at' => now()->subYear()]),
            'line inserted as already shown' => fn () => DB::table('admin_actions')->insert([
                'actor_id' => $this->admin->id, 'subject_id' => $this->alice->id, 'action' => 'password_reset', 'created_at' => now(), 'first_shown_at' => now(),
            ]),
            'display date set twice' => function () {
                DB::table('admin_actions')->update(['first_shown_at' => now()]);
                DB::table('admin_actions')->update(['first_shown_at' => now()->subYear()]);
            },
            'display date moved later' => function () {
                DB::table('admin_actions')->update(['first_shown_at' => now()]);
                DB::table('admin_actions')->update(['first_shown_at' => now()->addDay()]);
            },
            'display date erased' => function () {
                DB::table('admin_actions')->update(['first_shown_at' => now()]);
                DB::table('admin_actions')->update(['first_shown_at' => null]);
            },
            // Removing the user would remove nothing either: the line holds them.
            'deletion of the person concerned' => fn () => DB::table('users')->where('id', $this->alice->id)->delete(),
        ];
        $otherValues = ['actor_id' => $this->alice->id, 'subject_id' => $this->admin->id, 'action' => 'user_enabled', 'details' => 'rewritten', 'created_at' => now()->subYear()];
        foreach ($otherValues as $column => $value) {
            $attempts["display date with another {$column}"] = fn () => DB::table('admin_actions')->update(['first_shown_at' => now(), $column => $value]);
        }
        foreach ($attempts as $case => $attempt) {
            try {
                DB::transaction($attempt);   // a savepoint, so that the refusal does not end the test transaction
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // The database refuses these queries, so no action of the application could run them either.
        $this->assertSame([['admin', 'alice', 'password_reset', null]], $this->journal());
        $this->assertNull(DB::table('admin_actions')->value('first_shown_at'), 'Each refused attempt was undone entirely.');
    }

    public function test_resetting_a_password_ends_the_sessions_the_user_had_open(): void
    {
        DB::table('sessions')->insert(['id' => 'session-of-alice', 'user_id' => $this->alice->id, 'payload' => '', 'last_activity' => time()]);
        $this->actingAs($this->alice)->get('/')->assertOk();   // Alice's device holds a session
        $deviceOfAlice = session()->all();

        session()->flush();                                    // the administrator works from another device
        $this->administration()->call('resetPassword', $this->alice->id)->assertHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['user_id' => $this->alice->id]);
        session()->flush();
        session()->put($deviceOfAlice);
        $this->actingAs($this->alice->refresh())->get('/')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame([['admin', 'alice', 'password_reset', null]], $this->journal());
    }

    public function test_the_command_line_is_recorded_as_such(): void
    {
        $household = Household::factory()->create(['name' => 'Foyer Martin']);
        $this->alice->forceFill(['household_id' => $household->id])->save();

        $this->artisan('app:create-admin', ['username' => 'root', 'name' => 'Sam', '--household' => 'Foyer Martin'])
            ->expectsQuestion('Mot de passe (12 caractères au moins)', 'a long enough passphrase')
            ->assertSuccessful();

        $root = User::query()->where('username', 'root')->sole();
        $this->assertSame($household->id, $root->household_id);
        $this->assertSame([
            [null, 'root', 'user_created', 'administrateur ; foyer « Foyer Martin »'],
            [null, 'alice', 'household_member_added', 'root a rejoint le foyer « Foyer Martin »'],
        ], $this->journal());
        $this->actingAs($this->alice)->get('/profil/securite')->assertSee('ligne de commande du serveur')->assertDontSee(', administrateur');

        // A person cannot pass for the command line: their identifier and their role always follow their name.
        $impostor = User::factory()->admin()->create(['username' => 'srv', 'name' => 'ligne de commande du serveur']);
        Livewire::actingAs($impostor)->test(Users::class)->call('toggleAdmin', $this->alice->id);
        $this->actingAs($this->alice->refresh())->get('/profil/securite')->assertSee('ligne de commande du serveur (srv), administrateur');

        // Without the option nothing changes for households; with a new name the household is created.
        $this->artisan('app:create-admin', ['username' => 'solo', 'name' => 'Solo'])
            ->expectsQuestion('Mot de passe (12 caractères au moins)', 'a long enough passphrase')->assertSuccessful();
        $this->artisan('app:create-admin', ['username' => 'new', 'name' => 'New', '--household' => 'Foyer Nouveau'])
            ->expectsQuestion('Mot de passe (12 caractères au moins)', 'a long enough passphrase')->assertSuccessful();
        $this->assertNull(User::query()->where('username', 'solo')->sole()->household_id);
        $this->assertSame('Foyer Nouveau', User::query()->where('username', 'new')->sole()->household->name);
        $this->assertSame(2, Household::query()->count());
        $this->assertSame(AdminActionType::UserCreated, AdminAction::query()->latest('id')->firstOrFail()->action);
    }
}
