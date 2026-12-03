<?php

namespace App\Livewire\Concerns;

use App\Households\Split;
use Illuminate\Validation\ValidationException;

/**
 * The shares of a split typed in a form: one percentage for each member of the household, read
 * exactly — digits, two decimals at most — into hundredths of a percent (App\Households\Split).
 *
 * A form names its fields after the members it lists ("m" and the identifier): only those of the
 * members of the moment are read, so that nobody else is ever named by what a browser sends.
 */
trait EntersShares
{
    /**
     * The shares a form starts from, as they are typed: those given when they list exactly these
     * members, equal shares otherwise — a proposal, written nowhere until the person says so.
     *
     * @param  list<int>  $members
     * @param  array<int, int>|null  $shares
     * @return array<string, string>
     */
    private function typedShares(array $members, ?array $shares = null): array
    {
        $listed = array_keys($shares ?? []);
        sort($listed);
        sort($members);
        $typed = [];
        foreach ($listed === $members && $shares !== null ? $shares : Split::equal($members) as $member => $share) {
            $typed["m{$member}"] = Split::plain($share);
        }

        return $typed;
    }

    /**
     * What was typed for one member, in hundredths of a percent; none when it is no percentage.
     */
    private function share(mixed $typed): ?int
    {
        $text = is_string($typed) ? str_replace([' ', "\u{00A0}", "\u{202F}", '%'], '', $typed) : '';
        if (preg_match('/^(\d{1,3})(?:[.,](\d{1,2}))?$/', $text, $read) !== 1) {
            return null;
        }

        return (int) $read[1] * 100 + (int) str_pad($read[2] ?? '', 2, '0');
    }

    /**
     * The share of each of these members, as typed, or the refusal of the field.
     *
     * @param  list<int>  $members
     * @return array<int, int> hundredths of a percent by identifier of member
     */
    private function readShares(string $field, mixed $typed, array $members): array
    {
        $shares = [];
        foreach ($members as $member) {
            $share = $this->share(is_array($typed) ? ($typed["m{$member}"] ?? null) : null);
            if ($share === null) {
                throw ValidationException::withMessages([$field => 'Part invalide : indiquez pour chaque membre un pourcentage de 0 à 100, avec deux décimales au plus — par exemple 33,34.']);
            }
            $shares[$member] = $share;
        }

        return $shares;
    }

    /**
     * The total of what is typed for these members, in hundredths of a percent; none while a field is no percentage.
     *
     * @param  list<int>  $members
     */
    private function typedTotal(mixed $typed, array $members): ?int
    {
        $total = 0;
        foreach ($members as $member) {
            $share = $this->share(is_array($typed) ? ($typed["m{$member}"] ?? null) : null);
            if ($share === null) {
                return null;
            }
            $total += $share;
        }

        return $total;
    }
}
