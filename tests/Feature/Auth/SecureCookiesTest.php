<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * REQ-03, REQ-27 (security audit C-03): nothing forces the cookies to travel without "Secure" any more.
 * With SESSION_SECURE_COOKIE not set — what compose.yaml and .env.example now give — the session cookie,
 * the CSRF cookie and the "stay signed in" cookie are Secure as soon as the request is seen over HTTPS
 * through a declared proxy, and are not over plain HTTP, where signing in keeps working.
 */
class SecureCookiesTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery';

    private const PROXY = '172.18.0.1';

    protected function setUp(): void
    {
        parent::setUp();
        // Whatever the file of the machine that runs the tests says: the setting under test is "not set".
        config(['session.secure' => null, 'trustedproxy.proxies' => self::PROXY]);
        User::factory()->create(['username' => 'alice']);
    }

    /**
     * The three cookies a sign-in with "stay signed in" answers with, by name.
     *
     * @return array<string, Cookie>
     */
    private function cookiesOfASignIn(array $headers): array
    {
        $response = $this->withServerVariables(['REMOTE_ADDR' => self::PROXY])
            ->post('http://localhost/login', ['username' => 'alice', 'password' => self::PASSWORD, 'remember' => 'on'], $headers)
            ->assertRedirect();
        $this->assertAuthenticated();

        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[str_starts_with($cookie->getName(), 'remember_web_') ? 'remember' : $cookie->getName()] = $cookie;
        }
        $this->assertSame(['XSRF-TOKEN', 'remember', config('session.cookie')], collect($cookies)->keys()->sort()->values()->all());

        return $cookies;
    }

    public function test_the_string_null_of_the_compose_file_means_not_set(): void
    {
        [$server, $env] = [$_SERVER['SESSION_SECURE_COOKIE'] ?? null, $_ENV['SESSION_SECURE_COOKIE'] ?? null];
        try {
            unset($_ENV['SESSION_SECURE_COOKIE']);
            $_SERVER['SESSION_SECURE_COOKIE'] = 'null';   // compose.yaml: ${SESSION_SECURE_COOKIE:-null}
            $this->assertNull((require config_path('session.php'))['secure']);
        } finally {
            unset($_SERVER['SESSION_SECURE_COOKIE']);
            if ($server !== null) {
                $_SERVER['SESSION_SECURE_COOKIE'] = $server;
            }
            if ($env !== null) {
                $_ENV['SESSION_SECURE_COOKIE'] = $env;
            }
        }
    }

    public function test_cookies_are_secure_when_a_declared_proxy_says_the_request_came_over_https(): void
    {
        foreach ($this->cookiesOfASignIn(['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '198.51.100.77']) as $name => $cookie) {
            $this->assertTrue($cookie->isSecure(), "{$name} must be Secure");
            $this->assertStringContainsStringIgnoringCase('; secure', (string) $cookie, $name);
        }
    }

    public function test_cookies_are_not_secure_over_plain_http_and_signing_in_works(): void
    {
        foreach ($this->cookiesOfASignIn([]) as $name => $cookie) {
            $this->assertFalse($cookie->isSecure(), "{$name} must not be Secure: a browser would not send it back over HTTP");
            $this->assertStringNotContainsStringIgnoringCase('secure', (string) $cookie, $name);
        }

        // The session opened over HTTP is honoured on the next request.
        $this->get('http://localhost/comptes')->assertOk();
    }

    public function test_the_same_headers_from_an_address_that_is_not_declared_do_not_make_the_cookies_secure(): void
    {
        config(['trustedproxy.proxies' => null]);

        foreach ($this->cookiesOfASignIn(['X-Forwarded-Proto' => 'https']) as $name => $cookie) {
            $this->assertFalse($cookie->isSecure(), $name);
        }
    }
}
