<?php

namespace App\Exports;

use App\Finance\Money;
use App\Finance\RegisterFilter;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Support\LazyCollection;
use League\Csv\EscapeFormula;
use League\Csv\Writer;

/**
 * The lines of the register as a file (REQ-24, DF-033): those the filters of the register list —
 * every page of them —, or those a person ticked, in the order of the register; as CSV for a
 * spreadsheet, or as JSON. Both formats are described in docs/EXPORTS.md.
 *
 * The lines are those of App\Finance\RegisterFilter, the query of the register itself, read through
 * the visibility filter: the file holds what the reader sees on the page, and says of each line
 * what the page says (App\Exports\Lines). Nothing is kept on the server: the file is written to the
 * response as it is read.
 */
final class RegisterExport
{
    public const HEADER = [
        'identifiant', 'date', 'compte', 'libelle', 'libelle_original', 'montant', 'devise',
        'categorie', 'sous_categorie', 'nature', 'charge_fixe', 'exceptionnelle', 'supprimee', 'datee_dans_le_futur',
    ];

    private const CHUNK = 500;

    private readonly RegisterFilter $filter;

    /** @var list<string>|null the identifiers a person ticked, as they came; null when the filters say which lines */
    private readonly ?array $ticked;

    /**
     * @param  array<array-key, mixed>  $input  the filters, under the names they have in the address of the register, and
     *                                          "ids": the ticked lines, separated by commas in one field
     */
    public function __construct(array $input)
    {
        $this->filter = RegisterFilter::fromAddress($input);
        $ids = $input['ids'] ?? null;
        $this->ticked = is_string($ids) && trim($ids) !== '' ? explode(',', $ids) : null;
    }

    /**
     * UTF-8 with a byte order mark, ";" between cells, CRLF at the end of each line, a header first.
     */
    public function csv(): void
    {
        echo "\u{FEFF}";
        $csv = Writer::fromPath('php://output', 'w');
        $csv->setDelimiter(';');
        $csv->setEscape('');
        $csv->setEndOfLine("\r\n");
        $csv->insertOne(self::HEADER);

        // A cell of text that a spreadsheet would read as a formula starts with an apostrophe instead (OWASP, CSV
        // injection). Only text: an amount this application writes, negative or not, is a number.
        $formulas = new EscapeFormula;
        foreach ($this->lines() as $line) {
            $told = Lines::describe($line);
            $category = $told['category'];
            [$account, $label, $original, $top, $sub] = $formulas->escapeRecord([
                $told['account']['name'] ?? '',
                $told['label'],
                $told['original_label'] ?? '',
                $category === null ? '' : ($category['parent']['name'] ?? $category['name']),
                $category === null || $category['parent'] === null ? '' : $category['name'],
            ]);
            $csv->insertOne([
                $told['id'], $told['booked_on'], $account, $label, $original, Money::ungrouped($told['amount_cents']), $told['currency'],
                $top, $sub, Lines::natureLabel($line), self::yesNo($told['fixed_charge']), self::yesNo($told['exceptional']), self::yesNo($told['deleted']),
                self::yesNo($told['future_dated']),
            ]);
        }
    }

    public function json(): void
    {
        Json::open('transactions', ['filters' => $this->filters()]);
        Json::collection('transactions', $this->lines()->map(Lines::describe(...)));
        Json::close();
    }

    /**
     * The lines of the file, in the order of the register, read CHUNK at a time and never all at
     * once. Their order is asked first, once, as identifiers alone, taken as they are needed; each
     * reading then takes the next lines by their keys, through the same query. Read page after page
     * by their rank instead, the whole register was sorted again for each reading, and every line
     * before the page worked out again: the time of a file grew as the square of its lines (LOT-08, T7).
     *
     * The export reads one state of the database (App\Exports\Snapshot): an identifier of the first
     * reading names its line in the next ones.
     *
     * @return LazyCollection<int, Transaction>
     */
    private function lines(): LazyCollection
    {
        $query = Lines::withOriginalLabel($this->ticked === null ? $this->filter->query() : $this->filter->ticked($this->ticked));

        return LazyCollection::make(function () use ($query) {
            $ids = $query->clone()->toBase()->select('transactions.id')->cursor()->pluck('id');
            foreach ($ids->chunk(self::CHUNK) as $chunk) {
                $lines = $query->clone()->reorder()->whereKey($chunk->values()->all())->get()->keyBy('id');
                foreach ($chunk as $id) {
                    $line = $lines->get($id);
                    if ($line !== null) {
                        yield $line;
                    }
                }
            }
        });
    }

    /**
     * What the file says of where its lines come from: the filters that were read and applied, or
     * that the lines were ticked, and how many of them are in the file — never how many identifiers
     * came, nor any identifier the reader does not see.
     *
     * @return array<string, mixed>
     */
    private function filters(): array
    {
        if ($this->ticked !== null) {
            // Counted without the order: PostgreSQL refuses to sort what it only counts.
            $count = $this->filter->ticked($this->ticked)->reorder()->count();

            return ['selection' => true, 'count' => $count] + $this->filter->applied;
        }
        $this->filter->query();
        $filters = $this->filter->applied;
        if (is_string($filters['category'] ?? null) && $filters['category'] !== 'none') {
            // Through the visibility filter: a category the reader does not see is named no more than one that does not exist.
            $filters['category'] = Category::query()->whereKey($filters['category'])->value('id');
        }

        return $filters;
    }

    private static function yesNo(bool $answer): string
    {
        return $answer ? 'oui' : 'non';
    }
}
