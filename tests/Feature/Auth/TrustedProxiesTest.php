<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * REQ-03, REQ-27 (security audit C-01): no reverse proxy is trusted unless TRUSTED_PROXIES declares it.
 * A client that reaches the application directly — through the published port of the container it comes
 * from the gateway of the Docker network, a private address — chooses neither the address it is seen
 * under, nor its scheme, nor its host; the sign-in throttling cannot be escaped that way.
 */
class TrustedProxiesTest extends TestCase
{
    use RefreshDatabase;

    /** Gateway of a Docker bridge network: where every request to a published port comes from. */
    private const GATEWAY = '172.18.0.1';

    private const FORWARDED = [
        'X-Forwarded-For' => '198.51.100.77', 'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'budget.example.org', 'X-Forwarded-Port' => '443',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->get('/_seen', fn (Request $request) => [
            'address' => $request->ip(), 'secure' => $request->isSecure(), 'host' => $request->getHost(), 'login' => route('login'),
        ]);
    }

    /** @return array{address: string, secure: bool, host: string, login: string} */
    private function seenFrom(string $address, array $headers = self::FORWARDED): array
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $address])->get('http://localhost/_seen', $headers)->assertOk()->json();
    }

    public function test_the_declared_proxies_come_from_the_environment_and_there_is_none_by_default(): void
    {
        // The variable may be set on the machine that runs the tests: put aside, then given back.
        [$server, $env] = [$_SERVER['TRUSTED_PROXIES'] ?? null, $_ENV['TRUSTED_PROXIES'] ?? null];
        try {
            unset($_SERVER['TRUSTED_PROXIES'], $_ENV['TRUSTED_PROXIES']);
            $this->assertSame(['proxies' => null], require config_path('trustedproxy.php'));

            $_SERVER['TRUSTED_PROXIES'] = '172.18.0.1, 10.0.0.0/8';
            $this->assertSame(['proxies' => '172.18.0.1, 10.0.0.0/8'], require config_path('trustedproxy.php'));
        } finally {
            unset($_SERVER['TRUSTED_PROXIES']);
            if ($server !== null) {
                $_SERVER['TRUSTED_PROXIES'] = $server;
            }
            if ($env !== null) {
                $_ENV['TRUSTED_PROXIES'] = $env;
            }
        }
    }

    public function test_without_a_declared_proxy_forwarded_headers_are_ignored_whatever_the_address(): void
    {
        // null: the variable is absent; '': what Compose passes when it is not set.
        foreach ([null, ''] as $setting) {
            config(['trustedproxy.proxies' => $setting]);
            foreach ([self::GATEWAY, '127.0.0.1', '192.168.1.50', '10.8.0.3', '203.0.113.9'] as $address) {
                $this->assertSame(
                    ['address' => $address, 'secure' => false, 'host' => 'localhost', 'login' => 'http://localhost/login'],
                    $this->seenFrom($address),
                    'from '.$address.' with the setting '.var_export($setting, true),
                );
            }
        }
    }

    public function test_a_declared_proxy_is_believed_and_the_last_address_it_did_not_write_itself_is_the_client(): void
    {
        config(['trustedproxy.proxies' => self::GATEWAY.', 10.0.0.0/8']);

        $believed = ['address' => '198.51.100.77', 'secure' => true, 'host' => 'budget.example.org', 'login' => 'https://budget.example.org/login'];
        $this->assertSame($believed, $this->seenFrom(self::GATEWAY));
        $this->assertSame($believed, $this->seenFrom('10.8.0.3'), 'an address of a declared network');

        // A proxy appends the address it received the request from: what the client wrote before it is not believed.
        $this->assertSame('198.51.100.77', $this->seenFrom(self::GATEWAY, ['X-Forwarded-For' => '6.6.6.6, 198.51.100.77'])['address']);

        // Any other address stays what it is, even a private one.
        foreach (['192.168.1.50', '203.0.113.9'] as $address) {
            $this->assertSame(
                ['address' => $address, 'secure' => false, 'host' => 'localhost', 'login' => 'http://localhost/login'],
                $this->seenFrom($address),
            );
        }
    }

    public function test_sign_in_throttling_cannot_be_escaped_with_a_forged_client_address(): void
    {
        User::factory()->create(['username' => 'alice']);

        $statuses = [];
        foreach (range(1, 12) as $attempt) {
            $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => self::GATEWAY])
                ->post('/login', ['username' => 'alice', 'password' => 'wrong '.$attempt], ['X-Forwarded-For' => '198.51.100.'.$attempt])
                ->getStatusCode();
        }

        // Five refusals, then "too many requests" from the sixth on: the twelve forged addresses count as one.
        $this->assertSame([302, 302, 302, 302, 302, 429, 429, 429, 429, 429, 429, 429], $statuses);
        $this->assertGuest();
    }
}
