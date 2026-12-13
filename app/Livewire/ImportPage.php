<?php

namespace App\Livewire;

use App\Categories\Categorizer;
use App\Categories\LabelKey;
use App\Enums\CategorySource;
use App\Enums\RowMatch;
use App\Enums\RowOutcome;
use App\Imports\CsvProfile;
use App\Imports\CsvReader;
use App\Imports\CsvSniffer;
use App\Imports\UnreadableStatement;
use App\Models\Category;
use App\Models\Import;
use App\Models\ImportProfile;
use App\Models\ImportRow;
use App\Models\Transaction;
use App\Models\Transfer;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Steps 2 to 4 of an import (AD-015): how to read the file (CSV only), the preview where each
 * line can be decided, then the report of what was done, from where the import can be cancelled.
 * Every rule is in App\Models\Import: this screen only shows and asks.
 */
#[Layout('components.layout')]
#[Title('Import d’un relevé')]
class ImportPage extends Component
{
    use WithPagination;

    private const PER_PAGE = 50;

    /** "No thousands separator" as a field of the form: an empty field means "not chosen yet", never "none". */
    public const NO_THOUSANDS = 'none';

    public string $importId = '';

    /** True while the user (re)defines how to read a CSV file. */
    public bool $mapping = false;

    /** Identifier of a saved profile, or '' for settings typed here. */
    public string $profileId = '';

    public bool $saveProfile = false;

    public string $profileName = '';

    /** @var array<string, mixed> the settings of App\Imports\CsvProfile, as form fields */
    public array $settings = [];

    /** Classification shown in the preview; '' for every line. */
    #[Url(as: 'voir')]
    public string $show = '';

    public bool $confirmingCancellation = false;

    /** The mark of the preview last shown (App\Models\Import::state()), given back when confirming. */
    public string $seen = '';

    /** Ticked on the preview shown, and for it only: the statement is imported without its invalid lines. */
    public bool $withoutInvalid = false;

    /** The thousands separator the amounts of the file are written with; '' when none is written, or when they do not say. */
    #[Locked]
    public string $fileThousands = '';

    /** The decimal separator the amounts of the file show without doubt; '' when they do not say. */
    #[Locked]
    public string $fileDecimal = '';

    public ?string $notice = null;

    /** Whether every line of the statement is listed, not only the counts and the lines to decide. */
    public bool $allLines = false;

    /** A mark of the categories the preview last showed for the lines to create: told when confirming gave others. */
    #[Locked]
    public string $shownCategories = '';

    public function mount(string $id): void
    {
        $import = Import::findOrNotFound($id);
        $this->importId = $import->id;

        if ($import->isDraft() && $import->format === 'csv' && $import->previewed_at === null) {
            $this->mapping = true;
            // The settings of the last import its author confirmed on this account, as they are, all of them
            // open to change; what the file itself shows is said next to them. Without one, what the file suggests.
            $suggested = $this->suggested($import->content());
            $previous = $import->previousReading();
            $this->settings = $this->formOf($previous->settings ?? $suggested);
            $this->shownIn($import->content(), $previous?->settings);
            $named = $previous?->namedProfile();
            if ($named !== null) {
                $this->profileId = (string) $named->id;
                $this->profileName = $named->name;
            }
        }
    }

    /** Fills the form with a saved profile, or with what the file suggests. */
    public function updatedProfileId(): void
    {
        $this->resetErrorBag();
        $profile = ctype_digit($this->profileId) ? ImportProfile::query()->find((int) $this->profileId) : null;
        if ($profile === null) {
            $this->profileId = '';
            $this->settings = $this->formOf($this->suggested($this->draft()->content()));
            $this->profileName = '';

            return;
        }
        $this->settings = $this->formOf($profile->settings);
        $this->profileName = $profile->name;
    }

    /**
     * "An identifier unique to each operation" is said of one column of the file as it is read. When
     * another reference column is chosen — or when the file is cut into columns otherwise, or the whole
     * form comes at once, which may make every column another one — the nature goes back to "any
     * reference" and has to be stated again. Whatever the same request says of the nature: Livewire
     * calls this once every field is set.
     */
    public function updatedSettings(mixed $value, ?string $field = null): void
    {
        if (in_array($field, [null, 'reference_column', 'delimiter', 'has_header', 'skip_lines'], true)) {
            $this->settings['reference_is_unique'] = '0';
        }
    }

    /** Back to step 2, to read the same file otherwise. */
    public function remap(): void
    {
        $import = $this->draft();
        abort_unless($import->format === 'csv', 404);
        $this->begin();
        $this->mapping = true;
        $this->withoutInvalid = false;
        // The settings of the last reading are kept as they are; what the file shows is said next to them.
        $suggested = $this->suggested($import->content());
        $this->settings = $this->formOf($import->settings ?? $suggested);
        $this->shownIn($import->content(), $import->settings);
        // The profile the file was read with, while it still says these settings (a file read at once never went through step 2).
        $this->profileId = (string) ($import->namedProfile()->id ?? '');
        $this->profileName = (string) $import->profile_name;
    }

    /**
     * The separators the file shows, judged in the columns of the settings the form starts from (those
     * Import::readAsBefore() judged it in), rather than in the columns the file suggests.
     *
     * @param  array<string, mixed>|null  $settings
     */
    private function shownIn(string $content, ?array $settings): void
    {
        if ($settings === null) {
            return;
        }
        try {
            $shown = CsvSniffer::separators($content, CsvProfile::fromArray($settings)->toArray());
        } catch (InvalidArgumentException) {
            return; // settings that no longer read: the preview says why
        }
        $this->fileThousands = $shown['thousands_separator'] ?? '';
        $this->fileDecimal = $shown['decimal_separator'] ?? '';
    }

    /** Step 2 → 3: reads the file as the form says and compares it with the register. */
    public function preview(): void
    {
        $this->begin();
        $import = $this->draft();
        abort_unless($import->format === 'csv', 404);
        $this->validate([
            'settings' => ['array'],
            'settings.*' => ['nullable', 'string', 'max:255'],
            'profileName' => [Rule::requiredIf($this->saveProfile), 'nullable', 'string', 'max:80'],
        ], ['profileName.required' => 'Donnez un nom au profil à enregistrer.']);
        // Reading the file again is another preview: what was accepted on the earlier one is forgotten.
        $this->withoutInvalid = false;
        if (($this->settings['thousands_separator'] ?? '') === '') {
            $this->addError('settings', 'Indiquez le séparateur de milliers de ce fichier, ou « Aucun » si cette banque n’en écrit pas.');

            return;
        }

        try {
            $profile = CsvProfile::fromArray($this->settingsFromForm());
            $chosen = ctype_digit($this->profileId) ? ImportProfile::query()->find((int) $this->profileId) : null;
            // A name goes with the settings it says: settings changed since the profile was chosen are no longer that profile.
            $name = $this->saveProfile ? trim($this->profileName) : ($chosen !== null && $chosen->csv()->toArray() === $profile->toArray() ? $chosen->name : null);
            $import->read($profile, $name);
        } catch (InvalidArgumentException|UnreadableStatement|DomainException $refusal) {
            $this->addError('settings', $refusal->getMessage());

            return;
        }

        if ($this->saveProfile) {
            // Saving under a name that exists replaces that profile: this is how one is edited.
            $saved = ImportProfile::query()->where('name', $name)->first() ?? new ImportProfile;
            $saved->user_id = Auth::id();
            $saved->name = $name;
            $saved->settings = $profile->toArray();
            $saved->save();
            $this->profileId = (string) $saved->id;
        }
        $this->mapping = false;
        $this->saveProfile = false;
        $this->resetPage();
    }

    public function deleteProfile(): void
    {
        $this->begin();
        if (ctype_digit($this->profileId)) {
            ImportProfile::query()->whereKey((int) $this->profileId)->delete();
        }
        $this->profileId = '';
        $this->profileName = '';
        $this->notice = 'Profil supprimé. Les imports déjà faits avec lui ne changent pas.';
    }

    /**
     * One line of the preview: "default" (what its classification proposes), "create", "skip",
     * "match" or "match:<transaction>".
     */
    public function decide(mixed $position = null, mixed $choice = null): void
    {
        $this->begin();
        $this->withoutInvalid = false;
        try {
            // Whatever the browser sends: a line number of this statement and a text, or a refusal.
            if (! is_int($position) || $position < 1 || $position > CsvReader::MAX_LINES || ! is_string($choice)) {
                throw new DomainException('Ce choix n’est pas possible pour cette ligne.');
            }
            [$decision, $transaction] = array_pad(explode(':', $choice, 2), 2, null);
            $this->draft()->decide($position, $decision === 'default' ? null : $decision, $transaction);
        } catch (DomainException $refusal) {
            $this->addError('import', $refusal->getMessage());
        }
    }

    /** Step 3 → 4. */
    public function confirm(): void
    {
        $this->begin();
        try {
            // Confirmed already (a second click, another window): said, not answered by "not found".
            Import::findOrNotFound($this->importId)->confirm($this->seen, $this->withoutInvalid);
        } catch (DomainException $refusal) {
            $this->addError('import', $refusal->getMessage());

            return;
        }
        $this->withoutInvalid = false;
        $this->show = '';
        $this->resetPage();
        $this->notice = 'Import confirmé.';
        // The categories were worked out again when writing (R-18): rules changed since the preview give others.
        $given = ImportRow::query()->toBase()->where('import_rows.import_id', $this->importId)->where('outcome', RowOutcome::Created->value)
            ->join('transactions', 'transactions.id', '=', 'import_rows.transaction_id')->pluck('transactions.category_id', 'import_rows.position')->all();
        if ($this->shownCategories !== '' && ! hash_equals($this->shownCategories, self::mark($given))) {
            $this->notice = 'Import confirmé. Les règles de catégorisation ont changé depuis l’affichage de la vérification : certaines opérations ont reçu une autre catégorie que celle qui était prévue. Les lignes du relevé, ci-dessous, montrent la catégorie que chacune a reçue.';
            $this->allLines = true;
        }
        $this->shownCategories = '';
    }

    public function abandon(): void
    {
        $this->begin();
        try {
            $this->draft()->abandon();
        } catch (DomainException $refusal) {
            $this->addError('import', $refusal->getMessage());

            return;
        }
        session()->flash('status', 'Import abandonné : son fichier est effacé, le registre n’a pas changé.');
        $this->redirectRoute('imports');
    }

    public function cancel(): void
    {
        $this->begin();
        try {
            $fate = $this->import()->cancel();
        } catch (DomainException $refusal) {
            $this->addError('import', $refusal->getMessage());

            return;
        }
        $this->confirmingCancellation = false;
        $kept = count($fate['corrected']) + count($fate['transfer']) + count($fate['shared']);
        $this->notice = 'Import annulé : '.count($fate['remove']).' opération(s) placée(s) dans les opérations supprimées, '.$kept.' conservée(s).';
    }

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    public function showAllLines(): void
    {
        $this->allLines = true;
    }

    public function render(): View
    {
        $import = $this->import();
        $data = ['import' => $import, 'profiles' => new Collection, 'sample' => null, 'summary' => null, 'rows' => null, 'pending' => new Collection, 'lines' => new Collection,
            'fate' => null, 'suspected' => 0, 'computed' => null, 'proposals' => [], 'categories' => new Collection, 'previous' => null, 'asBefore' => false];
        if ($import->isDraft() && $import->format === 'csv') {
            $data['previous'] = $import->previousReading();
            $data['asBefore'] = $data['previous'] !== null && $this->sameSettings($data['previous']->settings, $this->mapping ? $this->settingsFromForm() : $import->settings);
        }

        if ($import->isDraft() && $this->mapping) {
            $data['profiles'] = ImportProfile::query()->orderBy('name')->get();
            try {
                $form = $this->settingsFromForm();
                $data['sample'] = CsvReader::sample(Import::findOrNotFound($import->id)->content(), (string) $form['delimiter'], (string) $form['encoding'], (bool) $form['has_header'], (int) $form['skip_lines']);
            } catch (UnreadableStatement|DomainException $refusal) {
                $this->addError('sample', $refusal->getMessage());
            }
        } else {
            $data['summary'] = $this->summary($import);
            // Importing without the invalid lines is accepted for one preview: another one shown, it is asked again.
            $state = $import->isDraft() ? $import->state() : '';
            $this->withoutInvalid = $this->withoutInvalid && $state !== '' && hash_equals($state, $this->seen);
            $this->seen = $state;
            if ($import->isDraft()) {
                // The lines a person must decide, apart, so that nobody has to look for them among the others.
                $data['pending'] = $import->rows()->where('classification', RowMatch::Ambiguous->value)->get();
                $data['proposals'] = $this->proposals($import);
                $this->shownCategories = self::mark(array_map(fn (array $proposal) => $proposal[0], $data['proposals']));
            }
            if ($this->allLines || RowMatch::tryFrom($this->show) !== null) {
                $data['rows'] = $import->rows()
                    ->when(RowMatch::tryFrom($this->show) !== null, fn ($rows) => $rows->where('classification', $this->show))
                    ->paginate(self::PER_PAGE);
            }
            // The transactions the lines shown point to, among those the reader sees: in the account of
            // the import, or moved since to another account of the same people.
            $ids = collect($data['rows']?->items() ?? [])->concat($data['pending'])
                ->flatMap(fn (ImportRow $row) => [...($row->candidates ?? []), $row->transaction_id])->filter()->unique()->values();
            $data['lines'] = Transaction::withTrashed()->with(['account', 'category.parent'])->whereKey($ids)->get()->keyBy('id');
            $data['categories'] = Category::query()->with('parent')
                ->whereKey(collect($data['proposals'])->pluck(0)->filter()->unique()->values())->get()->keyBy('id');
        }
        if (! $import->isDraft()) {
            if ($import->statement_balance_on !== null) {
                $data['computed'] = $import->account->balanceOn($import->statement_balance_on);
            }
            if ($import->isConfirmed()) {
                $data['fate'] = $this->confirmingCancellation ? $import->cancellation() : null;
                $data['suspected'] = Transfer::query()->whereNull('confirmed_at')
                    ->whereHas('transactions', fn ($line) => $line->whereIn('transactions.id', $import->rows()->toBase()->reorder()->where('outcome', RowOutcome::Created->value)->select('transaction_id')))
                    ->count();
            }
        }

        return view('livewire.import-page', $data);
    }

    /**
     * What the preview announces, and what the report states: counts by classification and by
     * what is (or will be) done, totals in and out, period covered.
     *
     * @return array<string, mixed>
     */
    private function summary(Import $import): array
    {
        // Plain rows, a few columns: a statement may hold thousands of lines, and this runs at every display.
        $summary = ['lines' => 0, 'classes' => [], 'outcomes' => [], 'in' => 0, 'out' => 0, 'created_in' => 0, 'created_out' => 0, 'skipped_deleted' => 0, 'from' => null, 'to' => null, 'sign_mismatches' => 0, 'reasons' => []];
        // With each line, whether the transaction it is tied to is removed: what confirming makes of it depends on it (ImportRow::tiedToRemoved()).
        $removed = DB::table('transactions')->select('deleted_at')->whereColumn('transactions.id', 'import_rows.transaction_id')->whereNotNull('deleted_at');
        foreach ($import->rows()->toBase()->reorder()->select(['booked_on', 'amount_cents', 'error', 'classification', 'decision', 'outcome'])->selectRaw('exists('.$removed->toSql().') as removed')->get() as $row) {
            $outcome = $row->outcome ?? ImportRow::plan(RowMatch::tryFrom((string) $row->classification), $row->decision, (bool) $row->removed)->value ?? 'undecided';
            $summary['lines']++;
            $summary['classes'][$row->classification] = ($summary['classes'][$row->classification] ?? 0) + 1;
            $summary['outcomes'][$outcome] = ($summary['outcomes'][$outcome] ?? 0) + 1;
            // Of the lines set aside, those deleted before — found so, or tied by their user to a removed transaction:
            // a line deleted before that its user recreates is not one.
            $deletedBefore = $row->classification === RowMatch::Deleted->value || ($row->classification === RowMatch::Ambiguous->value && $row->decision === 'match');
            $summary['skipped_deleted'] += $deletedBefore && $outcome === RowOutcome::Skipped->value ? 1 : 0;
            if ($row->error !== null) {
                $summary['sign_mismatches'] += str_contains($row->error, CsvReader::DEBIT_SIGN_MISMATCH) ? 1 : 0;
                // The day of a line dated after today is written in its reason: left out here, so that these lines count together.
                $reason = (string) preg_replace('/ \(\d{2}\/\d{2}\/\d{4}\)/', '', $row->error);
                $summary['reasons'][$reason] = ($summary['reasons'][$reason] ?? 0) + 1;

                continue;
            }
            $cents = (int) $row->amount_cents;
            $summary[$cents > 0 ? 'in' : 'out'] += $cents;
            if ($outcome === RowOutcome::Created->value) {
                $summary[$cents > 0 ? 'created_in' : 'created_out'] += $cents;
            }
            $summary['from'] = min($summary['from'] ?? $row->booked_on, $row->booked_on);
            $summary['to'] = max($summary['to'] ?? $row->booked_on, $row->booked_on);
        }
        $summary['from'] = $summary['from'] === null ? null : CarbonImmutable::parse($summary['from']);
        $summary['to'] = $summary['to'] === null ? null : CarbonImmutable::parse($summary['to']);
        arsort($summary['reasons']);

        return $summary;
    }

    /**
     * The category each line that confirming would create takes from the rules as they are now (R-18),
     * worked out by the very function that confirming calls: a proposal, recomputed at each display,
     * which writes nothing and learns nothing.
     *
     * @return array<int, array{0: ?string, 1: ?CategorySource}> by position of the line
     */
    private function proposals(Import $import): array
    {
        $created = $import->rows()->toBase()->reorder()->whereNull('error')->orderBy('position')
            ->get(['position', 'label', 'amount_cents', 'classification', 'decision'])
            ->filter(fn (object $row) => ImportRow::plan(RowMatch::tryFrom((string) $row->classification), $row->decision) === RowOutcome::Created)->values();
        if ($created->isEmpty()) {
            return [];
        }
        $answers = Categorizer::forLines($import->account, $created->map(fn (object $row) => [
            LabelKey::of($row->label !== '' ? $row->label : Import::NO_LABEL), (int) $row->amount_cents,
        ])->all());

        return array_combine($created->map(fn (object $row) => (int) $row->position)->all(), $answers);
    }

    /**
     * @param  array<int|string, ?string>  $categories  category (or none) by position of the line
     */
    private static function mark(array $categories): string
    {
        ksort($categories);

        return md5((string) json_encode($categories));
    }

    /**
     * Whether two sets of CSV settings read a file the same way.
     *
     * @param  array<string, mixed>|null  $one
     * @param  array<string, mixed>|null  $other
     */
    private function sameSettings(?array $one, ?array $other): bool
    {
        try {
            return $one !== null && $other !== null && CsvProfile::fromArray($one)->toArray() === CsvProfile::fromArray($other)->toArray();
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** The import of this page, as the current user may see it; "not found" otherwise. */
    private function import(): Import
    {
        $import = Str::isUuid($this->importId) ? Import::query()->withoutFile()->with(['account', 'user', 'canceller'])->find($this->importId) : null;
        abort_if($import === null, 404);

        return $import;
    }

    private function draft(): Import
    {
        $import = Import::findOrNotFound($this->importId);
        abort_unless($import->isDraft(), 404);

        return $import;
    }

    private function begin(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
    }

    /**
     * What the file suggests (App\Imports\CsvSniffer). The two separators of its amounts are proposed
     * together, from every amount of the file, or not at all: the decimal separator the first lines
     * show is not proposed alone. A thousands separator its amounts are written with is kept apart
     * too: it is said next to that field when the settings of a profile, or of an earlier reading,
     * state another one — never put in their place. A file that writes none says nothing against a
     * setting: its amounts are read the same with any.
     *
     * @return array<string, mixed> some keys of App\Imports\CsvProfile::toArray()
     */
    private function suggested(string $content): array
    {
        $found = CsvSniffer::suggest($content);
        $separators = CsvSniffer::separators($content, $found);
        unset($found['decimal_separator']);
        $this->fileThousands = $separators['thousands_separator'] ?? '';
        $this->fileDecimal = $separators['decimal_separator'] ?? '';

        return $separators + $found;
    }

    /**
     * @param  array<string, mixed>  $settings  as App\Imports\CsvProfile::toArray(), possibly partial
     * @return array<string, mixed> every field of the form, as text
     */
    private function formOf(array $settings): array
    {
        return [
            'delimiter' => (string) ($settings['delimiter'] ?? ';'),
            'encoding' => (string) ($settings['encoding'] ?? 'UTF-8'),
            'has_header' => ($settings['has_header'] ?? true) ? '1' : '0',
            'skip_lines' => (string) ($settings['skip_lines'] ?? 0),
            'date_format' => (string) ($settings['date_format'] ?? ''),
            'decimal_separator' => (string) ($settings['decimal_separator'] ?? ''),
            // Never assumed: without a proposal the field stays empty, and the user chooses.
            'thousands_separator' => match ($settings['thousands_separator'] ?? null) {
                null => '',
                '' => self::NO_THOUSANDS,
                default => (string) $settings['thousands_separator'],
            },
            'date_column' => (string) ($settings['date_column'] ?? ''),
            'label_column' => (string) (($settings['label_columns'] ?? [])[0] ?? ''),
            'label_column_2' => (string) (($settings['label_columns'] ?? [])[1] ?? ''),
            'amounts' => isset($settings['debit_column']) ? 'two' : 'one',
            'amount_column' => (string) ($settings['amount_column'] ?? ''),
            'debit_column' => (string) ($settings['debit_column'] ?? ''),
            'credit_column' => (string) ($settings['credit_column'] ?? ''),
            'invert_sign' => ($settings['invert_sign'] ?? false) ? '1' : '0',
            'reference_column' => (string) ($settings['reference_column'] ?? ''),
            'debit_sign' => (string) ($settings['debit_sign'] ?? ''),   // never proposed: stated by the user
            'reference_is_unique' => ($settings['reference_is_unique'] ?? false) ? '1' : '0',
        ];
    }

    /**
     * @return array<string, mixed> the form, as App\Imports\CsvProfile::fromArray() reads it
     */
    private function settingsFromForm(): array
    {
        $text = fn (string $field): string => is_string($this->settings[$field] ?? null) ? $this->settings[$field] : '';
        $two = $text('amounts') === 'two';

        return [
            'delimiter' => $text('delimiter'),
            'encoding' => $text('encoding'),
            'has_header' => $text('has_header') === '1',
            'skip_lines' => ctype_digit($text('skip_lines')) ? min((int) $text('skip_lines'), 1000) : 0,
            'date_format' => $text('date_format'),
            'decimal_separator' => $text('decimal_separator'),
            'thousands_separator' => $text('thousands_separator') === self::NO_THOUSANDS ? '' : $text('thousands_separator'),
            'date_column' => $text('date_column'),
            'label_columns' => array_values(array_filter([$text('label_column'), $text('label_column_2')], fn (string $column) => $column !== '')),
            'amount_column' => $two ? null : $text('amount_column'),
            'debit_column' => $two ? $text('debit_column') : null,
            'credit_column' => $two ? $text('credit_column') : null,
            'invert_sign' => ! $two && $text('invert_sign') === '1',
            'reference_column' => $text('reference_column'),
            'debit_sign' => $two ? $text('debit_sign') : null,
            'reference_is_unique' => $text('reference_is_unique') === '1',
        ];
    }
}
