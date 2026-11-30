<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs once the application is created and BEFORE any testing trait acts: RefreshDatabase wipes
     * the configured database, so the check that it is a dedicated test database must come first.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        self::assertDedicatedTestDatabase(
            DB::connection()->getDriverName(),
            (string) DB::connection()->getDatabaseName(),
            $this->app->configurationIsCached(),
        );

        // No test may reach the network through Laravel's HTTP client (bank APIs in particular).
        Http::preventStrayRequests();

        return parent::setUpTraits();
    }

    /**
     * Tests only ever touch a PostgreSQL database whose name ends with _test. A cached configuration
     * is refused too: it silently overrides the database chosen in phpunit.xml.
     */
    public static function assertDedicatedTestDatabase(string $driver, string $database, bool $configurationIsCached): void
    {
        if ($configurationIsCached) {
            throw new RuntimeException('Tests refuse to run with a cached configuration: run `php artisan config:clear` first.');
        }
        if ($driver !== 'pgsql' || ! str_ends_with($database, '_test')) {
            throw new RuntimeException("Tests must run on a PostgreSQL database whose name ends with _test, not [{$database}].");
        }
    }
}
