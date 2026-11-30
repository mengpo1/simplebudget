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
        return AdminAction::query()->with(['actor', 'subject'])->orderBy('id')->get()
            ->map(fn (AdminAction $line) => [$line->actor?->username, $line->subject->username, $line->action->value, $line->details])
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
        // Nothing but who, whom, what and when; these two actions need no further detail.
        $this->assertSame(
            ['id', 'actor_id', 'subject_id', 'action', 'details', 'created_at'],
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

        // Once that is done, the home page announces the action for 30 days; nothing dismisses it.
        $this->alice->forceFill(['password_change_required' => false])->save();
        $this->get('/')
            ->assertOk()
            ->assertSee('Actions récentes de l\'administration vous concernant', false)
            ->assertSee('Mot de passe réinitialisé, sessions fermées')
            ->assertSee('Camille Durand (admin)');

        $this->travelTo($today->copy()->addDays(29));
        $this->actingAs($this->alice)->get('/')->assertSee('Mot de passe réinitialisé, sessions fermées');

        // Later the alert goes away; the journal stays.
        $this->travelTo($today->copy()->addDays(31));
        $this->actingAs($this->alice)->get('/')->assertOk()->assertDontSee('Mot de passe réinitialisé');
        $this->get('/profil/securite')->assertSee('Mot de passe réinitialisé, sessions fermées');
    }

    public function test_nobody_else_reads_these_lines_except_administrators(): void
    {
        $bob = User::factory()->create(['username' => 'bob']);
        $this->administration()->call('resetPassword', $this->alice->id);
        $this->administration()->call('toggleAdmin', $this->alice->id);
        $this->alice->forceFill(['is_admin' => false, 'password_change_required' => false])->save();

        // Bob is not concerned: neither alert nor journal line, and no access to the administration.
        $this->actingAs($bob)->get('/')->assertOk()->assertDontSee('administration vous concernant')->assertDontSee('Mot de passe réinitialisé');
        $this->get('/profil/securite')
            ->assertOk()
            ->assertSee('Aucune action enregistrée')
            ->assertDontSee('Mot de passe réinitialisé')
            ->assertDontSee('Rôle administrateur accordé')
            ->assertDontSee('alice');
        $this->get('/administration/utilisateurs')->assertForbidden();
        $this->assertSame(0, $bob->adminActions()->count());

        // Alice reads her own lines without being an administrator.
        $this->actingAs($this->alice)->get('/profil/securite')->assertSee('Rôle administrateur accordé');

        // Administrators read the whole journal, with the person concerned.
        $this->actingAs($this->admin)->get('/administration/utilisateurs')
            ->assertOk()
            ->assertSee('Journal des actions sensibles')
            ->assertSee('Mot de passe réinitialisé, sessions fermées')
            ->assertSee('Rôle administrateur accordé');
        // The administrator is the author of these lines, not their subject: no alert for them.
        $this->get('/')->assertDontSee('administration vous concernant');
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
            // Removing the user would remove nothing either: the line holds them.
            'deletion of the person concerned' => fn () => DB::table('users')->where('id', $this->alice->id)->delete(),
        ];
        foreach ($attempts as $case => $attempt) {
            try {
                DB::transaction($attempt);   // a savepoint, so that the refusal does not end the test transaction
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // The database refuses it for any query, so no action of the application could do it either.
        $this->assertSame([['admin', 'alice', 'password_reset', null]], $this->journal());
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
        $this->actingAs($this->alice)->get('/profil/securite')->assertSee('ligne de commande du serveur');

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
