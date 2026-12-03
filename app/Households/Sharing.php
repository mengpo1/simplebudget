<?php

namespace App\Households;

use App\Enums\CategoryKind;
use App\Enums\SplitKeyReason;
use App\Finance\Analysis;
use App\Finance\Period;
use App\Models\Account;
use App\Models\SplitKey;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;

/**
 * How the common expenses of the household of the reader are split between its members (DF-017,
 * DF-027, AD-024, D): which lines are split, by which key, and what that makes for each member.
 *
 * Nothing is stored and nothing is written here. Every figure is worked out again, each time, from
 * the register, the keys of the household and the splits given by hand, by queries that go through
 * the visibility filter. A split is neither a line, nor a transfer, nor a debt between members: no
 * balance moves, and no total of App\Finance reads any of this.
 *
 * **What is split** (D1): the lines of the joint accounts of the household that count as expenses
 * (R-19) — effective ordinary lines outside any certain transfer, in a category of expenses,
 * refunds included, or without category and negative. Never income, a transfer, an adjustment, a
 * line of zero, a line removed or dated after today — and never a line of a private account.
 * On a joint account every member reads the same nature: its categories are common.
 *
 * **By which key** (D2): the split a person gave the line, when one stands; otherwise the key in
 * force on the day the bank booked it. Without either — before the first key, or after a key was
 * closed (D4) — the line is **unsplit**: counted and summed apart, never taken for a part of zero.
 *
 * What is read here is the same for every member of the household, but for two figures that are
 * the reader's own: what they spent from their private accounts, and the total that adds their
 * part of the common expenses to it. Nobody else reads those, and no common figure holds them.
 */
final class Sharing
{
    /**
     * The household of the reader; none for a person who belongs to none, and for nobody.
     */
    public static function household(): ?int
    {
        $reader = Auth::user();

        return $reader instanceof User ? $reader->household_id : null;
    }

    /**
     * The members of the household of the reader, in the order of their identifiers: the order
     * that settles equal remainders (App\Households\Split).
     *
     * @return Collection<int, User>
     */
    public static function members(): Collection
    {
        $household = self::household();

        return $household === null ? new Collection : User::query()->where('household_id', $household)->orderBy('id')->get();
    }

    /**
     * @return list<int> the identifiers of the members of the household of the reader, in their order
     */
    public static function memberIds(): array
    {
        return self::members()->map(fn (User $member) => $member->id)->values()->all();
    }

    /**
     * Narrows lines to those that are split (D1): the one rule every figure, list, filter and write
     * of a split reads the register through.
     *
     * @param  Builder<Transaction>  $lines
     * @return Builder<Transaction>
     */
    public static function among(Builder $lines): Builder
    {
        $household = self::household();
        if ($household === null) {
            return $lines->whereRaw('1 = 0');
        }

        return $lines->effective()->countedAs(CategoryKind::Expense)
            ->whereNull('transactions.deleted_at')
            ->whereIn('transactions.account_id', Account::query()->where('accounts.household_id', $household)->select('accounts.id'));
    }

    /**
     * The lines that are split, between two days when they are given.
     *
     * @return Builder<Transaction>
     */
    public static function eligible(?CarbonImmutable $from = null, ?CarbonImmutable $to = null): Builder
    {
        $lines = self::among(Transaction::query());
        if ($from !== null) {
            $lines->where('transactions.booked_on', '>=', $from->toDateString());
        }
        if ($to !== null) {
            $lines->where('transactions.booked_on', '<=', $to->toDateString());
        }

        return $lines;
    }

    /**
     * Narrows lines to those that are split by hand.
     *
     * @param  Builder<Transaction>  $lines
     * @return Builder<Transaction>
     */
    public static function corrected(Builder $lines): Builder
    {
        return self::among($lines)->whereIn('transactions.id', self::byHand());
    }

    /**
     * Narrows lines to those that should be split and are not: no split by hand, and no key in
     * force on their day — none yet, or one that was closed.
     *
     * @param  Builder<Transaction>  $lines
     * @return Builder<Transaction>
     */
    public static function unassigned(Builder $lines): Builder
    {
        $reason = self::inForce()->select('split_keys.reason');

        return self::among($lines)->whereNotIn('transactions.id', self::byHand())
            ->whereRaw("coalesce(({$reason->toSql()}), '') <> ?", [...$reason->getBindings(), SplitKeyReason::Defined->value]);
    }

    /**
     * The split of each of the lines given: the amount, the part of each member — none when the
     * line is unsplit —, and where it comes from: the split given by hand when one stands, the
     * entry in force on its day otherwise (a key, the closing of one, or none).
     *
     * @param  Builder<Transaction>  $lines  lines that are split (among())
     * @return array<string, array{cents: int, parts: ?array<int, int>, key: ?SplitKey, correction: ?TransactionSplit}> by identifier of line
     */
    public static function splits(Builder $lines): array
    {
        $rows = $lines->toBase()
            ->select(['transactions.id', 'transactions.amount_cents'])
            ->selectSub(self::inForce()->select('split_keys.id'), 'key_id')
            ->selectSub(TransactionSplit::query()->standing()->toBase()->whereColumn('transaction_splits.transaction_id', 'transactions.id')->select('transaction_splits.id'), 'correction_id')
            ->get();
        $keys = SplitKey::query()->with('shares')->whereKey($rows->pluck('key_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $corrections = TransactionSplit::query()->with(['shares', 'author'])->whereKey($rows->pluck('correction_id')->filter()->values()->all())->get()->keyBy('id');

        $splits = [];
        foreach ($rows as $row) {
            $key = $row->key_id === null ? null : $keys->get($row->key_id);
            $correction = $row->correction_id === null ? null : $corrections->get($row->correction_id);
            $shares = match (true) {
                $correction !== null => $correction->byMember(),
                $key !== null && ! $key->isClosing() => $key->byMember(),
                default => null,
            };
            $splits[(string) $row->id] = [
                'cents' => (int) $row->amount_cents,
                'parts' => $shares === null ? null : Split::parts((int) $row->amount_cents, $shares),
                'key' => $key,
                'correction' => $correction,
            ];
        }

        return $splits;
    }

    /**
     * The common expenses of a period, member by member: the part of each — of who left since as
     * well: no past part is shared out again —, the part of the reader, what is split in all, what
     * is not, and the lines split by hand. None for a reader without household.
     *
     * Amounts are signed as in the register: an expense is negative, a refund positive. The parts
     * of all the members and what is unsplit add up to the common expenses of the period.
     *
     * @return array{members: list<array{id: int, name: string, current: bool, cents: int}>, own: int, assigned: int, unassigned: array{lines: int, cents: int}, corrected: list<array{line: Transaction, correction: TransactionSplit, parts: array<int, int>}>}|null
     */
    public static function shares(Period $period): ?array
    {
        $reader = Auth::user();
        if (! $reader instanceof User || $reader->household_id === null) {
            return null;
        }

        [$sums, $unassigned, $byHand] = [[], ['lines' => 0, 'cents' => 0], []];
        foreach (self::splits(self::eligible($period->from, $period->to)) as $id => $split) {
            if ($split['parts'] === null) {
                $unassigned = ['lines' => $unassigned['lines'] + 1, 'cents' => $unassigned['cents'] + $split['cents']];

                continue;
            }
            foreach ($split['parts'] as $member => $part) {
                $sums[$member] = ($sums[$member] ?? 0) + $part;
            }
            if ($split['correction'] !== null) {
                $byHand[$id] = ['correction' => $split['correction'], 'parts' => $split['parts']];
            }
        }

        return [
            'members' => array_map(fn (array $person) => $person + ['cents' => $sums[$person['id']] ?? 0], self::people(array_keys($sums))),
            'own' => $sums[$reader->id] ?? 0,
            'assigned' => array_sum($sums),
            'unassigned' => $unassigned,
            'corrected' => Transaction::query()->with('account')->whereKey(array_keys($byHand))->orderBy('booked_on')->orderBy('created_at')->orderBy('id')->get()
                ->map(fn (Transaction $line) => ['line' => $line] + $byHand[$line->id])->values()->all(),
        ];
    }

    /**
     * What a member reads beside the bank analyses, for a period (D7) — and none of the three
     * indicators (R-20), which this neither reads nor changes:
     * - private: the expenses of the private accounts of the reader (Analysis::totals);
     * - common: the expenses of the joint accounts of the household, whole (same source);
     * - own: the part of the reader in the common expenses that are split;
     * - total: private + own — what the reader spent once the common expenses are split;
     * - unassigned: the common expenses that are not split, counted and summed, never a part of zero.
     *
     * The private figure and the total are the reader's alone. None for a reader without household.
     *
     * @return array{members: list<array{id: int, name: string, current: bool, cents: int}>, own: int, assigned: int, unassigned: array{lines: int, cents: int}, corrected: list<array{line: Transaction, correction: TransactionSplit, parts: array<int, int>}>, private: int, common: int, total: int}|null
     */
    public static function reading(Period $period): ?array
    {
        $reader = Auth::user();
        $shares = self::shares($period);
        if (! $reader instanceof User || $shares === null) {
            return null;
        }
        $private = Analysis::totals($period, Account::query()->whereNull('accounts.household_id')->where('accounts.owner_id', $reader->id)->get())['expense'];

        return $shares + [
            'private' => $private,
            'common' => Analysis::totals($period, Account::query()->where('accounts.household_id', $reader->household_id)->get())['expense'],
            'total' => $private + $shares['own'],
        ];
    }

    /**
     * What defining a key from a day on would change (D2): the lines that would take it — those
     * that are split, booked from that day until the day before the next entry of the household,
     * but for the lines split by hand —, their number and their sum, how many of them are unsplit
     * today, and the part of each member before and after. Who left since is listed with what the
     * keys of the time gave them: the new key lists the members of today, and shares these lines
     * out between them alone.
     *
     * Nothing is written. The token names exactly what is said here — the parts after as well as
     * the parts before: lines corrected in between may keep their number and their sum and still be
     * shared out otherwise —: a key that changes the split of lines is written only with the token
     * of what its author read (SplitKey::define()).
     *
     * @param  array<int, int>  $shares  hundredths of a percent by identifier of member
     * @return array{from: CarbonImmutable, until: ?CarbonImmutable, lines: int, cents: int, unassigned: array{lines: int, cents: int}, members: list<array{id: int, name: string, current: bool, before: int, after: int}>, token: string}
     */
    public static function consequences(CarbonImmutable $startsOn, array $shares): array
    {
        if (self::household() === null) {
            throw new DomainException(SplitKey::NO_HOUSEHOLD);
        }
        Split::check($shares, self::memberIds());
        ksort($shares);

        $next = SplitKey::query()->standing()->where('starts_on', '>', $startsOn->toDateString())->min('starts_on');
        $until = $next === null ? null : CarbonImmutable::parse((string) $next)->startOfDay()->subDay();

        [$before, $after, $cents, $unassigned] = [[], [], 0, ['lines' => 0, 'cents' => 0]];
        $splits = self::splits(self::eligible($startsOn, $until)->whereNotIn('transactions.id', self::byHand()));
        foreach ($splits as $split) {
            $cents += $split['cents'];
            foreach (Split::parts($split['cents'], $shares) as $member => $part) {
                $after[$member] = ($after[$member] ?? 0) + $part;
            }
            if ($split['parts'] === null) {
                $unassigned = ['lines' => $unassigned['lines'] + 1, 'cents' => $unassigned['cents'] + $split['cents']];

                continue;
            }
            foreach ($split['parts'] as $member => $part) {
                $before[$member] = ($before[$member] ?? 0) + $part;
            }
        }
        ksort($before);
        ksort($after);

        return [
            'from' => $startsOn,
            'until' => $until,
            'lines' => count($splits),
            'cents' => $cents,
            'unassigned' => $unassigned,
            'members' => array_map(fn (array $person) => $person + ['before' => $before[$person['id']] ?? 0, 'after' => $after[$person['id']] ?? 0], self::people(array_keys($before))),
            'token' => hash('sha256', (string) json_encode([$startsOn->toDateString(), $until?->toDateString(), $shares, count($splits), $cents, $unassigned, $before, $after])),
        ];
    }

    /**
     * The members of the household of the reader, then the people named who are not: former
     * members, whose name stays with what the keys of their time gave them.
     *
     * @param  list<int>  $named
     * @return list<array{id: int, name: string, current: bool}>
     */
    private static function people(array $named): array
    {
        $current = self::members();
        $former = User::query()->whereKey(array_values(array_diff($named, $current->map(fn (User $member) => $member->id)->all())))->orderBy('id')->get();

        return [
            ...$current->map(fn (User $member) => ['id' => $member->id, 'name' => $member->name, 'current' => true])->values()->all(),
            ...$former->map(fn (User $member) => ['id' => $member->id, 'name' => $member->name, 'current' => false])->values()->all(),
        ];
    }

    /**
     * The entry in force on the day of the line at hand: of the keys the reader sees, the one that
     * stands with the latest first day not after that day.
     */
    private static function inForce(): QueryBuilder
    {
        return SplitKey::query()->standing()->toBase()
            ->whereColumn('split_keys.starts_on', '<=', 'transactions.booked_on')
            ->orderByDesc('split_keys.starts_on')->limit(1);
    }

    /**
     * The lines that have a split given by hand, among those the reader sees.
     */
    private static function byHand(): QueryBuilder
    {
        return TransactionSplit::query()->standing()->toBase()->select('transaction_splits.transaction_id');
    }
}
