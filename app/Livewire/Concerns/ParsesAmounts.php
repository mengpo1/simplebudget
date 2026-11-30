<?php

namespace App\Livewire\Concerns;

use App\Finance\Money;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Amounts typed in a form: converted exactly (App\Finance\Money), or refused on their field.
 */
trait ParsesAmounts
{
    private function cents(string $field, string $text): int
    {
        try {
            return Money::parse($text);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'Montant invalide : chiffres et deux décimales au plus, par exemple 1 234,56.']);
        }
    }

    /** An amount as it can be typed back into a field: "1 234,56", without the currency sign. */
    private function plain(int $cents): string
    {
        return str_replace("\u{00A0}€", '', Money::format($cents));
    }
}
