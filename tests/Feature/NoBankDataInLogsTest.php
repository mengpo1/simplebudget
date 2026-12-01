<?php

namespace Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\TestCase;

/**
 * No bank data in technical logs: a failing query is logged with its text and its error code,
 * never with its values nor with the message of the database, which quotes them.
 */
class NoBankDataInLogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_database_error_is_logged_without_the_values_of_the_query(): void
    {
        $records = new TestHandler;
        Log::swap(new Logger('test', [$records]));

        // A real failure of PostgreSQL, on a line that carries a label and an amount.
        try {
            DB::table('transactions')->insert([
                'id' => 'not-a-uuid-BUT-A-SECRET', 'account_id' => '11111111-1111-4111-8111-111111111111', 'amount_cents' => -123456,
                'booked_on' => '2026-02-03', 'label' => 'CB PHARMACIE DU SECRET', 'kind' => 'ordinary',
            ]);
            $this->fail('The query should have failed.');
        } catch (QueryException $failure) {
            $this->assertStringContainsString('CB PHARMACIE DU SECRET', $failure->getMessage(), 'The exception itself carries the values: this is what must not be logged.');
            $this->app->make(ExceptionHandler::class)->report($failure);
        }

        $this->assertCount(1, $records->getRecords());
        $logged = json_encode([$records->getRecords()[0]->message, $records->getRecords()[0]->context], JSON_THROW_ON_ERROR);
        foreach (['CB PHARMACIE DU SECRET', 'A-SECRET', '123456', '2026-02-03'] as $value) {
            $this->assertStringNotContainsString($value, $logged);
        }
        $this->assertStringContainsString('insert into', $logged);
        $this->assertStringContainsString('22P02', $logged);   // invalid text representation: enough to diagnose
    }
}
