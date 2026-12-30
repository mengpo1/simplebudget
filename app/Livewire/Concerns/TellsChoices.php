<?php

namespace App\Livewire\Concerns;

use App\Categories\Choice;
use App\Models\Category;
use App\Models\Transaction;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * A page on which categories are chosen by hand tells what each choice it shows would do before the choice is
 * validated, and makes no choice that does anything else (docs/FINANCE.md R-18, R-19; DESIGN.md §4.2; AD-034).
 *
 * What a choice does — to the other lines of its labels, and to the way the lines chosen count when the category
 * is of the other kind than their amount — is counted by making it and undoing it (App\Categories\Choice) — once
 * for a choice, not at each answer of the page. Should the lines change meanwhile, the validation finds it: nothing is written, the
 * page tells what the choice does now, and the choice is validated again.
 *
 * What the page told is what an answer of the page showed: only tellChoices(), called when the page is drawn,
 * writes it down. A refusal does not — a second validation sent in the same request, or one that asks for no
 * drawing, is refused as the first.
 */
trait TellsChoices
{
    /** How many changed lines the register lists after a choice, at most. */
    private const LISTED = 5000;

    /**
     * What the page told each choice it shows would do, by place on the page: for which choice — its lines and
     * its category, as choiceOf() names them —, how many lines it classifies, what becomes of the other lines,
     * how many lines do not count as their amount says — of the lines chosen, then of the other lines that take
     * the category —, and how many choices of an archived category are taken back, as Choice::make() counts them.
     *
     * @var array<string, array{for: string, does: array{0: int, 1: array{0: int, 1: int, 2: int}, 2: array{0: int, 1: int, 2: int}, 3: array{0: int, 1: int, 2: int}, 4: int}}>
     */
    #[Locked]
    public array $told = [];

    /**
     * What a choice that was refused does, by place: told by the same answer of the page, without counting it
     * again. Not kept from one request to the next.
     *
     * @var array<string, array{for: string, does: array{0: int, 1: array{0: int, 1: int, 2: int}, 2: array{0: int, 1: int, 2: int}, 3: array{0: int, 1: int, 2: int}, 4: int}}>
     */
    private array $toTell = [];

    /**
     * Writes down what the choices this answer of the page shows would do. A choice of which nothing can be told
     * now — somebody else is writing its lines, or the rules refuse it — is left out: what it does is told when
     * it is validated.
     *
     * @param  array<string, array{0: Collection<int, Transaction>, 1: ?Category, 2?: bool}>  $shown  by place: the lines chosen, and their category — none to give the choice back to the rules
     */
    protected function tellChoices(array $shown): void
    {
        $told = [];
        foreach ($shown as $place => $choice) {
            [$lines, $category] = $choice;
            $learn = $choice[2] ?? true;
            $for = self::choiceOf($lines, $category, $learn);
            $does = match (true) {
                ($this->toTell[$place]['for'] ?? null) === $for => $this->toTell[$place]['does'],
                ($this->told[$place]['for'] ?? null) === $for => $this->told[$place]['does'],
                default => Choice::trying(fn () => self::does(Choice::make($lines, $category, learn: $learn))),
            };
            if ($does !== null) {
                $told[$place] = ['for' => $for, 'does' => $does];
            }
        }
        $this->told = $told;
    }

    /**
     * Makes a choice that does what the page told it would do. Otherwise nothing is written, what it does is
     * told on this field, and it is validated again.
     *
     * @param  Collection<int, Transaction>  $lines
     * @param  bool  $toldFirst  whether the page tells every such choice before it is validated — the lines ticked, a group —, and not only those that change other lines, do not count as their amount says or lose an archived category — one line
     * @param  bool  $unclassified  whether the lines are chosen for having no category — a group of the lines to classify: should one have a category once held, nothing is written
     * @return array{chosen: int, others: array{0: int, 1: int, 2: int}, crossing: array{0: int, 1: int, 2: int}, alike: array{0: int, 1: int, 2: int}, archived: int, changed: list<string>} what Choice::make() did; the lines changed are those the register will list — none beyond LISTED
     */
    protected function choose(string $place, string $field, Collection $lines, ?Category $category, bool $toldFirst, bool $unclassified = false, bool $learn = true): array
    {
        $for = self::choiceOf($lines, $category, $learn);
        $told = ($this->told[$place]['for'] ?? null) === $for ? $this->told[$place]['does'] : null;
        $found = null;
        try {
            $done = Choice::writing(function () use ($lines, $category, $told, $toldFirst, $unclassified, $learn, &$found) {
                $done = Choice::make($lines, $category, $unclassified, $learn);
                if (self::does($done) !== ($told ?? ($toldFirst ? null : [1, Choice::NONE, Choice::NONE, Choice::NONE, 0]))) {
                    $found = self::does($done);
                    throw new DomainException('Told first.');
                }

                return $done;
            });
        } catch (DomainException $refusal) {
            if ($found === null) {
                throw ValidationException::withMessages([$field => $refusal->getMessage()]);
            }
            $this->toTell[$place] = ['for' => $for, 'does' => $found];
            throw ValidationException::withMessages([$field => implode(' ', array_filter([
                self::classifying($found[0], $category),
                $found[1] !== Choice::NONE ? Choice::said($found[1], done: false) : ($told !== null && $told[1] !== Choice::NONE ? 'Aucune autre opération ne changera, contrairement à ce qui était annoncé.' : 'Aucune autre opération ne changera.'),
                // How lines count under a category of the other kind (R-19) is told like the rest: a warning that was
                // shown and no longer holds is said to be so.
                self::countedIn($found) ?: ($told !== null && self::countedIn($told) !== '' ? 'L’avertissement affiché sur la catégorie ne vaut plus pour ces opérations.' : ''),
                'Validez de nouveau pour l’enregistrer.',
            ]))]);
        }
        unset($this->told[$place]);
        // The lines this choice changed, for the register to list them (« opérations modifiées »): at most what a
        // session holds comfortably — beyond, the result says how many lines changed and links to no list.
        if (count($done['changed']) > self::LISTED) {
            $done['changed'] = [];
        }
        session(['register.changed' => $done['changed']]);

        return $done;
    }

    /**
     * How the lines of the choice shown at a place count where it is not as their amount says (R-19), in words, as
     * the page told it: nothing while it told nothing of that choice, or when each line counts as its amount says.
     */
    protected function countedAt(string $place): string
    {
        return self::countedIn($this->told[$place]['does'] ?? []);
    }

    /**
     * @param  array<int, mixed>  $does  what a page told a choice does — a page drawn before these counts were told holds none
     */
    private static function countedIn(array $does): string
    {
        return Choice::counted($does[2] ?? Choice::NONE, $does[3] ?? Choice::NONE, $does[4] ?? 0);
    }

    /**
     * What a choice does to the lines chosen, in words, before it is made or once made.
     */
    protected static function classifying(int $chosen, ?Category $category, bool $done = false): string
    {
        return "{$chosen} opération(s) ".match (true) {
            $category === null => $done ? 'rendue(s) aux règles automatiques.' : 'seront rendue(s) aux règles automatiques.',
            default => ($done ? 'classée(s)' : 'seront classée(s)')." en « {$category->path()} ».",
        };
    }

    /**
     * What a choice was counted for: its lines and its category.
     *
     * @param  Collection<int, Transaction>  $lines
     */
    private static function choiceOf(Collection $lines, ?Category $category, bool $learn): string
    {
        return hash('sha256', $lines->map(fn (Transaction $line) => $line->id)->sort()->implode(',').'|'.($category->id ?? 'rules').'|'.($learn ? 'teach' : 'isolated'));
    }

    /**
     * @param  array{chosen: int, others: array{0: int, 1: int, 2: int}, crossing: array{0: int, 1: int, 2: int}, alike: array{0: int, 1: int, 2: int}, archived: int, changed: list<string>}  $done
     * @return array{0: int, 1: array{0: int, 1: int, 2: int}, 2: array{0: int, 1: int, 2: int}, 3: array{0: int, 1: int, 2: int}, 4: int}
     */
    private static function does(array $done): array
    {
        return [$done['chosen'], $done['others'], $done['crossing'], $done['alike'], $done['archived']];
    }
}
