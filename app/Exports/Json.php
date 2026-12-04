<?php

namespace App\Exports;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The JSON files of the exports, written as they are read: one collection after the other, one
 * record after the other, never a whole file in memory. Their format is described in docs/EXPORTS.md.
 */
final class Json
{
    public const FORMAT = 'simplebudget-export';

    /** Raised only by a change that a reader of the earlier version would not survive; a new key changes nothing. */
    public const VERSION = 1;

    /** Text as it is: accents and slashes are not escaped. An amount is an integer, never anything else. */
    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * Opens the file: what it is, its version, what it holds and when it was made — then what is
     * said of the whole file, key by key.
     *
     * @param  'transactions'|'data'  $scope
     * @param  array<string, mixed>  $about
     */
    public static function open(string $scope, array $about = []): void
    {
        echo '{"format":'.self::encode(self::FORMAT).',"version":'.self::VERSION.',"scope":'.self::encode($scope).',"exported_at":'.self::encode(self::instant(CarbonImmutable::now()));
        foreach ($about as $key => $value) {
            echo ",\n".self::encode($key).':'.self::encode($value);
        }
    }

    /**
     * One collection: a record on each line of the file, written as it is read.
     *
     * @param  iterable<array<string, mixed>>  $records
     */
    public static function collection(string $key, iterable $records): void
    {
        echo ",\n".self::encode($key).':[';
        $separator = "\n";
        foreach ($records as $record) {
            echo $separator.self::encode($record);
            $separator = ",\n";
        }
        echo "\n]";
    }

    public static function close(): void
    {
        echo "\n}\n";
    }

    /**
     * A moment, in UTC (ISO 8601): "2026-06-15T10:00:00Z".
     */
    public static function instant(DateTimeInterface|string|null $at): ?string
    {
        return $at === null ? null : CarbonImmutable::parse($at)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * The decisions kept with a recurring expense, a loan or an asset, as their pages list them:
     * when, what, and the name of who decided — never the identifier of that person.
     *
     * @param  array<array-key, mixed>  $history
     * @return list<array{at: ?string, action: string, by: ?string}>
     */
    public static function decisions(array $history): array
    {
        $decisions = [];
        foreach ($history as $entry) {
            if (is_array($entry)) {
                $decisions[] = [
                    'at' => is_string($entry['at'] ?? null) ? self::instant($entry['at']) : null,
                    'action' => is_string($entry['action'] ?? null) ? $entry['action'] : '',
                    'by' => is_string($entry['name'] ?? null) ? $entry['name'] : null,
                ];
            }
        }

        return $decisions;
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, self::FLAGS);
    }
}
