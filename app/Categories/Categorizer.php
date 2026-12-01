<?php

namespace App\Categories;

use App\Enums\CategoryKind;
use App\Enums\CategorySource;
use App\Models\Account;
use App\Models\Category;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The automatic category of a line: local, deterministic, and never certain where the facts are
 * not (docs/FINANCE.md R-18).
 *
 * (1) What people chose by hand for lines of the same label key going the same way — money out, or
 *     money in —, on accounts that every reader of this line's account sees: if those choices all
 *     name one category, that one; if they name several, none.
 * (2) Without any such choice, the category the local dictionary names, if it names one and the
 *     money goes the way of that category.
 *
 * Neither step ever decides alone that money received is a refund, nor that money paid is income
 * given back: a person says so once, by hand, and the lines going the same way then follow.
 *
 * Nothing is stored about what was learned: it is read from the lines themselves, each time, on
 * accounts chosen from the account of the line alone — never from who asks. A choice made on a
 * private account therefore teaches nothing to a joint account nor to anybody else.
 */
final class Categorizer
{
    /**
     * @param  list<array{0: string, 1: int}>  $lines  label key and amount in cents of lines of this account
     * @return list<array{0: ?string, 1: ?CategorySource}> for each line: category and where it comes from, or nothing
     */
    public static function forLines(Account $account, array $lines): array
    {
        $keys = array_values(array_unique(array_filter(array_column($lines, 0), fn (string $key) => $key !== '')));
        $chosen = [];
        foreach (array_chunk($keys, 1000) as $chunk) {
            // Choices that count: of lines still there, of an amount, and outside any confirmed transfer (R-17).
            $choices = DB::table('transactions')
                ->whereNull('deleted_at')
                ->where('category_source', CategorySource::Manual->value)
                ->where('amount_cents', '!=', 0)
                ->whereIn('label_key', $chunk)
                ->whereIn('account_id', self::accountsTeaching($account))
                ->where(fn (QueryBuilder $line) => $line->whereNull('transfer_id')
                    ->orWhereNotIn('transfer_id', DB::table('transfers')->whereNotNull('confirmed_at')->select('id')))
                ->distinct()->selectRaw('label_key, (amount_cents < 0) as going_out, category_id')->get();
            foreach ($choices as $choice) {
                $chosen[$choice->label_key][$choice->going_out ? 'out' : 'in'][] = $choice->category_id;
            }
        }

        // Common categories first: where a person has both, the dictionary names the common one.
        $usable = Category::withoutGlobalScope(VisibleToCurrentUser::class)->usableOn($account)->inService()
            ->orderByRaw('household_id is null')->get(['id', 'kind', 'code']);
        $byId = $usable->keyBy('id');
        $byCode = $usable->whereNotNull('code')->unique('code')->keyBy('code');

        $named = [];
        $answers = [];
        foreach ($lines as [$key, $amountCents]) {
            $way = $amountCents < 0 ? 'out' : 'in';
            if ($amountCents !== 0 && isset($chosen[$key][$way])) {
                $agreed = count($chosen[$key][$way]) === 1 && $byId->has($chosen[$key][$way][0]);
                $answers[] = $agreed ? [$chosen[$key][$way][0], CategorySource::Learned] : [null, null];

                continue;
            }
            $named[$key] ??= $key === '' ? false : (Dictionary::codeFor($key) ?? false);
            $category = $named[$key] === false ? null : $byCode->get($named[$key]);
            // A word names an expense for money going out, income for money coming in: the dictionary
            // never decides by itself that money received is a refund, nor the reverse.
            $fits = $category !== null && ($category->kind === CategoryKind::Expense ? $amountCents < 0 : $amountCents > 0);
            $answers[] = $fits ? [$category->id, CategorySource::Dictionary] : [null, null];
        }

        return $answers;
    }

    /**
     * Works out again the category of the lines the current user sees and nobody chose by hand —
     * those of one label key, after a choice was made for it, or all of them on request.
     *
     * Only what the current user sees is written: nobody changes the register of anybody else. And
     * after a choice, only where that choice teaches: made on private accounts alone, it writes
     * nothing on a joint account — not even a version that would tell its other members that
     * something was chosen elsewhere. The lines of a confirmed transfer are left alone: a category
     * there counts nowhere (R-17).
     *
     * @param  iterable<Account>|null  $chosenOn  the accounts of the lines a person just chose a category for; null on request, for every account
     * @return int how many lines changed
     */
    public static function recompute(?string $key = null, ?iterable $chosenOn = null): int
    {
        $jointToo = $chosenOn === null || collect($chosenOn)->contains(fn (Account $account) => $account->isJoint());
        $changed = 0;
        foreach (Account::query()->when(! $jointToo, fn ($accounts) => $accounts->whereNull('household_id'))->get() as $account) {
            Transaction::query()
                ->where('account_id', $account->id)
                ->ordinary()
                ->where(fn ($line) => $line->whereNull('category_source')->orWhere('category_source', '!=', CategorySource::Manual))
                ->when($key !== null, fn ($line) => $line->where('label_key', $key))
                ->chunkById(2000, function (Collection $lines) use ($account, &$changed) {
                    $wanted = self::forLines($account, $lines->map(fn (Transaction $line) => [$line->label_key, $line->amount_cents])->all());
                    $archived = Category::withoutGlobalScope(VisibleToCurrentUser::class)->whereNotNull('archived_at')
                        ->whereKey($lines->pluck('category_id')->filter()->unique()->all())->pluck('id')->flip();
                    $groups = [];
                    foreach ($lines->values() as $at => $line) {
                        [$category, $source] = $wanted[$at];
                        // Archiving a category changes nothing to the lines that carry it (R-17): the
                        // rules no longer give it to a line, and do not take it away from one.
                        if ($category === null && $line->category_id !== null && $archived->has($line->category_id)) {
                            continue;
                        }
                        if ($line->category_id !== $category || $line->category_source !== $source) {
                            $groups[($category ?? '').'|'.($source?->value ?? '')][] = $line;
                        }
                    }
                    foreach ($groups as $group => $members) {
                        [$category, $source] = explode('|', (string) $group);
                        $changed += Transaction::categoriseMany($members, $category === '' ? null : $category, CategorySource::tryFrom($source));
                    }
                });
        }

        return $changed;
    }

    /**
     * The accounts whose manual choices teach a line of this account: those that every reader of
     * this account sees. For a joint account, the joint accounts of its household; for a private
     * account, those and the private accounts of its owner.
     */
    private static function accountsTeaching(Account $account): QueryBuilder
    {
        $household = $account->household_id ?? User::query()->whereKey($account->owner_id)->value('household_id');

        return DB::table('accounts')->select('id')->where(function (QueryBuilder $accounts) use ($account, $household) {
            $accounts->whereRaw('1 = 0');
            if ($household !== null) {
                $accounts->orWhere('household_id', $household);
            }
            if (! $account->isJoint()) {
                $accounts->orWhere(fn (QueryBuilder $own) => $own->whereNull('household_id')->where('owner_id', $account->owner_id));
            }
        });
    }
}
