<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Users;
use App\Models\Account;
use App\Models\Household;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * DF-025: users are created and managed by an administrator only, and that role is about access
 * management, not finances.
 */
class UserAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['username' => 'admin']);
    }

    public function test_only_an_administrator_reaches_the_page_and_its_actions(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->get('/administration/utilisateurs')->assertForbidden();
        Livewire::actingAs($member)->test(Users::class)->assertForbidden();

        $this->actingAs($this->admin)->get('/administration/utilisateurs')->assertOk()->assertSee('Créer un utilisateur');
    }

    public function test_every_action_checks_the_administrator_role_itself(): void
    {
        $victim = User::factory()->create();

        $actions = [
            ['createUser'], ['createHousehold'], ['resetPassword', $victim->id], ['resetTwoFactor', $victim->id],
            ['disable', $victim->id], ['enable', $victim->id], ['toggleAdmin', $victim->id], ['assignHousehold', $victim->id, ''],
        ];
        foreach ($actions as $call) {
            // The page was loaded by an administrator whose rights are removed before the action runs.
            $formerAdmin = User::factory()->admin()->create();
            $component = Livewire::actingAs($formerAdmin)->test(Users::class);
            $formerAdmin->forceFill(['is_admin' => false])->save();

            $component->call(...$call)->assertForbidden();
        }

        $victim->refresh();
        $this->assertFalse($victim->isDisabled());
        $this->assertFalse($victim->is_admin);
        $this->assertFalse($victim->password_change_required);
    }

    public function test_an_administrator_creates_a_user_with_a_temporary_password(): void
    {
        $household = Household::factory()->create();

        $component = Livewire::actingAs($this->admin)->test(Users::class)
            ->set('name', 'Alice Martin')->set('username', '  Alice.M ')->set('householdId', $household->id)
            ->call('createUser')
            ->assertHasNoErrors();

        $alice = User::query()->where('username', 'alice.m')->firstOrFail();
        $temporaryPassword = $component->get('temporaryPassword');
        $this->assertSame(16, strlen($temporaryPassword));
        $this->assertTrue(Hash::check($temporaryPassword, $alice->password), 'Stored hashed, shown once.');
        $this->assertNotSame($temporaryPassword, $alice->password);
        $this->assertTrue($alice->password_change_required);
        $this->assertFalse($alice->is_admin);
        $this->assertSame($household->id, $alice->household_id);
        $component->assertSee($temporaryPassword);
    }

    public function test_identifiers_are_unique_and_well_formed(): void
    {
        User::factory()->create(['username' => 'alice']);
        $component = Livewire::actingAs($this->admin)->test(Users::class)->set('name', 'Someone');

        $component->set('username', 'alice')->call('createUser')->assertHasErrors('username');
        $component->set('username', 'white space')->call('createUser')->assertHasErrors('username');
        $component->set('username', '')->call('createUser')->assertHasErrors('username');

        $this->assertSame(2, User::query()->count());
    }

    public function test_disabling_a_user_blocks_sign_in_and_ends_sessions(): void
    {
        $alice = User::factory()->create(['username' => 'alice']);
        DB::table('sessions')->insert(['id' => 'session-of-alice', 'user_id' => $alice->id, 'payload' => '', 'last_activity' => time()]);

        Livewire::actingAs($this->admin)->test(Users::class)->call('disable', $alice->id)->assertHasNoErrors();

        $this->assertTrue($alice->refresh()->isDisabled());
        $this->assertDatabaseMissing('sessions', ['user_id' => $alice->id]);

        Livewire::actingAs($this->admin)->test(Users::class)->call('enable', $alice->id);
        $this->assertFalse($alice->refresh()->isDisabled());
    }

    public function test_at_least_one_active_administrator_always_remains(): void
    {
        $component = Livewire::actingAs($this->admin)->test(Users::class);

        $component->call('disable', $this->admin->id)->assertHasErrors('users');
        $component->call('toggleAdmin', $this->admin->id)->assertHasErrors('users');
        $this->assertTrue($this->admin->refresh()->is_admin);
        $this->assertFalse($this->admin->isDisabled());

        $second = User::factory()->create();
        $component->call('toggleAdmin', $second->id)->assertHasNoErrors();
        $this->assertTrue($second->refresh()->is_admin);
        $component->call('toggleAdmin', $this->admin->id)->assertHasNoErrors();
        $this->assertFalse($this->admin->refresh()->is_admin);
    }

    public function test_resetting_a_password_replaces_it_and_forces_a_change(): void
    {
        $alice = User::factory()->create(['username' => 'alice']);
        DB::table('sessions')->insert(['id' => 'session-of-alice', 'user_id' => $alice->id, 'payload' => '', 'last_activity' => time()]);

        $component = Livewire::actingAs($this->admin)->test(Users::class)->call('resetPassword', $alice->id);

        $alice->refresh();
        $this->assertTrue(Hash::check($component->get('temporaryPassword'), $alice->password));
        $this->assertFalse(Hash::check('correct horse battery', $alice->password));
        $this->assertTrue($alice->password_change_required);
        $this->assertDatabaseMissing('sessions', ['user_id' => $alice->id]);
    }

    public function test_an_administrator_can_remove_a_lost_second_factor(): void
    {
        $alice = User::factory()->create([
            'two_factor_secret' => encrypt('SECRETSECRETSECR'),
            'two_factor_recovery_codes' => encrypt(json_encode(['one', 'two'])),
            'two_factor_confirmed_at' => now(),
        ]);

        Livewire::actingAs($this->admin)->test(Users::class)->call('resetTwoFactor', $alice->id);

        $alice->refresh();
        $this->assertNull($alice->two_factor_secret);
        $this->assertNull($alice->two_factor_recovery_codes);
        $this->assertNull($alice->two_factor_confirmed_at);
    }

    public function test_households_are_created_and_users_assigned_to_at_most_one(): void
    {
        $alice = User::factory()->create();
        $component = Livewire::actingAs($this->admin)->test(Users::class)
            ->set('householdName', 'Foyer Martin')->call('createHousehold')->assertHasNoErrors();
        $component->set('householdName', ' Foyer Martin ')->call('createHousehold')->assertHasErrors('householdName');
        $household = Household::query()->where('name', 'Foyer Martin')->sole();

        // The message of the refused duplicate does not linger on the next action.
        $component->call('assignHousehold', $alice->id, (string) $household->id)->assertHasNoErrors();
        $this->assertSame($household->id, $alice->refresh()->household_id);

        $component->call('assignHousehold', $alice->id, '')->assertHasNoErrors();
        $this->assertNull($alice->refresh()->household_id);
    }

    public function test_the_household_of_a_joint_account_holder_cannot_be_changed_yet(): void
    {
        $household = Household::factory()->create();
        $alice = User::factory()->inHousehold($household)->create();
        Account::factory()->ownedBy($alice)->joint()->create();

        Livewire::actingAs($this->admin)->test(Users::class)->call('assignHousehold', $alice->id, '')->assertHasErrors('users');

        $this->assertSame($household->id, $alice->refresh()->household_id);
    }

    public function test_the_administration_page_shows_no_financial_data(): void
    {
        $alice = User::factory()->create(['username' => 'alice']);
        Account::factory()->ownedBy($alice)->opening(123456, '2026-01-01')->create(['name' => 'Livret confidentiel']);

        $this->actingAs($this->admin)->get('/administration/utilisateurs')
            ->assertOk()
            ->assertSee('alice')
            ->assertDontSee('Livret confidentiel')
            ->assertDontSee('1 234,56')
            ->assertDontSee('1 234,56');
    }
}
