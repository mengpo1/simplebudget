<?php

namespace App\Recurring;

use App\Enums\AlertState;
use App\Enums\AlertType;
use App\Enums\Frequency;
use App\Enums\RecurrenceState;
use App\Models\Account;
use App\Models\Alert;
use App\Models\Recurrence;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Works out, for one account at a time, the recurring expenses to propose and the alerts to raise
 * (docs/FINANCE.md R-22, R-24, R-26, R-27): local, deterministic, and explained by the figures it
 * keeps with each alert.
 *
 * Everything is read from the lines of the account alone, the same whoever asks: a recurring
 * expense or an alert of a joint account owes nothing to any private account, and the other way
 * round. Nothing here decides: a recurring expense found is a proposal, an alert is a question.
 * What a person decided — a confirmation, a refusal, an alert dealt with — is never undone here;
 * only proposals and open alerts that the lines no longer support go away.
 *
 * It runs when the register of an account has changed (Account::detection_due) and its results
 * are about to be shown, after an import, or on request — never on each display.
 */
final class Detector
{
    /** Alerts are about what happened in the last days: importing years of history raises none for the past. */
    public const ALERT_DAYS = 90;

    /** A payment is compared with those of the same label over the year before it. */
    private const HABIT_DAYS = 365;

    /**
     * The register of these accounts changed: their recurring expenses and alerts are to be worked out again.
     *
     * @param  array<int, string|null>  $accountIds
     */
    public static function due(array $accountIds): void
    {
        $ids = array_values(array_unique(array_filter($accountIds)));
        if ($ids !== []) {
            DB::table('accounts')->whereIn('id', $ids)->where('detection_due', false)->update(['detection_due' => true]);
        }
    }

    /**
     * Works out again what is due among the accounts the current user sees — all of them on request.
     *
     * @return int how many accounts were worked out
     */
    public static function refreshVisible(bool $all = false, ?CarbonImmutable $today = null): int
    {
        $accounts = Account::query()->when(! $all, fn ($query) => $query->where('detection_due', true))->orderBy('id')->get();
        $accounts->each(fn (Account $account) => self::refresh($account, $today));

        return $accounts->count();
    }

    public static function refresh(Account $account, ?CarbonImmutable $today = null): void
    {
        $today ??= CarbonImmutable::today();

        DB::transaction(function () use ($account, $today) {
            // One at a time for an account: two readers asking at once work out the same thing, once each.
            DB::table('accounts')->where('id', $account->id)->lockForUpdate()->value('id');

            $payments = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)
                ->where('account_id', $account->id)->where('amount_cents', '<', 0)->where('label_key', '!=', '')->ordinary()
                ->orderBy('booked_on')->orderBy('created_at')->orderBy('id')->toBase()
                ->get(['id', 'label_key', 'amount_cents', 'booked_on', 'exceptional'])
                ->map(fn (stdClass $line) => (object) ['id' => $line->id, 'key' => $line->label_key, 'cents' => (int) $line->amount_cents, 'on' => substr((string) $line->booked_on, 0, 10), 'exceptional' => (bool) $line->exceptional])
                ->groupBy('key');
            $recurrences = Recurrence::withoutGlobalScope(VisibleToCurrentUser::class)->where('account_id', $account->id)->get()->groupBy('label_key');
            $since = $today->subDays(self::ALERT_DAYS)->toDateString();
            $standing = [];   // the fingerprints of the alerts the lines support today

            foreach ($payments as $key => $ofLabel) {
                $known = $recurrences->get($key, collect());
                $standing = [...$standing, ...self::propose($account, (string) $key, $ofLabel, $known, $today)];
                $raised = self::watchPrices($account, $ofLabel, $known->where('state', RecurrenceState::Confirmed), $since);
                $standing = [...$standing, ...array_keys($raised), ...self::watchPayments($account, $ofLabel, $since, array_values($raised))];
            }
            // A proposal whose label has no payment left has nothing to stand on.
            Recurrence::withoutGlobalScope(VisibleToCurrentUser::class)->where('account_id', $account->id)->where('state', RecurrenceState::Proposed)
                ->whereNotIn('label_key', $payments->keys()->all())->delete();
            $standing = [...$standing, ...self::watchCategories($account, $today, $since)];

            // Open alerts about recent facts that the lines no longer support go away; older ones wait for a person.
            DB::table('alerts')->where('account_id', $account->id)->where('state', AlertState::Open->value)
                ->whereIn('type', [AlertType::PriceIncrease->value, AlertType::UnusualPayment->value, AlertType::CategoryIncrease->value])
                ->where('occurred_on', '>=', $since)->whereNotIn('fingerprint', $standing)->delete();

            DB::table('accounts')->where('id', $account->id)->update(['detection_due' => false]);
        });
    }

    /**
     * Proposes the recurring expenses of one label that nobody decided about yet, and withdraws the
     * proposals its payments no longer support (R-22).
     *
     * The payments of the label that no decided recurring expense holds are read together first:
     * if their latest ones follow one frequency, the label is one recurring expense. Otherwise the
     * payments of exactly the same amount are read apart: a label may carry a subscription among
     * other purchases, or several subscriptions.
     *
     * @param  Collection<int, stdClass>  $payments  of one label, oldest first
     * @param  Collection<int, Recurrence>  $known  the recurring expenses of that label
     * @return list<string> fingerprints of the alerts that stand
     */
    private static function propose(Account $account, string $key, Collection $payments, Collection $known, CarbonImmutable $today): array
    {
        [$proposed, $decided] = $known->partition(fn (Recurrence $recurrence) => $recurrence->state === RecurrenceState::Proposed);
        $found = [];   // '' for the whole label, or the amount that tells its payments apart => [frequency, payments]
        if (! $decided->contains(fn (Recurrence $recurrence) => $recurrence->amount_cents === null)) {
            $free = $payments->reject(fn (stdClass $line) => $decided->contains(fn (Recurrence $recurrence) => Patterns::about($line->cents, (int) $recurrence->amount_cents)))->values();
            $whole = $decided->isEmpty() ? self::rhythm($free, $today) : null;
            if ($whole !== null) {
                $found[''] = $whole;
            } else {
                foreach ($free->groupBy('cents') as $cents => $same) {
                    if (($apart = self::rhythm($same->values(), $today)) !== null) {
                        $found[(string) $cents] = $apart;
                    }
                }
            }
        }

        $standing = [];
        foreach ($found as $amount => [$frequency, $following]) {
            $recurrence = $proposed->first(fn (Recurrence $each) => (string) ($each->amount_cents ?? '') === (string) $amount);
            $steady = Patterns::steady($following->pluck('cents')->all());
            if ($recurrence === null) {
                $recurrence = new Recurrence(['name' => Str::title(Str::lower($key)), 'frequency' => $frequency, 'subscription' => $steady && $frequency !== Frequency::Weekly]);
                $recurrence->forceFill(['account_id' => $account->id, 'label_key' => $key, 'amount_cents' => $amount === '' ? null : (int) $amount, 'state' => RecurrenceState::Proposed, 'origin' => 'detected'])->save();
            } elseif ($recurrence->frequency !== $frequency) {
                $recurrence->forceFill(['frequency' => $frequency])->save();
            }
            $last = $following->last();
            self::raise($account, $recurrence->subscription ? AlertType::Subscription : AlertType::Recurrence, 'recurrence:'.$recurrence->id, $last->on, $last->cents, [
                'name' => $recurrence->name, 'frequency' => $frequency->value, 'payments' => $following->count(), 'steady' => $steady,
            ], recurrenceId: $recurrence->id);
            $standing[] = 'recurrence:'.$recurrence->id;
        }
        $proposed->reject(fn (Recurrence $each) => array_key_exists((string) ($each->amount_cents ?? ''), $found))->each->delete();

        return $standing;
    }

    /**
     * The frequency the latest of these payments follow, when it is worth proposing: enough
     * payments in a row (Patterns::frequency), still running — the last one is not older than two
     * periods —, and, from two payments only, of about the same amount.
     *
     * @param  Collection<int, stdClass>  $payments
     * @return array{0: Frequency, 1: Collection<int, stdClass>}|null the frequency and the payments that follow it
     */
    private static function rhythm(Collection $payments, CarbonImmutable $today): ?array
    {
        $found = Patterns::frequency($payments->pluck('on')->all());
        if ($found === null) {
            return null;
        }
        [$frequency, $count] = $found;
        $following = $payments->slice(-$count)->values();
        $stale = Patterns::gap($following->last()->on, $today->toDateString()) > 2 * $frequency->window()[1] && $following->last()->on < $today->toDateString();
        $thin = $count === 2 && ! Patterns::about($following[0]->cents, $following[1]->cents);

        return $stale || $thin ? null : [$frequency, $following];
    }

    /**
     * Raises an alert when the established price of a followed recurring expense went up lately (R-24).
     *
     * @param  Collection<int, stdClass>  $payments  of one label
     * @param  Collection<int, Recurrence>  $followed
     * @return array<string, string> fingerprint of each alert that stands => the line it is about
     */
    private static function watchPrices(Account $account, Collection $payments, Collection $followed, string $since): array
    {
        $raised = [];
        foreach ($followed as $recurrence) {
            $own = $payments->filter(fn (stdClass $line) => $recurrence->amount_cents === null || Patterns::about($line->cents, $recurrence->amount_cents))->values();
            $changes = Patterns::priceChanges($own->map(fn (stdClass $line) => [$line->on, $line->cents, $line->id])->all());
            $latest = end($changes);
            // Paying more is a lower amount in the register: lines of money going out are negative.
            if ($latest === false || $latest['to'] >= $latest['from'] || $latest['lasting'] === false || $latest['on'] < $since) {
                continue;
            }
            [$old, $new] = [-$latest['from'], -$latest['to']];
            $fingerprint = 'price:'.$recurrence->id.':'.$latest['id'];
            self::raise($account, AlertType::PriceIncrease, $fingerprint, $latest['on'], $latest['to'], [
                'name' => $recurrence->name, 'from' => $old, 'to' => $new,
                'monthly' => $recurrence->frequency->monthlyEquivalent($new) - $recurrence->frequency->monthlyEquivalent($old),
                'yearly' => $recurrence->frequency->yearlyEquivalent($new - $old),
            ], recurrenceId: $recurrence->id, transactionId: $latest['id']);
            $raised[$fingerprint] = $latest['id'];
        }

        return $raised;
    }

    /**
     * Raises an alert for each recent payment that is unusually high beside the earlier ones of
     * its label (Patterns::unusual). An expense said to be exceptional is no habit: it is neither
     * compared nor compared with (R-25).
     *
     * @param  Collection<int, stdClass>  $payments  of one label, oldest first
     * @param  list<string>  $alreadyAbout  lines a price alert is about: one fact, one alert
     * @return list<string> fingerprints of the alerts that stand
     */
    private static function watchPayments(Account $account, Collection $payments, string $since, array $alreadyAbout): array
    {
        $standing = [];
        $ordinary = $payments->reject(fn (stdClass $line) => $line->exceptional)->values();
        foreach ($ordinary as $at => $line) {
            if ($line->on < $since || in_array($line->id, $alreadyAbout, true)) {
                continue;
            }
            $from = CarbonImmutable::parse($line->on)->subDays(self::HABIT_DAYS)->toDateString();
            $earlier = $ordinary->take($at)->filter(fn (stdClass $before) => $before->on >= $from)->map(fn (stdClass $before) => -$before->cents)->values()->all();
            $beside = Patterns::unusual(-$line->cents, $earlier);
            if ($beside !== null) {
                self::raise($account, AlertType::UnusualPayment, 'unusual:'.$line->id, $line->on, $line->cents, $beside, transactionId: $line->id);
                $standing[] = 'unusual:'.$line->id;
            }
        }

        return $standing;
    }

    /**
     * Raises an alert for each category whose spending on this account, in a month that ended
     * lately, stands well above the six months before it (Patterns::increase) — those of them in
     * which the category was used, from the first whole month the account has data for.
     * Sub-categories count with their category; refunds are deducted; expenses said to be
     * exceptional are left out on both sides (R-25).
     *
     * @return list<string> fingerprints of the alerts that stand
     */
    private static function watchCategories(Account $account, CarbonImmutable $today, string $since): array
    {
        $oldest = DB::table('transactions')->where('account_id', $account->id)->whereNull('deleted_at')->min('booked_on');
        $starts = array_filter([$account->opening_balance_on?->toDateString(), $oldest === null ? null : substr((string) $oldest, 0, 10)]);
        if ($starts === []) {
            return [];
        }
        $knownFrom = min($starts);
        $latest = $today->startOfMonth()->subMonthNoOverflow();

        $standing = [];
        for ($month = $latest; $month->endOfMonth()->toDateString() >= $since; $month = $month->subMonthNoOverflow()) {
            $first = $month->subMonthsNoOverflow(Patterns::CATEGORY_MONTHS);
            $sums = Transaction::withoutGlobalScope(VisibleToCurrentUser::class)->where('transactions.account_id', $account->id)->ordinary()
                ->where('transactions.exceptional', false)->whereBetween('transactions.booked_on', [$first->toDateString(), $month->endOfMonth()->toDateString()])
                ->join('categories', 'categories.id', '=', 'transactions.category_id')->where('categories.kind', 'expense')->toBase()
                ->selectRaw("coalesce(categories.parent_id, categories.id) as category, to_char(transactions.booked_on, 'YYYY-MM') as month, sum(transactions.amount_cents) as total")
                ->groupByRaw('1, 2')->get()->groupBy('category');

            foreach ($sums as $category => $byMonth) {
                $spent = fn (CarbonImmutable $of): int => max(0, -(int) ($byMonth->firstWhere('month', $of->format('Y-m'))->total ?? 0));
                $earlier = [];
                for ($before = $first; $before->lessThan($month); $before = $before->addMonthNoOverflow()) {
                    // A habit is read in the months when the category was used: a month of nothing is no level to compare with.
                    if ($before->toDateString() >= $knownFrom && $spent($before) > 0) {
                        $earlier[] = $spent($before);
                    }
                }
                $median = Patterns::increase($spent($month), $earlier);
                if ($median !== null) {
                    $fingerprint = 'category:'.$account->id.':'.$category.':'.$month->format('Y-m');
                    self::raise($account, AlertType::CategoryIncrease, $fingerprint, $month->endOfMonth()->toDateString(), -$spent($month), [
                        'month' => $month->format('Y-m'), 'median' => $median, 'months' => count($earlier),
                    ], categoryId: (string) $category);
                    $standing[] = $fingerprint;
                }
            }
        }

        return $standing;
    }

    /**
     * Writes an alert unless one already stands for the same fact, whatever a person made of it.
     *
     * @param  array<string, mixed>  $details
     */
    private static function raise(Account $account, AlertType $type, string $fingerprint, string $on, int $cents, array $details, ?string $recurrenceId = null, ?string $transactionId = null, ?string $categoryId = null): void
    {
        $now = CarbonImmutable::now();
        DB::table('alerts')->insertOrIgnore([
            'id' => (new Alert)->newUniqueId(), 'account_id' => $account->id, 'type' => $type->value, 'fingerprint' => $fingerprint,
            'recurrence_id' => $recurrenceId, 'transaction_id' => $transactionId, 'category_id' => $categoryId,
            'occurred_on' => $on, 'amount_cents' => $cents, 'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'state' => AlertState::Open->value, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
