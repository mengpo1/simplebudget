<?php

namespace App\Recurring;

use App\Enums\RecurrenceState;
use App\Models\Account;
use App\Models\Category;
use App\Models\Recurrence;
use App\Models\Transaction;
use Carbon\CarbonImmutable;

/**
 * What the screens show of the recurring expenses a reader sees (docs/FINANCE.md R-22, R-24): for
 * each, read from its payments in the register — the latest one, whether it still seems to run,
 * what it really cost over the last twelve months, and what one payment comes to over a month and
 * a year. Those two are equivalents worked out from the last amount paid and the frequency: neither
 * a payment nor a forecast, and shown as such.
 */
final class Overview
{
    /**
     * One row for each recurring expense: recurrence, count of payments, last_on and last (the
     * latest payment: day and amount), standing (active, uncertain or ended), steady (whether its
     * amounts are about the same), monthly and yearly (equivalents), paid (over the last twelve
     * months), category (of the latest payment, when the reader sees it) and changes (of an
     * established price). Amounts are positive numbers of cents; most recently paid first.
     *
     * A line dated after today is not a payment yet: nothing here reads it before its day.
     *
     * @param  iterable<Account>|null  $accounts  those of these accounts the current user sees; null for all of them
     * @param  bool  $subscriptionsOnly  only the subscriptions that are followed: what a summary needs
     * @return list<array<string, mixed>>
     */
    public static function of(?iterable $accounts, CarbonImmutable $today, bool $subscriptionsOnly = false): array
    {
        $recurrences = Recurrence::query()->with('account')
            ->when($accounts !== null, fn ($query) => $query->whereIn('account_id', collect($accounts)->map(fn (Account $account) => $account->id)->all()))
            ->when($subscriptionsOnly, fn ($query) => $query->where('state', RecurrenceState::Confirmed)->where('subscription', true))
            ->get();
        $since = $today->subYearNoOverflow()->toDateString();

        $rows = $recurrences->map(function (Recurrence $recurrence) use ($today, $since) {
            $payments = $recurrence->payments()->where('transactions.booked_on', '<=', $today->toDateString())
                ->get(['transactions.id', 'transactions.amount_cents', 'transactions.booked_on', 'transactions.category_id']);
            $last = $payments->last();
            $amounts = $payments->map(fn (Transaction $line) => $line->amount_cents)->all();

            return [
                'recurrence' => $recurrence,
                'count' => $payments->count(),
                'last_on' => $last?->booked_on->toDateString(),
                'last' => $last === null ? null : -$last->amount_cents,
                'standing' => $recurrence->standing($last?->booked_on->toDateString(), $today),
                'steady' => $amounts !== [] && Patterns::steady($amounts),
                'monthly' => $last === null ? null : $recurrence->frequency->monthlyEquivalent(-$last->amount_cents),
                'yearly' => $last === null ? null : $recurrence->frequency->yearlyEquivalent(-$last->amount_cents),
                // What it really took over the twelve months that end today.
                'paid' => -(int) $payments->filter(fn (Transaction $line) => $line->booked_on->toDateString() > $since)->sum('amount_cents'),
                'category_id' => $last?->category_id,
                'changes' => Patterns::priceChanges($payments->map(fn (Transaction $line) => [$line->booked_on->toDateString(), $line->amount_cents, $line->id])->all()),
            ];
        });
        // The category of the latest payment, when the reader sees it.
        $categories = Category::query()->with('parent')->whereKey($rows->pluck('category_id')->filter()->unique()->all())->get()->keyBy('id');

        return $rows->map(function (array $row) use ($categories) {
            $row['category'] = $row['category_id'] === null ? null : $categories->get($row['category_id']);
            unset($row['category_id']);

            return $row;
        })->sortBy([fn (array $a, array $b) => ($b['last_on'] ?? '') <=> ($a['last_on'] ?? ''), fn (array $a, array $b) => strcmp($a['recurrence']->name, $b['recurrence']->name)])->values()->all();
    }
}
