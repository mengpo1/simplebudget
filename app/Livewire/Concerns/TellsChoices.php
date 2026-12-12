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
 * validated, and makes no choice that does anything else (docs/FINANCE.md R-18; DESIGN.md §4.2; AD-034).
 *
 * What a choice does is counted by making it and undoing it (App\Categories\Choice) — once for a choice, not at
 * each answer of the page. Should the lines change meanwhile, the validation finds it: nothing is written, the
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
     * its category, as choiceOf() names them —, how many lines it classifies, and what becomes of the other
     * lines, as Choice::make() counts them.
     *
     * @var array<string, array{for: string, does: array{0: int, 1: array{0: int, 1: int, 2: int}}}>
     */
    #[Locked]
    public array $told = [];

    /**
     * What a choice that was refused does, by place: told by the same answer of the page, without counting it
     * again. Not kept from one request to the next.
     *
     * @var array<string, array{for: string, does: array{0: int, 1: array{0: int, 1: int, 2: int}}}>
     */
    private array $toTell = [];

    /**
     * Writes down what the choices this answer of the page shows would do. A choice of which nothing can be told
     * now — somebody else is writing its lines, or the rules refuse it — is left out: what it does is told when
     * it is validated.
     *
     * @param  array<string, array{0: Collection<int, Transaction>, 1: ?Category}>  $shown  by place: the lines chosen, and their category — none to give the choice back to the rules
     */
    protected function tellChoices(array $shown): void
    {
        $told = [];
        foreach ($shown as $place => [$lines, $category]) {
            $for = self::choiceOf($lines, $category);
            $does = match (true) {
                ($this->toTell[$place]['for'] ?? null) === $for => $this->toTell[$place]['does'],
                ($this->told[$place]['for'] ?? null) === $for => $this->told[$place]['does'],
                default => Choice::trying(fn () => self::does(Choice::make($lines, $category))),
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
     * @param  bool  $toldFirst  whether the page tells every such choice before it is validated — the lines ticked, a group —, and not only those that change other lines — one line
     * @param  bool  $unclassified  whether the lines are chosen for having no category — a group of the lines to classify: should one have a category once held, nothing is written
     * @return array{chosen: int, others: array{0: int, 1: int, 2: int}, changed: list<string>} what Choice::make() did; the lines changed are those the register will list — none beyond LISTED
     */
    protected function choose(string $place, string $field, Collection $lines, ?Category $category, bool $toldFirst, bool $unclassified = false): array
    {
        $for = self::choiceOf($lines, $category);
        $told = ($this->told[$place]['for'] ?? null) === $for ? $this->told[$place]['does'] : null;
        $found = null;
        try {
            $done = Choice::writing(function () use ($lines, $category, $told, $toldFirst, $unclassified, &$found) {
                $done = Choice::make($lines, $category, $unclassified);
                if (self::does($done) !== ($told ?? ($toldFirst ? null : [1, Choice::NONE]))) {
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
    private static function choiceOf(Collection $lines, ?Category $category): string
    {
        return hash('sha256', $lines->map(fn (Transaction $line) => $line->id)->sort()->implode(',').'|'.($category->id ?? 'rules'));
    }

    /**
     * @param  array{chosen: int, others: array{0: int, 1: int, 2: int}, changed: list<string>}  $done
     * @return array{0: int, 1: array{0: int, 1: int, 2: int}}
     */
    private static function does(array $done): array
    {
        return [$done['chosen'], $done['others']];
    }
}
