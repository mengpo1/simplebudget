<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * DF-034: optional two-factor authentication (TOTP) with recovery codes.
 */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery';

    private function currentCodeOf(User $user): string
    {
        // A code is accepted once: forget the previous use so that the same 30-second code can be replayed in a test.
        Cache::flush();

        return (new Google2FA)->getCurrentOtp(decrypt($user->refresh()->two_factor_secret));
    }

    private function userWithTwoFactor(): User
    {
        $user = User::factory()->create(['username' => 'alice']);
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/user/two-factor-authentication')->assertSessionHasNoErrors();
        $this->post('/user/confirmed-two-factor-authentication', ['code' => $this->currentCodeOf($user)])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->assertGuest();

        return $user->refresh();
    }

    public function test_enabling_two_factor_asks_for_the_password_again(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/user/two-factor-authentication')->assertRedirect('/user/confirm-password');
    }

    public function test_two_factor_is_optional(): void
    {
        $user = User::factory()->create(['username' => 'alice']);

        $this->post('/login', ['username' => 'alice', 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_once_enabled_a_code_is_required_to_sign_in(): void
    {
        $user = $this->userWithTwoFactor();
        $this->assertNotNull($user->two_factor_confirmed_at);

        $this->post('/login', ['username' => 'alice', 'password' => self::PASSWORD])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();

        $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->post('/login', ['username' => 'alice', 'password' => self::PASSWORD]);
        $this->post('/two-factor-challenge', ['code' => $this->currentCodeOf($user)])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_recovery_code_signs_in_once(): void
    {
        $user = $this->userWithTwoFactor();
        $recoveryCode = $user->recoveryCodes()[0];

        $this->post('/login', ['username' => 'alice', 'password' => self::PASSWORD]);
        $this->post('/two-factor-challenge', ['recovery_code' => $recoveryCode])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->post('/logout');

        $this->post('/login', ['username' => 'alice', 'password' => self::PASSWORD]);
        $this->post('/two-factor-challenge', ['recovery_code' => $recoveryCode])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    public function test_the_security_page_shows_the_setup_then_the_recovery_codes_once(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->get('/profil/securite')->assertOk()->assertSee('Activer');
        $this->post('/user/two-factor-authentication');
        $this->get('/profil/securite')->assertOk()->assertSee('Clé de configuration')->assertSee('<svg', false);

        $this->post('/user/confirmed-two-factor-authentication', ['code' => $this->currentCodeOf($user)]);
        $this->get('/profil/securite')->assertOk()->assertSee($user->refresh()->recoveryCodes()[0]);
        $this->get('/profil/securite')->assertOk()->assertDontSee($user->recoveryCodes()[0]);
    }

    public function test_the_setup_key_is_shown_only_after_a_recent_password_confirmation(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/user/two-factor-authentication');

        // Later, on a session whose password confirmation has expired: the pending secret stays hidden.
        $this->withSession(['auth.password_confirmed_at' => time() - 4 * 3600]);
        $this->get('/profil/securite')
            ->assertOk()
            ->assertSee('Confirmez votre mot de passe')
            ->assertDontSee('Clé de configuration')
            ->assertDontSee(decrypt($user->refresh()->two_factor_secret));
    }
}
