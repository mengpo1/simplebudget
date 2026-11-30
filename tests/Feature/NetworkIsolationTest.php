<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Application tests never reach the network.
 *  - Laravel's HTTP client (the one bank connectors will use) refuses any request that is not faked.
 *  - Anything else that honours proxy settings (cURL, Guzzle) is pointed at a closed local port by phpunit.xml.
 * Not covered: code opening raw sockets or PHP streams directly; the application has none, and reviews watch for it.
 */
class NetworkIsolationTest extends TestCase
{
    public function test_laravel_http_client_refuses_real_requests(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Attempted request to [https://bank.example.test/accounts] without a matching fake.');

        Http::get('https://bank.example.test/accounts');
    }

    public function test_a_faked_request_is_served_without_network(): void
    {
        Http::fake(['bank.example.test/*' => Http::response(['ok' => true])]);

        $this->assertTrue(Http::get('https://bank.example.test/accounts')->json('ok'));
    }

    public function test_curl_cannot_leave_the_machine(): void
    {
        $handle = curl_init('https://bank.example.test/accounts');
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);

        $this->assertFalse(curl_exec($handle));
        $this->assertContains(curl_errno($handle), [CURLE_COULDNT_CONNECT, CURLE_RECV_ERROR], curl_error($handle));
        $this->assertStringContainsString('127.0.0.1', curl_error($handle), 'The request went to the closed local port, nowhere else.');
    }
}
