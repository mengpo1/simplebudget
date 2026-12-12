<?php

namespace App\Categories;

use App\Enums\CategorySource;
use App\Models\Category;
use App\Models\Transaction;
use DomainException;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use PDOException;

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
 */
final class Choice
{
    /** What a choice does to the other lines when it changes none of them: how many take the category, how many are classified otherwise or left without one, how many keep theirs with another provenance. */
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
     * @return array{chosen: int, others: array{0: int, 1: int, 2: int}, changed: list<string>} how many lines were chosen; what became of the other lines; every line whose category or provenance changed
     */
    public static function make(iterable $lines, ?Category $category, bool $unclassified = false): array
    {
        $lines = collect($lines);
        $ids = $lines->map(fn (Transaction $line) => $line->id)->unique()->values()->all();
        $keys = $lines->map(fn (Transaction $line) => (string) $line->label_key)->filter(fn (string $key) => $key !== '')->unique()->values()->all();

        return DB::transaction(function () use ($lines, $ids, $keys, $category, $unclassified) {
            Categorizer::hold($keys, $ids);
            // What the choice may write, and nothing else: the lines it holds.
            $states = fn () => Categorizer::reach($keys, $ids)->toBase()->get(['id', 'category_id', 'category_source'])->keyBy('id');
            $before = $states();
            if ($unclassified && $before->only($ids)->contains(fn (object $was) => $was->category_id !== null)) {
                throw new DomainException(self::MOVED);
            }
            $followed = Transaction::choose($lines, $category);

            $others = self::NONE;
            $changed = [];
            // A line given back to the rules that the rules then write is one of the lines they changed: they find
            // nothing on it when a choice made by hand was taken back, and what they had decided themselves otherwise.
            $classifiedAgain = 0;
            $state = fn (?object $line): array => [$line?->category_id, $line?->category_source];
            foreach ($states() as $id => $now) {
                $was = $before->get($id);
                $chosen = in_array($id, $ids, true);
                if ($chosen && $category === null && $state($now) !== ($was?->category_source === CategorySource::Manual->value ? [null, null] : $state($was))) {
                    $classifiedAgain++;
                }
                if ($was === null || [$was->category_id, $was->category_source] === [$now->category_id, $now->category_source]) {
                    continue;
                }
                $changed[] = (string) $id;
                if (! $chosen) {
                    $others[match (true) {
                        $now->category_id === $was->category_id => 2,
                        $category !== null && $now->category_id === $category->id => 0,
                        default => 1,
                    }]++;
                }
            }
            if (array_sum($others) + $classifiedAgain !== $followed) {
                throw new DomainException(self::MOVED);
            }

            return ['chosen' => count($ids), 'others' => $others, 'changed' => $changed];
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
