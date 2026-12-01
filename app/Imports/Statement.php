<?php

namespace App\Imports;

use Carbon\CarbonImmutable;

/**
 * A bank statement as read from one file, whatever its format: the single input of the import
 * engine. A future bank connection will build the same object from an API answer.
 */
final readonly class Statement
{
    /**
     * @param  list<StatementLine>  $lines  in the order of the file
     * @param  int|null  $balanceCents  the balance the statement gives, when it gives one
     * @param  CarbonImmutable|null  $balanceOn  the day of that balance
     */
    public function __construct(
        public array $lines,
        public ?int $balanceCents = null,
        public ?CarbonImmutable $balanceOn = null,
    ) {}
}
