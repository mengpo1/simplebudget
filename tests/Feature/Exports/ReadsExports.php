<?php

namespace Tests\Feature\Exports;

use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * What the tests of the exports share: asking for a file as a signed-in person does, and reading it
 * as the browser receives it — the raw text of the download, not a structure built from it.
 */
trait ReadsExports
{
    /**
     * The export of the register asked by a person, as the database knows them now.
     *
     * @param  array<string, mixed>  $input  filters under the names of the address of the register, and "ids"
     */
    protected function ask(User $reader, string $format, array $input = []): TestResponse
    {
        return $this->actingAs($reader->refresh())->post(route('exports.transactions'), ['format' => $format] + $input);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected function csvFile(User $reader, array $input = []): string
    {
        return (string) $this->ask($reader, 'csv', $input)->assertOk()->streamedContent();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected function jsonFile(User $reader, array $input = []): string
    {
        return (string) $this->ask($reader, 'json', $input)->assertOk()->streamedContent();
    }

    /** Every financial record a person may see, as the file says it. */
    protected function everything(User $reader): string
    {
        return (string) $this->actingAs($reader->refresh())->post(route('exports.data'))->assertOk()->streamedContent();
    }

    /**
     * The identifiers of the lines of a CSV file, in its order: the first cell of each row after the header.
     *
     * @return list<string>
     */
    protected function csvIds(string $csv): array
    {
        preg_match_all('/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12});/m', $csv, $found);

        return $found[1];
    }

    /**
     * The identifiers of the lines of a JSON file, in its order.
     *
     * @return list<string>
     */
    protected function jsonIds(string $json): array
    {
        return array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR)['transactions'], 'id');
    }

    /**
     * Sorted, to compare two sets whatever their order.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    protected function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
