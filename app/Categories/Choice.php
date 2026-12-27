<?php

namespace App\Categories;

use App\Enums\CategoryKind;
use App\Enums\CategorySource;
use App\Models\Category;
use App\Models\Scopes\VisibleToCurrentUser;
use App\Models\Transaction;
use DomainException;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use PDOException;
use stdClass;

/**
 * A category chosen by hand on a screen — for one line, for the lines ticked, for a group of the lines to
 * classify, or with a line being entered —, told before it is made and once made (docs/FINANCE.md R-18;
 * DESIGN.md §4.2; AD-034).
 *
 * The rules are not worked out a second time here: the choice is made as Transaction::choose() makes it, and
 * what it did to the lines is looked at — the lines of these labels the reader sees, before and after. To tell
 * it beforehand, the choice is made and undone (trying()): the rules that will run are the ones that count, so
 * what is told is what is done, and nothing is written.
 *
 * What a choice does to the lines that were not chosen is one of three things, never added up: they take the
 * category; they are classified otherwise or left without a category — two different choices made by hand for
 * one label teach nothing, and the lines that had learnt the first one lose it —; or they keep their category,
 * which they now hold from this choice and no longer from the dictionary.
 *
 * A category chosen says how a line counts, whatever the sign of its amount (R-19). Of the lines chosen, those
 * that will not count as their amount says are counted apart, each for what it becomes: money received under a
 * category of expenses is a refund, money paid under a category of income makes that income smaller, and a nil
 * amount counts nowhere. So are the other lines that take the category and count that way. That is told with the
 * rest, before the choice is validated.
 *
 * A choice made by hand that is taken back is given back to the rules, which give an archived category to no line
 * (R-17): lines that lose such a category that way are counted too, and told before it is done.
 */
final class Choice
{
    /**
     * Three counts, when there is nothing to count. Of the other lines a choice changes: how many take the category,
     * how many are classified otherwise or left without one, how many keep theirs with another provenance. Of the
     * lines that do not count as their amount says — those chosen, and apart the other lines that take the
     * category —: how many are refunds, how many make an income smaller, how many are of a nil amount.
     */
    public const NONE = [0, 0, 0];

    public const GAVE_WAY = 'Quelqu’un d’autre modifie en ce moment ce compte ou des opérations de même libellé : rien n’a été enregistré. Validez de nouveau.';

    public const MOVED = 'Des opérations de même libellé ont changé pendant l’enregistrement : rien n’a été enregistré. Validez de nouveau.';

    /**
     * A choice made on a screen waits for no lock longer than this. Everything a choice writes is held in one
     * order (Categorizer::hold()), so two choices wait for each other rather than block each other; what else
     * writes lines — an import being cancelled, a refund being set against an expense — does not all come in
     * that order. Rather than wait for the second PostgreSQL takes to give one of the two up (deadlock_timeout),
     * the choice gives way: nothing is written, and the screen asks to validate again.
     */
    private const GIVES_WAY = "set local lock_timeout = '250ms'";

    /**
     * Makes the choice — a category, or none to give the choice back to the rules — for all of these lines or
     * none, and tells what it did. To be called in a transaction: writing() or trying().
     *
     * A line that was not there at the first look — somebody recorded it meanwhile — cannot be said to have
     * changed: when the rules changed a line that was not looked at, nothing is written (MOVED). Nor is anything
     * written when lines chosen because they had no category — a group of the lines to classify — have one once
     * they are held: somebody classified them meanwhile, and their choice is not undone unsaid.
     *
     * @param  iterable<Transaction>  $lines
     * @param  bool  $unclassified  the lines are chosen for having no category
     * @return array{chosen: int, others: array{0: int, 1: int, 2: int}, crossing: array{0: int, 1: int, 2: int}, alike: array{0: int, 1: int, 2: int}, archived: int, changed: list<string>} how many lines were chosen; what became of the other lines; how many of the lines chosen are refunds, make an income smaller, or are of a nil amount; how many of the other lines that take the category are refunds, or make an income smaller; how many choices made by hand of an archived category are taken back; every line whose category or provenance changed
     */
    public static function make(iterable $lines, ?Category $category, bool $unclassified = false, bool $learn = true): array
    {
        $lines = collect($lines);
        $ids = $lines->map(fn (Transaction $line) => $line->id)->unique()->values()->all();
        $keys = $lines->map(fn (Transaction $line) => (string) $line->label_key)->filter(fn (string $key) => $key !== '')->unique()->values()->all();

        return DB::transaction(function () use ($lines, $ids, $keys, $category, $unclassified, $learn) {
            Categorizer::hold($keys, $ids);
            // What the choice may write, and nothing else: the lines it holds.
            $states = fn () => Categorizer::reach($keys, $ids)->toBase()->get(['id', 'category_id', 'category_source', 'amount_cents'])->keyBy('id');
            $before = $states();
            if ($unclassified && $before->only($ids)->contains(fn (object $was) => $was->category_id !== null)) {
                throw new DomainException(self::MOVED);
            }
            // How the lines chosen count under this category, by their amount as it is now that they are held (R-19).
            $crossing = self::NONE;
            foreach ($category === null ? [] : $before->only($ids) as $held) {
                $as = (int) $held->amount_cents === 0 ? 2 : self::countedAs((int) $held->amount_cents, $category);
                if ($as !== null) {
                    $crossing[$as]++;
                }
            }
            // Given back to the rules, a choice made by hand of a category since archived is lost for good while that
            // category is archived: nobody can choose it again for the line (R-17).
            $byHand = $category !== null ? collect() : $before->only($ids)->whereIn('category_source', [CategorySource::Manual->value, CategorySource::ManualIsolated->value])->pluck('category_id')->filter();
            $archived = $byHand->isEmpty() ? 0 : $byHand->intersect(Category::withoutGlobalScope(VisibleToCurrentUser::class)
                ->whereNotNull('archived_at')->whereKey($byHand->unique()->values()->all())->pluck('id'))->count();
            $followed = Transaction::choose($lines, $category, $learn);

            $others = $alike = self::NONE;
            $changed = [];
            // A line given back to the rules that the rules then write is one of the lines they changed: they find
            // nothing on it when a choice made by hand was taken back, and what they had decided themselves otherwise.
            $classifiedAgain = 0;
            $state = fn (?stdClass $line): array => [$line?->category_id, $line?->category_source];
            foreach ($states() as $id => $now) {
                $was = $before->get($id);
                $chosen = in_array($id, $ids, true);
                if ($chosen && $category === null && $state($now) !== (in_array($was?->category_source, [CategorySource::Manual->value, CategorySource::ManualIsolated->value], true) ? [null, null] : $state($was))) {
                    $classifiedAgain++;
                }
                if ($was === null || [$was->category_id, $was->category_source] === [$now->category_id, $now->category_source]) {
                    continue;
                }
                $changed[] = (string) $id;
                if (! $chosen) {
                    $became = match (true) {
                        $now->category_id === $was->category_id => 2,
                        $category !== null && $now->category_id === $category->id => 0,
                        default => 1,
                    };
                    $others[$became]++;
                    // A line that takes the category counts as the line it follows does: a nil amount follows nothing (R-18).
                    if ($became === 0 && ($as = self::countedAs((int) $now->amount_cents, $category)) !== null) {
                        $alike[$as]++;
                    }
                }
            }
            if (array_sum($others) + $classifiedAgain !== $followed) {
                throw new DomainException(self::MOVED);
            }

            return ['chosen' => count($ids), 'others' => $others, 'crossing' => $crossing, 'alike' => $alike, 'archived' => $archived, 'changed' => $changed];
        });
    }

    /**
     * Runs what writes a choice, all or nothing, giving way to what somebody else is writing (GIVES_WAY).
     *
     * @template TDone
     *
     * @param  callable(): TDone  $work
     * @return TDone
     *
     * @throws DomainException GAVE_WAY, when the database gave this up for somebody else's write
     */
    public static function writing(callable $work): mixed
    {
        try {
            return DB::transaction(function () use ($work) {
                DB::statement(self::GIVES_WAY);

                return $work();
            });
        } catch (PDOException $given) {
            throw self::gaveWay($given) ? new DomainException(self::GAVE_WAY) : $given;
        }
    }

    /**
     * Runs what writes a choice and undoes all of it: what it answers is what the choice would do. Null when
     * that cannot be told now — the rules refuse it, or somebody else is writing these lines: a look ahead is
     * not worth making anybody wait, and what the choice does is then told when it is validated.
     *
     * @template TDone
     *
     * @param  callable(): TDone  $work
     * @return TDone|null
     */
    public static function trying(callable $work): mixed
    {
        DB::beginTransaction();
        try {
            DB::statement(self::GIVES_WAY);

            return $work();
        } catch (DomainException) {
            return null;
        } catch (PDOException $given) {
            if (! self::gaveWay($given)) {
                throw $given;
            }

            return null;
        } finally {
            DB::rollBack();
        }
    }

    /**
     * What a choice does to the lines that were not chosen, in words: before it is made, or once made. Nothing
     * when it changes none of them.
     *
     * @param  array{0: int, 1: int, 2: int}  $others  how many take the category, how many are classified otherwise or left without one, how many keep theirs with another provenance
     */
    public static function said(array $others, bool $done): string
    {
        [$taken, $otherwise, $kept] = $others;
        $lines = fn (int $count): string => "{$count} autre(s) opération(s) de même libellé ";

        return implode(' ', array_filter([
            $taken > 0 ? $lines($taken).($done ? 'ont pris cette catégorie.' : 'prendront cette catégorie.') : '',
            $otherwise > 0 ? $lines($otherwise).($done ? 'ont été classées autrement ou sont redevenues non catégorisées.' : 'seront classées autrement ou redeviendront non catégorisées.') : '',
            $kept > 0 ? $lines($kept).($done ? 'ont gardé leur catégorie : seule la provenance de leur classement a changé.' : 'garderont leur catégorie : seule la provenance de leur classement changera.') : '',
        ]));
    }

    /**
     * How a line of this amount counts when its category is of the other kind: « refund » for money received
     * under a category of expenses, « less » for money paid under a category of income; null otherwise. A nil
     * amount counts nowhere (R-19): it is neither a refund nor an income made smaller.
     */
    public static function crossingOf(int $cents, ?Category $category): ?string
    {
        return match (true) {
            $category === null => null,
            $cents > 0 && $category->kind === CategoryKind::Expense => 'refund',
            $cents < 0 && $category->kind === CategoryKind::Income => 'less',
            default => null,
        };
    }

    /**
     * Among the three counts of lines that do not count as their amount says, the one a line of this amount adds
     * to under this category: null when it counts as its amount says, or is of a nil amount.
     */
    private static function countedAs(int $cents, ?Category $category): ?int
    {
        return match (self::crossingOf($cents, $category)) {
            'refund' => 0,
            'less' => 1,
            default => null,
        };
    }

    /**
     * How lines count where it is not as their amount says (R-19), and what a choice taken back loses for good
     * (R-17), in words: the same before the choice and once made. Each line is counted for what it becomes and for nothing else — lines going different ways are told
     * apart, and those that count as their amount says are not mentioned. Nothing when none is counted.
     *
     * The other lines that take the category are of the label and of the direction of a line chosen (R-18): those
     * that count as a refund, or make an income smaller, are counted apart from the lines chosen.
     *
     * @param  array{0: int, 1: int, 2: int}  $crossing  of the lines chosen: how many are refunds, how many make an income smaller, how many are of a nil amount
     * @param  array{0: int, 1: int, 2: int}  $alike  of the other lines that take the category: how many are refunds, how many make an income smaller
     * @param  int  $archived  of the lines given back to the rules: how many lose a choice made by hand of an archived category
     */
    public static function counted(array $crossing, array $alike = self::NONE, int $archived = 0): string
    {
        [$refunds, $less, $nil] = $crossing;
        $others = fn (int $count): string => "{$count} autre(s) opération(s) de même libellé qui prennent cette catégorie sont ";

        return implode(' ', array_filter([
            $refunds > 0 ? "{$refunds} entrée(s) d’argent : sous cette catégorie de dépenses, chacune compte comme un remboursement — elle diminue les dépenses de la catégorie, et n’est pas un revenu." : '',
            $alike[0] > 0 ? $others($alike[0]).'des entrées d’argent : chacune compte comme un remboursement.' : '',
            $less > 0 ? "{$less} sortie(s) d’argent : sous cette catégorie de revenus, chacune diminue les revenus de la catégorie, et n’est pas comptée dans les dépenses." : '',
            $alike[1] > 0 ? $others($alike[1]).'des sorties d’argent : chacune diminue les revenus de la catégorie.' : '',
            $nil > 0 ? "{$nil} opération(s) de montant nul : un montant nul ne compte dans aucun total." : '',
            $archived > 0 ? "{$archived} opération(s) classée(s) à la main sous une catégorie archivée : ce choix retiré, cette catégorie ne pourra plus leur être donnée tant qu’elle n’est pas remise en service." : '',
        ]));
    }

    /**
     * Whether the database gave a write up for somebody else's: it waited too long for a lock, or was the one
     * given up of two that waited for each other (lock_not_available, deadlock_detected). Anything else it says
     * is a failure, and is told. Inside nested transactions Laravel renames the second, once per level, and keeps
     * what the database said as the previous exception.
     */
    public static function gaveWay(PDOException $given): bool
    {
        while ($given instanceof DeadlockException && $given->getPrevious() instanceof PDOException) {
            $given = $given->getPrevious();
        }

        return in_array($given->getCode(), ['55P03', '40P01'], true);
    }
}
