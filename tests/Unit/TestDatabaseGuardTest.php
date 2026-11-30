<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\TestCase as ApplicationTestCase;

/**
 * The guard that keeps tests away from any database that is not a dedicated test database.
 * It runs before the database is refreshed (see Tests\TestCase::setUpTraits).
 */
class TestDatabaseGuardTest extends TestCase
{
    public function test_a_dedicated_postgresql_test_database_is_accepted(): void
    {
        ApplicationTestCase::assertDedicatedTestDatabase('pgsql', 'simplebudget_test', false);

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function refusedSetups(): array
    {
        return [
            'development database' => ['pgsql', 'simplebudget', false],
            'name merely containing test' => ['pgsql', 'simplebudget_test_copy', false],
            'another engine' => ['sqlite', 'simplebudget_test', false],
            'cached configuration' => ['pgsql', 'simplebudget_test', true],
        ];
    }

    #[DataProvider('refusedSetups')]
    public function test_anything_else_is_refused(string $driver, string $database, bool $configurationIsCached): void
    {
        $this->expectException(RuntimeException::class);

        ApplicationTestCase::assertDedicatedTestDatabase($driver, $database, $configurationIsCached);
    }
}
