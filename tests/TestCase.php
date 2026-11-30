<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests only ever touch a dedicated database: a misconfiguration must stop them, not wipe data.
        $database = (string) DB::connection()->getDatabaseName();
        if (DB::connection()->getDriverName() !== 'pgsql' || ! str_ends_with($database, '_test')) {
            throw new RuntimeException("Tests must run on a PostgreSQL database whose name ends with _test, not [{$database}].");
        }

        // No test may reach the network through Laravel's HTTP client (bank APIs in particular).
        Http::preventStrayRequests();
    }
}
