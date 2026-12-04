<?php

namespace Tests\Feature\Auth;

use App\Livewire\Admin\Users;
use App\Models\User;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * DF-034 and the closing arbitration of LOT-08: what keeps a browser signed in — its session and the cookie of
 * "Rester connecté" — and what ends it: thirty days, a second factor, the disabling of the account.
 *
 * Sessions are rows of the database here, as in an installation, and a browser is played faithfully: each of
 * its requests carries the cookies the server really gave it and nothing else of the previous request.
 */
class PersistentAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery';

    /** @var array<string, string> the cookies the browser holds, as the server sent them */
    private array $jar = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
    }

    /**
     * One request of the browser. Nothing of the previous request survives in the test process — neither the
     * user the guard had resolved, nor a controller built around that guard, nor the session held in memory
     * or by the redirector (what an answer flashes is then read where it was written), nor a cookie still
     * queued: only the cookies.
     *
     * @param  array<string, string>  $data
     */
    private function browse(string $method, string $uri, array $data = []): TestResponse
    {
        Auth::forgetGuards();
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance('redirect');
        Cookie::flushQueuedCookies();
        $this->defaultCookies = [];
        $this->unencryptedCookies = $this->jar;

        $response = $method === 'get' ? $this->get($uri) : $this->post($uri, $data);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->jar[$cookie->getName()]);
            } else {
                $this->jar[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        return $response;
    }

    /** The browser forgets every cookie but these: a session cookie does not outlive the browser, for instance. */
    private function keepOnly(string ...$names): void
    {
        $this->jar = array_intersect_key($this->jar, array_flip($names));
    }

    private function rememberCookie(): string
    {
        return Auth::guard('web')->getRecallerName();
    }

    private function sessionCookie(): string
    {
        return config('session.cookie');
    }

    /** Signs in on the form with "Rester connecté" ticked; the browser then holds a session and that cookie. */
    private function signInAndStay(string $username): TestResponse
    {
        $response = $this->browse('post', '/login', ['username' => $username, 'password' => self::PASSWORD, 'remember' => 'on'])
            ->assertRedirect('/');
        $this->assertArrayHasKey($this->rememberCookie(), $this->jar);
        $this->assertArrayHasKey($this->sessionCookie(), $this->jar);

        return $response;
    }

    private function assertSignedInAs(User $user): void
    {
        $this->browse('get', '/')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    private function assertSignedOut(): void
    {
        $this->browse('get', '/')->assertRedirect('/login');
        $this->assertGuest();
    }

    /** A value as the server writes it in a cookie of that name. */
    private function sealed(string $name, string $value): string
    {
        return encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()).$value, false);
    }

    /** @return array{0: User, 1: string} a user protected by a confirmed second factor, and its secret */
    private function userWithSecondFactor(string $username): array
    {
        $secret = (new Google2FA)->generateSecretKey();
        $user = User::factory()->create(['username' => $username, 'remember_token' => null]);
        $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();

        return [$user, $secret];
    }

    private function codeOf(string $secret): string
    {
        Cache::flush();   // a code is accepted once: forget the previous use of the same thirty seconds

        return (new Google2FA)->getCurrentOtp($secret);
    }

    public function test_stay_signed_in_signs_the_browser_in_again_for_thirty_days_and_not_one_more(): void
    {
        // Dates ahead of any real clock: a cookie that expires before the real time reads as a deleted one.
        // The clocks of Europe/Paris move one hour forward on 2031-03-30: thirty times twenty-four hours after
        // 08:00 on the 1st, it is 09:00 on the 31st.
        $this->travelTo('2031-03-01 08:00:00');
        $alice = User::factory()->create(['username' => 'alice']);
        $this->get('/login')->assertOk()->assertSee('30 jours au plus');

        $cookie = $this->signInAndStay('alice')->getCookie($this->rememberCookie(), false);
        // The cookie lasts thirty days: 30 × 24 × 3600 seconds after this sign-in.
        $this->assertSame(now()->getTimestamp() + 2_592_000, $cookie->getExpiresTime());

        // One minute before the end of the thirtieth day the browser, which kept this cookie only, is signed in again.
        $this->travelTo('2031-03-31 08:59:00');
        $this->assertSame($cookie->getExpiresTime() - 60, now()->getTimestamp());
        $this->keepOnly($this->rememberCookie());
        $this->assertSignedInAs($alice);

        // One minute past it the server refuses the very same cookie, whatever the browser kept.
        $this->travelTo('2031-03-31 09:01:00');
        $this->keepOnly($this->rememberCookie());
        $this->assertSignedOut();

        // Ticking the box again at the next sign-in opens thirty new days.
        $this->signInAndStay('alice');
        $this->travelTo('2031-04-29 09:01:00');
        $this->keepOnly($this->rememberCookie());
        $this->assertSignedInAs($alice);
    }

    public function test_after_a_sign_out_the_next_stay_signed_in_has_thirty_days_of_its_own(): void
    {
        $this->travelTo('2031-05-02 08:00:00');
        $alice = User::factory()->create(['username' => 'alice']);
        $this->signInAndStay('alice');
        $first = $this->jar;

        // Signing out ends "Rester connecté" for the account: no token is kept.
        $this->browse('post', '/logout')->assertRedirect('/');
        $this->assertNull(DB::table('users')->where('id', $alice->id)->value('remember_token'));
        $this->jar = $first;
        $this->keepOnly($this->rememberCookie());
        $this->assertSignedOut();

        // Twenty days later the box is ticked again: this sign-in is remembered for thirty days from now, not
        // for the ten that would be left of thirty days counted from the sign-out.
        $this->travelTo('2031-05-22 08:00:00');
        $this->jar = [];
        $this->signInAndStay('alice');
        $this->travelTo('2031-06-20 08:00:00');
        $this->keepOnly($this->rememberCookie());
        $this->assertSignedInAs($alice);
        $this->travelTo('2031-06-21 08:01:00');
        $this->keepOnly($this->rememberCookie());
        $this->assertSignedOut();
    }

    public function test_a_token_written_before_the_rule_signs_no_one_in(): void
    {
        $alice = User::factory()->create(['username' => 'alice']);
        $name = $this->rememberCookie();
        [$id, $token, $hash] = explode('|', (string) $this->signInAndStay('alice')->getCookie($name)->getValue());
        $this->assertMatchesRegularExpression('/^\d{10}\.[A-Za-z0-9]{60}$/', $token);
        $this->assertSame($token, DB::table('users')->where('id', $alice->id)->value('remember_token'));

        // The cookie made again here around the same token signs in: the making itself is right.
        $this->jar = [$name => $this->sealed($name, "{$id}|{$token}|{$hash}")];
        $this->assertSignedInAs($alice);

        // The previous version stored sixty characters without a date, for 400 days: such a token is past its time.
        $old = Str::random(60);
        DB::table('users')->where('id', $alice->id)->update(['remember_token' => $old]);
        $this->jar = [$name => $this->sealed($name, "{$id}|{$old}|{$hash}")];
        $this->assertSignedOut();
    }

    public function test_an_account_protected_by_a_second_factor_is_not_remembered(): void
    {
        [$alice, $secret] = $this->userWithSecondFactor('alice');

        $first = $this->browse('post', '/login', ['username' => 'alice', 'password' => self::PASSWORD, 'remember' => 'on'])
            ->assertRedirect('/two-factor-challenge');
        $second = $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/');
        $this->assertAuthenticatedAs($alice);

        $this->assertNull($first->getCookie($this->rememberCookie(), false));
        $this->assertNull($second->getCookie($this->rememberCookie(), false));
        $this->assertArrayNotHasKey($this->rememberCookie(), $this->jar);
        $this->assertNull(DB::table('users')->where('id', $alice->id)->value('remember_token'));

        // The session opened with the code works; once the browser has lost it, nothing signs it in again.
        $this->assertSignedInAs($alice);
        $this->keepOnly($this->rememberCookie());
        $this->assertSignedOut();
    }

    public function test_a_token_left_on_an_account_with_a_second_factor_signs_no_one_in(): void
    {
        $alice = User::factory()->create(['username' => 'alice']);
        $this->signInAndStay('alice');
        $this->keepOnly($this->rememberCookie());
        $kept = $this->jar;
        $this->assertSignedInAs($alice);

        // Data of the previous version: a second factor and a token side by side, written without the application.
        DB::table('users')->where('id', $alice->id)->update([
            'two_factor_secret' => encrypt((new Google2FA)->generateSecretKey()), 'two_factor_confirmed_at' => now(),
        ]);
        $this->assertNotNull(DB::table('users')->where('id', $alice->id)->value('remember_token'));

        $this->jar = $kept;
        $this->assertSignedOut();
    }

    public function test_confirming_a_second_factor_ends_every_other_access(): void
    {
        $alice = User::factory()->create(['username' => 'alice']);

        // A first browser stays signed in; a second one signs in and turns the second factor on.
        $this->signInAndStay('alice');
        $first = $this->jar;
        $this->jar = [];
        $this->browse('post', '/login', ['username' => 'alice', 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertSame(2, DB::table('sessions')->where('user_id', $alice->id)->count());

        $this->browse('post', '/user/confirm-password', ['password' => self::PASSWORD])->assertSessionHasNoErrors();
        $this->browse('post', '/user/two-factor-authentication')->assertSessionHasNoErrors();
        // Enabled, not yet confirmed: nothing protects the account so far, and nothing is revoked.
        $this->assertNotNull(DB::table('users')->where('id', $alice->id)->value('remember_token'));
        $this->assertSame(2, DB::table('sessions')->where('user_id', $alice->id)->count());

        $code = $this->codeOf(decrypt($alice->refresh()->two_factor_secret));
        $this->browse('post', '/user/confirmed-two-factor-authentication', ['code' => $code])->assertSessionHasNoErrors();
        $this->assertNotNull($alice->refresh()->two_factor_confirmed_at);

        // The browser that confirmed the code keeps its session, and it is the only one left.
        $this->assertNull(DB::table('users')->where('id', $alice->id)->value('remember_token'));
        $this->assertSame(1, DB::table('sessions')->where('user_id', $alice->id)->count());
        $this->assertSignedInAs($alice);

        // The first browser has lost both its session and its "Rester connecté".
        $this->jar = $first;
        $this->assertSignedOut();
        $this->jar = $first;
        $this->keepOnly($this->rememberCookie());
        $this->assertSignedOut();
    }

    public function test_disabling_an_account_ends_its_accesses_and_enabling_it_again_revives_none(): void
    {
        $admin = User::factory()->admin()->create();
        $alice = User::factory()->create(['username' => 'alice']);

        $this->signInAndStay('alice');
        $held = $this->jar;
        $this->assertSignedInAs($alice);                       // by its session
        $this->jar = $held;
        $this->keepOnly($this->rememberCookie());
        $this->assertSignedInAs($alice);                       // by "Rester connecté" alone
        $this->assertGreaterThanOrEqual(1, DB::table('sessions')->where('user_id', $alice->id)->count());

        $token = DB::table('users')->where('id', $alice->id)->value('remember_token');
        $sessions = DB::table('sessions')->where('user_id', $alice->id)->get()->map(fn ($session) => (array) $session)->all();

        Livewire::actingAs($admin)->test(Users::class)->call('disable', $alice->id)->assertHasNoErrors();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $alice->id)->count());
        $this->assertNull(DB::table('users')->where('id', $alice->id)->value('remember_token'));
        $this->jar = $held;
        $this->assertSignedOut();

        // What a request of the account, running while it was disabled, may have written back after that: its
        // session and its token. Enabling the account again revokes once more, and none of it comes back.
        DB::table('sessions')->whereIn('id', array_column($sessions, 'id'))->delete();
        DB::table('sessions')->insert($sessions);
        DB::table('users')->where('id', $alice->id)->update(['remember_token' => $token]);

        Livewire::actingAs($admin)->test(Users::class)->call('enable', $alice->id)->assertHasNoErrors();
        $this->assertFalse($alice->refresh()->isDisabled());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $alice->id)->count());
        $this->assertNull(DB::table('users')->where('id', $alice->id)->value('remember_token'));

        // Enabled again, the account is reached by none of what the browser held before.
        foreach ([[$this->sessionCookie()], [$this->rememberCookie()], [$this->sessionCookie(), $this->rememberCookie()]] as $kept) {
            $this->jar = $held;
            $this->keepOnly(...$kept);
            $this->assertSignedOut();
        }

        // Only a new sign-in opens it.
        $this->jar = [];
        $this->browse('post', '/login', ['username' => 'alice', 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertSignedInAs($alice);
    }

    public function test_a_password_set_by_an_administrator_ends_stay_signed_in_too(): void
    {
        $admin = User::factory()->admin()->create();
        $alice = User::factory()->create(['username' => 'alice']);
        $this->signInAndStay('alice');
        $held = $this->jar;

        Livewire::actingAs($admin)->test(Users::class)->call('resetPassword', $alice->id)->assertHasNoErrors();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $alice->id)->count());
        $this->assertNull(DB::table('users')->where('id', $alice->id)->value('remember_token'));
        $this->jar = $held;
        $this->assertSignedOut();
    }

    public function test_a_revocation_is_written_whatever_the_account_held_when_it_was_read(): void
    {
        $alice = User::factory()->create(['username' => 'alice', 'remember_token' => null]);
        $read = User::query()->findOrFail($alice->id);

        // Another request signs in with "Rester connecté" after the account was read, before it is revoked.
        $this->signInAndStay('alice');
        $this->assertNotNull(DB::table('users')->where('id', $alice->id)->value('remember_token'));

        $read->revokeAccess();

        $this->assertNull(DB::table('users')->where('id', $alice->id)->value('remember_token'));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $alice->id)->count());
        $this->keepOnly($this->rememberCookie());
        $this->assertSignedOut();
    }

    /**
     * Between the password and the code, the session belongs to no one: a revocation cannot delete it. The
     * sign-in in progress ends all the same, and the code given afterwards opens nothing.
     *
     * @param  list<string>  $actions  what the administrator does to the account meanwhile
     */
    #[DataProvider('revocations')]
    public function test_a_sign_in_waiting_for_its_second_factor_does_not_outlive_a_revocation(array $actions): void
    {
        $admin = User::factory()->admin()->create();
        [$alice, $secret] = $this->userWithSecondFactor('alice');
        $password = ['username' => 'alice', 'password' => self::PASSWORD];

        // The password is given; the administrator acts a moment later; the code comes after that.
        $this->browse('post', '/login', $password)->assertRedirect('/two-factor-challenge');
        $this->browse('get', '/two-factor-challenge')->assertOk();
        $this->travel(1)->minutes();
        foreach ($actions as $action) {
            Livewire::actingAs($admin)->test(Users::class)->call($action, $alice->id)->assertHasNoErrors();
        }

        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->browse('get', '/two-factor-challenge')->assertRedirect('/login');
        $this->assertSignedOut();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $alice->id)->count());
    }

    /** @return array<string, array{0: list<string>}> */
    public static function revocations(): array
    {
        return [
            'disabled, then enabled again' => [['disable', 'enable']],
            'password set by an administrator' => [['resetPassword']],
        ];
    }

    public function test_a_revocation_by_itself_ends_a_sign_in_waiting_for_its_second_factor(): void
    {
        [$alice, $secret] = $this->userWithSecondFactor('alice');

        $this->browse('post', '/login', ['username' => 'alice', 'password' => self::PASSWORD])->assertRedirect('/two-factor-challenge');
        $this->travel(1)->minutes();
        // Nothing else of the account is written: the revocation alone starts another generation of accesses.
        User::query()->findOrFail($alice->id)->revokeAccess();

        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/two-factor-challenge');
        $this->assertSignedOut();
    }

    public function test_a_password_set_in_the_very_second_of_a_sign_in_waiting_for_its_second_factor_ends_it_too(): void
    {
        $this->freezeSecond();
        $admin = User::factory()->admin()->create();
        [$alice, $secret] = $this->userWithSecondFactor('alice');

        // The account was written, its password was given and the administrator sets another one, all within one
        // second: the date of update of the account tells nothing; its password and the generation of its
        // accesses do.
        $this->browse('post', '/login', ['username' => 'alice', 'password' => self::PASSWORD])->assertRedirect('/two-factor-challenge');
        $before = DB::table('users')->where('id', $alice->id)->value('updated_at');
        Livewire::actingAs($admin)->test(Users::class)->call('resetPassword', $alice->id)->assertHasNoErrors();
        $this->assertSame($before, DB::table('users')->where('id', $alice->id)->value('updated_at'));

        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/two-factor-challenge');
        $this->assertSignedOut();
    }

    public function test_a_sign_out_elsewhere_does_not_end_a_sign_in_waiting_for_its_second_factor(): void
    {
        [$alice, $secret] = $this->userWithSecondFactor('alice');
        $password = ['username' => 'alice', 'password' => self::PASSWORD];

        // A first browser is signed in; a second one has given the password and waits for the code.
        $this->browse('post', '/login', $password)->assertRedirect('/two-factor-challenge');
        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/');
        $first = $this->jar;
        $this->jar = [];
        $this->travel(1)->minutes();
        $this->browse('post', '/login', $password)->assertRedirect('/two-factor-challenge');
        $second = $this->jar;

        // The first one signs out a moment later: the account itself has not changed.
        $this->travel(1)->minutes();
        $this->jar = $first;
        $this->browse('post', '/logout')->assertRedirect('/');

        $this->jar = $second;
        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/');
        $this->assertSignedInAs($alice);
    }

    public function test_a_sign_in_waiting_for_its_second_factor_goes_on_when_nothing_changed(): void
    {
        [$alice, $secret] = $this->userWithSecondFactor('alice');

        $this->browse('post', '/login', ['username' => 'alice', 'password' => self::PASSWORD])->assertRedirect('/two-factor-challenge');
        $this->travel(1)->minutes();
        $this->browse('post', '/two-factor-challenge', ['code' => '000000'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/');
        $this->assertSignedInAs($alice);
    }

    /**
     * The residual case of the first version, which compared the date of update of the account, kept to the
     * second: disabled then enabled again within the very second of the password, the account is afterwards as it
     * was — same date, same password, not disabled. The generation of its accesses alone tells it was revoked.
     */
    public function test_an_account_disabled_and_enabled_again_within_one_second_ends_a_sign_in_waiting_for_its_second_factor(): void
    {
        $this->freezeSecond();
        $admin = User::factory()->admin()->create();
        [$alice, $secret] = $this->userWithSecondFactor('alice');
        $password = ['username' => 'alice', 'password' => self::PASSWORD];
        $row = fn (): array => (array) DB::table('users')->where('id', $alice->id)->first();

        $this->browse('post', '/login', $password)->assertRedirect('/two-factor-challenge');
        $before = $row();
        foreach (['disable', 'enable'] as $action) {
            Livewire::actingAs($admin)->test(Users::class)->call($action, $alice->id)->assertHasNoErrors();
        }
        $after = $row();

        // The clock has not moved, and nothing of the account differs but the generation: none yet, then a random one.
        $this->assertNull($before['auth_generation']);
        $this->assertSame(40, strlen((string) $after['auth_generation']));
        unset($before['auth_generation'], $after['auth_generation']);
        $this->assertSame($before, $after);
        $this->assertSame(now()->toDateTimeString(), $after['updated_at']);

        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->browse('get', '/two-factor-challenge')->assertRedirect('/login');
        $this->assertSignedOut();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $alice->id)->count());

        // Nothing is lost for the person: the password given again, then the code, sign in — still in that second.
        $this->browse('post', '/login', $password)->assertRedirect('/two-factor-challenge');
        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/');
        $this->assertSignedInAs($alice);
    }

    public function test_each_revocation_starts_a_new_generation_of_accesses_and_a_sign_out_starts_none(): void
    {
        $this->freezeSecond();
        $alice = User::factory()->create(['username' => 'alice']);
        $generation = fn (): ?string => DB::table('users')->where('id', $alice->id)->value('auth_generation');

        // An account has none before its first revocation, and a sign-out is not one.
        $this->signInAndStay('alice');
        $this->browse('post', '/logout')->assertRedirect('/');
        $this->assertNull($generation());

        // Each revocation writes another one, whatever the model that revokes held when it was read…
        $stale = User::query()->findOrFail($alice->id);
        User::query()->findOrFail($alice->id)->revokeAccess();
        $first = $generation();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', (string) $first);
        $stale->revokeAccess();
        $second = $generation();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', (string) $second);
        $this->assertNotSame($first, $second);

        // … and that model knows it: saved afterwards for something else, it does not bring an older one back.
        $this->assertSame($second, $stale->auth_generation);
        $stale->forceFill(['name' => 'Alice Exemple'])->save();
        $this->assertSame($second, $generation());

        // It is no more shown than the password or the token.
        $this->assertArrayNotHasKey('auth_generation', $stale->fresh()->toArray());
    }

    /**
     * The second factor is taken away while its code is awaited (by an administrator here): there is no code to
     * give any more. The sign-in in progress ends plainly, as it did when the date of the account was compared —
     * not on the message of an unreadable second factor — and the password alone now signs in.
     */
    public function test_a_second_factor_removed_meanwhile_ends_a_sign_in_waiting_for_it(): void
    {
        $this->freezeSecond();
        $admin = User::factory()->admin()->create();
        [$alice, $secret] = $this->userWithSecondFactor('alice');
        $password = ['username' => 'alice', 'password' => self::PASSWORD];

        $this->browse('post', '/login', $password)->assertRedirect('/two-factor-challenge');
        Livewire::actingAs($admin)->test(Users::class)->call('resetTwoFactor', $alice->id)->assertHasNoErrors();
        // Removing a second factor is not a revocation: the generation of the accesses stays.
        $this->assertNull(DB::table('users')->where('id', $alice->id)->value('auth_generation'));

        // The ordinary refusal of a code, as after a revocation — not the message of an unreadable second factor,
        // which is said about the identifier and sends to the sign-in form at once.
        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])
            ->assertRedirect('/two-factor-challenge')->assertSessionHasErrors('code')->assertSessionDoesntHaveErrors('username');
        $this->assertGuest();
        $this->browse('get', '/two-factor-challenge')->assertRedirect('/login');
        $this->browse('get', '/login')->assertOk()->assertDontSee('illisible');

        $this->browse('post', '/login', $password)->assertRedirect('/');
        $this->assertSignedInAs($alice);
    }

    /**
     * A password changed by the person on one browser ends the sign-in another browser had begun with the
     * former one: a revocation is not needed for that, and the clock is not either.
     */
    public function test_a_password_changed_by_the_person_ends_a_sign_in_waiting_for_its_second_factor(): void
    {
        $this->freezeSecond();
        [$alice, $secret] = $this->userWithSecondFactor('alice');
        $password = ['username' => 'alice', 'password' => self::PASSWORD];

        // A first browser is signed in; a second one has given the password and waits for the code.
        $this->browse('post', '/login', $password)->assertRedirect('/two-factor-challenge');
        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/');
        $first = $this->jar;
        $this->jar = [];
        $this->browse('post', '/login', $password)->assertRedirect('/two-factor-challenge');
        $second = $this->jar;

        $this->jar = $first;
        $chosen = 'another horse battery';
        $this->browse('post', '/user/password', ['_method' => 'PUT', 'current_password' => self::PASSWORD, 'password' => $chosen, 'password_confirmation' => $chosen])
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check($chosen, (string) DB::table('users')->where('id', $alice->id)->value('password')));
        $this->assertNull(DB::table('users')->where('id', $alice->id)->value('auth_generation'));

        $this->jar = $second;
        $this->browse('post', '/two-factor-challenge', ['code' => $this->codeOf($secret)])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->browse('get', '/two-factor-challenge')->assertRedirect('/login');
        $this->assertSignedOut();
    }
}
