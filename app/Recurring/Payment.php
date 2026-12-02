<?php

namespace App\Recurring;

/**
 * A payment as the detection reads it in the register: a line of money going out, by its label key.
 */
final readonly class Payment
{
    /**
     * @param  string  $on  its day, as YYYY-MM-DD
     * @param  int  $cents  its amount as in the register: negative
     */
    public function __construct(public string $id, public string $key, public int $cents, public string $on, public bool $exceptional) {}
}
