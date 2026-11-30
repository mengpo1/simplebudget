<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * DF-034, DF-025: identifier and password, no public registration, throttled attempts,
 * disabled accounts, password chosen by the user after an administrator set one.
 */
class SignInTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery';

    public function test_a_user_signs_in_with_identifier_and_password(): void
    {
        $user = User::factory()->create(['username' => 'alice']);

        $this->get('/login')->assertOk()->assertSee('Identifiant');
        $this->post('/login', ['username' => 'ALICE', 'password' => self::PASSWORD])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_password_is_refused(): void
    {
        User::factory()->create(['username' => 'alice']);

        $this->post('/login', ['username' => 'alice', 'password' => 'not the password'])
            ->assertSessionHasErrors(['username' => 'Identifiant ou mot de passe incorrect.']);

        $this->assertGuest();
    }

    public function test_a_disabled_user_is_refused_like_a_wrong_password(): void
    {
        User::factory()->disabled()->create(['username' => 'alice']);

        $this->post('/login', ['username' => 'alice', 'password' => self::PASSWORD])
            ->assertSessionHasErrors(['username' => 'Identifiant ou mot de passe incorrect.']);

        $this->assertGuest();
    }

    public function test_malformed_credentials_are_refused_without_an_error_page(): void
    {
        User::factory()->create(['username' => 'alice']);

        $this->post('/login', ['username' => ['alice'], 'password' => self::PASSWORD])->assertSessionHasErrors('username');
        // The page the refusal redirects to must show up too, with the malformed value left out.
        $this->get('/login')->assertOk()->assertSee('Identifiant');
        $this->post('/login', ['username' => 'alice', 'password' => [self::PASSWORD]])->assertSessionHasErrors('password');
        $this->get('/login')->assertOk()->assertSee('value="alice"', false);
        $this->post('/login', [])->assertSessionHasErrors(['username', 'password']);
        $this->get('/login')->assertOk();

        $this->assertGuest();
    }

    public function test_a_malformed_password_change_is_refused_without_an_error_page(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->put('/user/password', ['current_password' => [self::PASSWORD], 'password' => 'a brand new passphrase', 'password_confirmation' => 'a brand new passphrase'])
            ->assertSessionHasErrorsIn('updatePassword', 'current_password');
        $this->put('/user/password', ['current_password' => self::PASSWORD, 'password' => ['a brand new passphrase'], 'password_confirmation' => ['a brand new passphrase']])
            ->assertSessionHasErrorsIn('updatePassword', 'password');
        $this->get('/profil/securite')->assertOk();

        $this->assertTrue(Hash::check(self::PASSWORD, $user->refresh()->password));
    }

    public function test_changing_the_password_signs_out_every_other_session(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/')->assertOk();   // this device now holds a session

        // Meanwhile the password is changed from another device.
        $user->forceFill(['password' => 'changed on another device'])->save();

        $this->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_sign_in_attempts_are_limited(): void
    {
        User::factory()->create(['username' => 'alice']);

        foreach (range(1, 5) as $attempt) {
            $this->post('/login', ['username' => 'alice', 'password' => 'wrong '.$attempt])->assertSessionHasErrors('username');
        }

        // The sixth attempt within the minute is rejected, even with the right password.
        $this->post('/login', ['username' => 'alice', 'password' => self::PASSWORD])->assertTooManyRequests();
        $this->assertGuest();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function absentRoutes(): array
    {
        return [
            'registration form' => ['get', '/register'],
            'registration' => ['post', '/register'],
            'forgotten password form' => ['get', '/forgot-password'],
            'forgotten password' => ['post', '/forgot-password'],
            'password reset' => ['post', '/reset-password'],
        ];
    }

    #[DataProvider('absentRoutes')]
    public function test_there_is_no_public_registration_or_self_service_reset(string $method, string $uri): void
    {
        $this->{$method}($uri, ['name' => 'Mallory', 'username' => 'mallory', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertNotFound();

        $this->assertSame(0, User::query()->count());
    }

    #[DataProvider('protectedPages')]
    public function test_pages_require_a_signed_in_user(string $uri): void
    {
        $this->get($uri)->assertRedirect('/login');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function protectedPages(): array
    {
        return [
            'home' => ['/'], 'accounts' => ['/comptes'], 'transactions' => ['/transactions'],
            'security' => ['/profil/securite'], 'administration' => ['/administration/utilisateurs'],
        ];
    }

    public function test_disabling_a_user_ends_their_current_session(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/')->assertOk();

        $user->forceFill(['disabled_at' => now()])->save();

        $this->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_a_password_set_by_an_administrator_must_be_replaced_first(): void
    {
        $user = User::factory()->create(['password_change_required' => true]);
        $this->actingAs($user);

        $this->get('/')->assertRedirect('/profil/securite');
        $this->get('/profil/securite')->assertOk()->assertSee('Mot de passe actuel');

        $this->put('/user/password', [
            'current_password' => self::PASSWORD,
            'password' => 'a brand new passphrase',
            'password_confirmation' => 'a brand new passphrase',
        ])->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertFalse($user->password_change_required);
        $this->assertTrue(Hash::check('a brand new passphrase', $user->password));
        $this->get('/')->assertOk();
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function refusedPasswordChanges(): array
    {
        return [
            'wrong current password' => [['current_password' => 'nope', 'password' => 'a brand new passphrase', 'password_confirmation' => 'a brand new passphrase']],
            'too short' => [['current_password' => self::PASSWORD, 'password' => 'short', 'password_confirmation' => 'short']],
            'confirmation differs' => [['current_password' => self::PASSWORD, 'password' => 'a brand new passphrase', 'password_confirmation' => 'another passphrase!']],
            'same as before' => [['current_password' => self::PASSWORD, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]],
        ];
    }

    /**
     * @param  array<string, string>  $input
     */
    #[DataProvider('refusedPasswordChanges')]
    public function test_weak_or_unverified_password_changes_are_refused(array $input): void
    {
        $user = User::factory()->create(['password_change_required' => true]);

        $this->actingAs($user)->put('/user/password', $input)->assertSessionHasErrorsIn('updatePassword', []);
        $this->assertTrue(session('errors')->getBag('updatePassword')->isNotEmpty());

        $user->refresh();
        $this->assertTrue($user->password_change_required);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
    }
}
