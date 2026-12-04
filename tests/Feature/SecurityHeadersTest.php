<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * REQ-03, REQ-27 (security audit C-05): every answer of the application carries the headers that tell the
 * browser to run no script but the files of the application, to evaluate no text as code, to load nothing
 * from elsewhere and never to show the application inside another site. The values expected here are
 * written out, not read from the code under test.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private const POLICY = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        ."object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    /** @return array<string, array{string, string}> */
    public static function headers(): array
    {
        return [
            'no guessing of content types' => ['X-Content-Type-Options', 'nosniff'],
            'never inside a frame' => ['X-Frame-Options', 'DENY'],
            'no address sent to another site' => ['Referrer-Policy', 'same-origin'],
            'content security policy' => ['Content-Security-Policy', self::POLICY],
        ];
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $account = Account::factory()->ownedBy($user)->create();
        Transaction::factory()->on($account)->create(['label' => 'Ligne exportée']);

        return $user;
    }

    /** The header, once and with exactly this value. */
    private function assertCarries(TestResponse $response, string $header, string $value): void
    {
        $this->assertSame([$value], $response->headers->all($header));
    }

    #[DataProvider('headers')]
    public function test_a_page_carries_the_header(string $header, string $value): void
    {
        $this->assertCarries($this->actingAs($this->member())->get('/transactions')->assertOk(), $header, $value);
    }

    #[DataProvider('headers')]
    public function test_the_sign_in_page_and_its_answer_carry_the_header(string $header, string $value): void
    {
        User::factory()->create(['username' => 'alice']);

        $this->assertCarries($this->get('/login')->assertOk(), $header, $value);
        $this->assertCarries($this->post('/login', ['username' => 'alice', 'password' => 'correct horse battery'])->assertRedirect('/'), $header, $value);
    }

    #[DataProvider('headers')]
    public function test_an_export_carries_the_header(string $header, string $value): void
    {
        $member = $this->member();

        $this->assertCarries($this->actingAs($member)->post('/exports/transactions', ['format' => 'csv'])->assertOk(), $header, $value);
        $this->assertCarries($this->actingAs($member)->post('/exports/donnees')->assertOk(), $header, $value);
    }

    #[DataProvider('headers')]
    public function test_a_refusal_and_a_page_that_does_not_exist_carry_the_header(string $header, string $value): void
    {
        $this->assertCarries($this->get('/transactions')->assertRedirect('/login'), $header, $value);
        $this->assertCarries($this->get('/nothing-here')->assertNotFound(), $header, $value);
        $this->assertCarries($this->get('/up')->assertOk(), $header, $value);
    }

    /**
     * What the framework refuses before any route is looked for passes through the same headers: a request
     * larger than PHP accepts, and every request while the application is under maintenance.
     */
    #[DataProvider('headers')]
    public function test_a_request_too_large_and_the_maintenance_page_carry_the_header(string $header, string $value): void
    {
        $tooLarge = $this->call('POST', '/login', [], [], [], ['CONTENT_LENGTH' => '999999999999']);
        $this->assertCarries($tooLarge->assertStatus(413), $header, $value);

        config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
        app()->maintenanceMode()->activate(['status' => 503]);
        try {
            $this->assertCarries($this->get('/login')->assertStatus(503), $header, $value);
        } finally {
            app()->maintenanceMode()->deactivate();
        }
    }

    public function test_an_export_keeps_the_headers_of_a_download(): void
    {
        $response = $this->actingAs($this->member())->post('/exports/transactions', ['format' => 'csv'])->assertOk();

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename=simplebudget-operations-', (string) $response->headers->get('Content-Disposition'));
        foreach (['no-store', 'private'] as $directive) {
            $this->assertStringContainsString($directive, (string) $response->headers->get('Cache-Control'));
        }
        $this->assertStringContainsString('Ligne exportée', (string) $response->streamedContent());
    }

    public function test_strict_transport_security_is_left_to_the_reverse_proxy(): void
    {
        // The application is also served over plain HTTP on its own machine: it never says "HTTPS only" itself.
        $this->assertFalse($this->get('/login')->headers->has('Strict-Transport-Security'));
        $this->assertFalse($this->get('https://localhost/login')->headers->has('Strict-Transport-Security'));
    }

    public function test_the_script_a_page_loads_is_the_one_that_evaluates_no_text_as_code(): void
    {
        $page = (string) $this->actingAs($this->member())->get('/transactions')->assertOk()->getContent();

        // One script, loaded from the application itself; nothing written in the page.
        $this->assertSame(1, preg_match_all('/<script\b[^>]*>(.*?)<\/script>/s', $page, $scripts, PREG_SET_ORDER));
        $this->assertSame('', trim($scripts[0][1]));
        $this->assertSame(1, preg_match('/\bsrc="([^"]+)"/', $scripts[0][0], $source));
        $address = html_entity_decode($source[1]);
        $this->assertStringStartsWith(url('/').'/', $address);

        // Under "script-src 'self'" without 'unsafe-eval', Livewire only works with its build made for it.
        $script = $this->get($address)->assertOk();
        $this->assertStringStartsWith('livewire.csp.', $script->baseResponse->getFile()->getFilename());
        $this->assertSame(['nosniff'], $script->headers->all('X-Content-Type-Options'));
    }
}
