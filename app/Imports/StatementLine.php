<?php

namespace App\Imports;

use Carbon\CarbonImmutable;

/**
 * One line read from a bank statement, before any matching: what the file says, converted exactly
 * or declared invalid. A date or an amount that cannot be read with certainty is never guessed:
 * the line carries an error instead (docs/FINANCE.md R-14).
 */
final readonly class StatementLine
{
    /**
     * @param  int  $position  rank of the line among the data lines of the file, from 1
     * @param  CarbonImmutable|null  $bookedOn  null when the date could not be read
     * @param  int|null  $amountCents  signed, positive = money in; null when the amount could not be read
     * @param  string  $label  the bank label, trimmed, spaces collapsed; may be empty
     * @param  string|null  $reference  the identifier given by the bank for this operation, when there is one
     * @param  array<string, string>  $raw  the fields of the line as they were in the file
     * @param  string|null  $error  why the line cannot be imported, in French; null when it can
     */
    public function __construct(
        public int $position,
        public ?CarbonImmutable $bookedOn,
        public ?int $amountCents,
        public string $label,
        public ?string $reference,
        public array $raw,
        public ?string $error = null,
    ) {}

    public function isValid(): bool
    {
        return $this->error === null && $this->bookedOn !== null && $this->amountCents !== null;
    }
}
