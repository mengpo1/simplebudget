<?php

namespace App\Models;

use App\Enums\RowMatch;
use App\Enums\RowOutcome;
use App\Enums\TransactionKind;
use App\Imports\CsvProfile;
use App\Imports\CsvReader;
use App\Imports\CsvSniffer;
use App\Imports\Matcher;
use App\Imports\OfxReader;
use App\Imports\Statement;
use App\Imports\StatementLine;
use App\Imports\UnreadableStatement;
use App\Models\Concerns\IdentifiedByUuid;
use App\Models\Scopes\VisibleToCurrentUser;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;

/**
 * One statement brought into one account (AD-015; docs/FINANCE.md R-14 to R-16).
 *
 * A draft holds the file and, once read, its lines compared with the register: nothing exists in
 * the register yet. Confirming writes everything at once, or nothing. A confirmed import is kept
 * with its lines as the trace of what the bank said and of what was done with it; it can be
 * cancelled, which never removes a transaction that existed before or that something else justifies.
 *
 * The engine does not know where a statement comes from: a file today (CSV, OFX), a bank
 * connection later. Both give an App\Imports\Statement, and everything after is common.
 *
 * @property string $id
 * @property string $account_id
 * @property int $user_id
 * @property string $filename
 * @property string $format
 * @property string $source_hash
 * @property string|null $source
 * @property string|null $profile_name
 * @property array<string, mixed>|null $settings
 * @property string $status
 * @property int|null $statement_balance_cents
 * @property CarbonImmutable|null $statement_balance_on
 * @property CarbonImmutable|null $previewed_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $cancelled_by
 * @property list<string>|null $repeated_references
 * @property CarbonImmutable $created_at
 */
#[ScopedBy(VisibleToCurrentUser::class)]
class Import extends Model
{
    use IdentifiedByUuid;

    public const MAX_BYTES = 5 * 1024 * 1024;

    public const DRAFT_DAYS = 7;

    /** Two halves of a transfer between two banks are rarely dated the same day. */
    public const TRANSFER_DAYS = 5;

    /** The label a line created without one takes: the categories proposed before confirming read it too. */
    public const NO_LABEL = '(sans libellé)';

    /** The columns of a line that the rules need: everything but the fields of origin, which may be large. */
    private const LIGHT = ['id', 'import_id', 'position', 'booked_on', 'amount_cents', 'label', 'reference', 'error', 'classification', 'candidates', 'decision', 'outcome', 'transaction_id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'draft'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'repeated_references' => 'array',
            'statement_balance_cents' => 'integer',
            'statement_balance_on' => 'immutable_date',
            'previewed_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return HasMany<ImportRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class)->orderBy('position');
    }

    /**
     * Everything but the file itself, which only reading it needs.
     *
     * @param  Builder<Import>  $query
     */
    public function scopeWithoutFile(Builder $query): void
    {
        $query->select(array_map($this->qualifyColumn(...), [
            'id', 'account_id', 'user_id', 'filename', 'format', 'source_hash', 'profile_name', 'settings', 'status', 'statement_balance_cents',
            'statement_balance_on', 'previewed_at', 'confirmed_at', 'cancelled_at', 'cancelled_by', 'repeated_references', 'created_at', 'updated_at',
        ]));
    }

    /**
     * A draft left unfinished keeps a statement file for nothing: after DRAFT_DAYS days it is
     * erased, whoever it belongs to. Nothing is read; the register was never touched by a draft.
     */
    public static function purgeStaleDrafts(): void
    {
        self::withoutGlobalScope(VisibleToCurrentUser::class)->where('status', 'draft')
            ->where('created_at', '<', self::draftsKeptSince())->delete();
    }

    /**
     * The moment before which a draft is stale: the page of the imports erases it when opened,
     * so nothing that leads there counts it.
     */
    public static function draftsKeptSince(): CarbonImmutable
    {
        return CarbonImmutable::now()->subDays(self::DRAFT_DAYS);
    }

    /**
     * Whether the references of this import name operations one by one. An OFX file does: its
     * FITID is the identifier of the operation. A column of a CSV file does only when its profile
     * says so: a reference of another kind (a mandate, a card number, a short label) is kept with
     * each line but never makes a duplicate certain, nor two lines different (R-15).
     */
    public function identifiesOperations(): bool
    {
        return $this->format === 'ofx' || (bool) ($this->settings['reference_is_unique'] ?? false);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isConfirmed(): bool
    {
        return $this->status === 'confirmed';
    }

    /**
     * Whether the same file was already imported into this account: said to the user, never
     * used to drop a line.
     */
    public function repeatsAnEarlierFile(): bool
    {
        return self::query()->where('account_id', $this->account_id)->where('status', 'confirmed')
            ->where('source_hash', $this->source_hash)->whereKeyNot($this->id)->exists();
    }

    /**
     * The import whose CSV settings this draft starts from (DESIGN.md §4.4): the last one its author
     * confirmed on the same account. Never another person's, never another account's, never a draft
     * nor an import cancelled since; null when there is none. The time of a confirmation is kept to
     * the second: every import confirmed in that last second is looked at, and unless they all say the
     * same settings none is taken. Among imports that say the same, the one returned, and the name of
     * the profile it carries (kept only when they all carry it), do not depend on their identifiers.
     */
    public function previousReading(): ?self
    {
        $eligible = fn () => self::query()->withoutFile()
            ->where('account_id', $this->account_id)->where('user_id', $this->user_id)->where('user_id', Auth::id())
            ->where('status', 'confirmed')->where('format', 'csv')->whereNotNull('settings')->whereKeyNot($this->id);
        $last = $eligible()->max('confirmed_at');
        if ($last === null) {
            return null;
        }
        $tied = $eligible()->where('confirmed_at', $last)->get()
            ->sortBy(fn (self $import) => [$import->filename, $import->profile_name ?? ''])->values();
        if ($tied->map(fn (self $import) => self::normalised($import->settings))->unique()->count() > 1) {
            return null;
        }
        $previous = $tied->first();
        if ($tied->pluck('profile_name')->unique()->count() > 1) {
            $previous->profile_name = null;   // read only, never saved: which name would depend on nothing
        }

        return $previous;
    }

    /**
     * Settings as a reading uses them, for comparing two of them; as stored when they no longer read.
     *
     * @param  array<string, mixed>|null  $settings
     */
    private static function normalised(?array $settings): string
    {
        try {
            return (string) json_encode(CsvProfile::fromArray($settings ?? [])->toArray());
        } catch (InvalidArgumentException) {
            return (string) json_encode($settings);
        }
    }

    /**
     * The saved profile of its author this import was read with, while that profile still says the same
     * settings; null otherwise: a name goes with settings only as long as they are the same.
     */
    public function namedProfile(): ?ImportProfile
    {
        $named = $this->profile_name === null ? null : ImportProfile::query()->where('name', $this->profile_name)->first();
        try {
            return $named !== null && $named->csv()->toArray() === CsvProfile::fromArray($this->settings ?? [])->toArray() ? $named : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Reads a CSV draft not read yet with the settings of its previous reading, as they are, when the
     * file does not contradict them: when the amounts of the file show without doubt separators that
     * are not those settings (a file written with no thousands separator says nothing against any), or
     * when the file cannot be read so, the draft is left unread, and its author states how to read it.
     * Nothing is written in the register: the preview shows what was read, and every setting can be
     * changed before confirming. Returns whether the draft was read.
     */
    public function readAsBefore(): bool
    {
        $previous = $this->format === 'csv' && $this->previewed_at === null ? $this->previousReading() : null;
        if ($previous === null) {
            return false;
        }
        try {
            $profile = CsvProfile::fromArray($previous->settings ?? []);
            $settings = $profile->toArray();
            $shown = CsvSniffer::separators($this->content(), $settings);
            if ($shown !== [] && ($shown['decimal_separator'] !== $settings['decimal_separator']
                || ($shown['thousands_separator'] !== '' && $shown['thousands_separator'] !== $settings['thousands_separator']))) {
                return false;
            }
            $this->read($profile, $previous->namedProfile()?->name);
        } catch (InvalidArgumentException|UnreadableStatement|DomainException) {
            return false;
        }

        return true;
    }

    /**
     * Receives a file for an account: a draft, private to its author. An OFX file describes
     * itself and is read at once; a CSV file waits for its profile (read()).
     */
    public static function start(Account $account, string $filename, string $content): self
    {
        Gate::authorize('update', $account);
        $author = Auth::user();
        if (! $author instanceof User) {
            throw new AuthorizationException;
        }
        if ($account->isArchived()) {
            throw new DomainException('Un compte archivé ne reçoit pas de nouvelle opération.');
        }
        if ($content === '') {
            throw new UnreadableStatement('Ce fichier est vide.');
        }
        if (strlen($content) > self::MAX_BYTES) {
            throw new UnreadableStatement('Ce fichier dépasse la taille autorisée (5 Mo).');
        }

        return DB::transaction(function () use ($account, $author, $filename, $content) {
            $import = new self;
            $import->account_id = $account->id;
            $import->user_id = $author->id;
            $import->filename = mb_substr(mb_scrub(basename(str_replace('\\', '/', $filename)), 'UTF-8'), 0, 255) ?: 'relevé';
            $import->format = OfxReader::looksLikeOfx($content) ? 'ofx' : 'csv';
            $import->source = base64_encode($content);
            $import->source_hash = hash('sha256', $content);
            $import->save();

            if ($import->format === 'ofx') {
                $import->read();
            } else {
                // Refused now rather than at the next step when it is not a text file at all.
                CsvReader::assertText($content);
            }

            return $import;
        });
    }

    /**
     * The content of the file while the import is a draft; it is erased afterwards.
     */
    public function content(): string
    {
        $content = base64_decode((string) $this->source, true);
        if ($this->source === null || $content === false) {
            throw new DomainException('Le fichier de cet import n’est plus disponible.');
        }

        return $content;
    }

    /**
     * Reads the file of a draft (again, when the CSV profile changes) and compares its lines with
     * the register. Earlier choices on its lines are forgotten. Nothing is written in the register.
     */
    public function read(?CsvProfile $profile = null, ?string $profileName = null): void
    {
        DB::transaction(function () use ($profile, $profileName) {
            $this->lockOwnDraft();
            $statement = match (true) {
                $this->format === 'ofx' => OfxReader::read($this->content()),
                $profile !== null => CsvReader::read($this->content(), $profile),
                default => throw new LogicException('A CSV file is read with a profile.'),
            };
            // A statement is at least one line, or a balance with its day: with neither, there is nothing
            // to import and nothing to compare (AD-031). An OFX file with no operation comes to this.
            if ($statement->lines === [] && ($statement->balanceCents === null || $statement->balanceOn === null)) {
                throw new UnreadableStatement('Ce relevé ne contient ni opération ni solde daté : il n’y a rien à importer.');
            }
            // Known before the lines are compared: whether their references may be trusted depends on it.
            $this->settings = $profile?->toArray();
            // A line dated after today is not an operation yet (AD-022): invalid, with its reason, like
            // a line that cannot be read. The other lines of the statement are imported without it.
            $read = array_map(fn (StatementLine $line) => $line->isValid() && $line->bookedOn !== null && Transaction::isFutureDay($line->bookedOn->toDateString())
                ? new StatementLine($line->position, null, null, $line->label, $line->reference, $line->raw, self::notYet($line->bookedOn))
                : $line, $statement->lines);

            $lines = [];
            foreach ($read as $line) {
                if ($line->isValid()) {
                    $lines[] = [
                        'position' => $line->position, 'booked_on' => $line->bookedOn->toDateString(),
                        'amount_cents' => $line->amountCents, 'label' => $line->label, 'reference' => $line->reference,
                    ];
                }
            }
            $matches = $this->matches($lines);

            ImportRow::query()->where('import_id', $this->id)->delete();
            foreach (array_chunk($read, 500) as $chunk) {
                ImportRow::query()->insert(array_map(function (StatementLine $line) use ($matches) {
                    [$match, $candidates] = $line->isValid() ? $matches[$line->position] : [RowMatch::Invalid, []];

                    return [
                        'import_id' => $this->id,
                        'position' => $line->position,
                        'booked_on' => $line->isValid() ? $line->bookedOn->toDateString() : null,
                        'amount_cents' => $line->isValid() ? $line->amountCents : null,
                        'label' => $line->label,
                        'reference' => $line->reference,
                        'raw' => json_encode($line->raw, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                        'error' => $line->isValid() ? null : ($line->error ?? 'Ligne illisible.'),
                        'classification' => $match->value,
                        'candidates' => json_encode($candidates, JSON_THROW_ON_ERROR),
                    ];
                }, $chunk));
            }

            $this->profile_name = $profileName;
            $this->statement_balance_cents = $statement->balanceOn === null ? null : $statement->balanceCents;
            $this->statement_balance_on = $statement->balanceCents === null ? null : $statement->balanceOn;
            $this->previewed_at = CarbonImmutable::now();
            $this->save();
        });
    }

    /**
     * Compares the lines again with the register as it is now, and records what changed: the
     * choices made on a line whose comparison changed are forgotten. Returns how many lines changed.
     * The day of each line is checked again too (AD-022): one that is after today — the preview is
     * older than this rule, or the day is not the one the preview saw — becomes invalid, and counts
     * as changed, so that confirming never writes it.
     */
    public function classify(): int
    {
        return DB::transaction(function () {
            $rows = $this->rows()->get(self::LIGHT);
            foreach ($rows as $row) {
                if ($row->error === null && $row->booked_on !== null && Transaction::isFutureDay($row->booked_on->toDateString())) {
                    // Like any invalid line: nothing half-read is kept, the fields of the file are.
                    $row->forceFill(['error' => self::notYet($row->booked_on), 'booked_on' => null, 'amount_cents' => null]);
                }
            }
            $matches = $this->matches($rows->filter(fn (ImportRow $row) => $row->error === null)->map(fn (ImportRow $row) => [
                'position' => $row->position, 'booked_on' => $row->booked_on->toDateString(),
                'amount_cents' => $row->amount_cents, 'label' => $row->label, 'reference' => $row->reference,
            ])->values()->all());

            $changed = 0;
            foreach ($rows as $row) {
                [$match, $candidates] = $row->error === null ? $matches[$row->position] : [RowMatch::Invalid, []];
                if ($row->classification !== $match || $row->candidates !== $candidates) {
                    $row->classification = $match;
                    $row->candidates = $candidates;
                    $row->decision = null;
                    $row->transaction_id = null;
                    $row->save();
                    $changed++;
                }
            }

            return $changed;
        });
    }

    /**
     * The user overrules, for one line, what its classification proposes: create it, tie it to a
     * transaction proposed for it, or leave it out. Null comes back to the proposal.
     */
    public function decide(int $position, ?string $decision, ?string $transactionId = null): void
    {
        DB::transaction(function () use ($position, $decision, $transactionId) {
            $this->lockOwnDraft();
            $row = $this->rows()->where('position', $position)->first();
            $possible = match ($row?->classification) {
                RowMatch::Deleted, RowMatch::New => ['create', 'skip'],
                RowMatch::Probable, RowMatch::Ambiguous => ['match', 'create', 'skip'],
                default => [],
            };
            if ($row === null || ($decision !== null && ! in_array($decision, $possible, true))) {
                throw new DomainException('Ce choix n’est pas possible pour cette ligne.');
            }

            $target = null;
            if ($decision === 'match' && $row->classification === RowMatch::Ambiguous) {
                if (! in_array($transactionId, $row->candidates ?? [], true)) {
                    throw new DomainException('Choisissez une des transactions proposées pour cette ligne.');
                }
                // A transaction is tied to one line of a statement at most.
                if ($this->rows()->where('position', '!=', $position)->where('decision', 'match')->where('transaction_id', $transactionId)->exists()) {
                    throw new DomainException('Cette transaction est déjà rapprochée d’une autre ligne de ce relevé.');
                }
                $target = $transactionId;
            }
            $row->decision = $decision;
            $row->transaction_id = $target;
            $row->save();
        });
    }

    /**
     * Writes the import in the register, at once or not at all. The account is locked meanwhile:
     * two imports into one account follow each other, and the second is compared with what the
     * first wrote. If the register changed since the preview, or if one of its lines is by now dated
     * after today (AD-022), nothing is written: the preview is refreshed and the user looks at it again.
     *
     * A statement with lines that cannot be imported is confirmed only when the user accepts, on the
     * preview shown ($seen), to import it without them; one that has no valid line at all is refused.
     */
    public function confirm(?string $seen = null, bool $withoutInvalid = false): void
    {
        if ($withoutInvalid && $seen === null) {
            throw new LogicException('Importing without the invalid lines is accepted on a preview that was shown.');
        }
        $stale = DB::transaction(function () use ($seen, $withoutInvalid) {
            $account = Account::query()->whereKey($this->account_id)->lockForUpdate()->first();
            if ($account === null) {
                throw new DomainException('Cet import n’existe pas, ou n’est plus un brouillon.');
            }
            Gate::authorize('update', $account);
            $this->lockOwnDraft();
            if ($this->previewed_at === null) {
                throw new DomainException('Cet import n’a pas encore été prévisualisé.');
            }
            if ($account->isArchived()) {
                throw new DomainException('Un compte archivé ne reçoit pas de nouvelle opération.');
            }
            // What is confirmed is what the screen showed: read again elsewhere, or decided otherwise
            // in another window, the draft must be looked at again.
            if ($seen !== null && ! hash_equals($this->state(), $seen)) {
                throw new DomainException('Cet import a changé depuis l’affichage de cette page : vérifiez la prévisualisation avant de confirmer.');
            }
            if ($this->classify() > 0) {
                return true;
            }

            $rows = $this->rows()->get(self::LIGHT);
            $invalid = $rows->filter(fn (ImportRow $row) => $row->classification === RowMatch::Invalid)->count();
            // A statement without any line gives a dated balance, or read() refused it: nothing is invalid in it, and
            // confirming it keeps that balance, to be compared with the register.
            if ($invalid > 0 && $invalid === $rows->count()) {
                throw new DomainException('Aucune ligne de ce relevé ne peut être importée : il n’y a rien à confirmer.');
            }
            if ($invalid > 0 && ! $withoutInvalid) {
                throw new DomainException($invalid.' ligne(s) de ce relevé ne peuvent pas être importées : acceptez explicitement l’import sans elles, ou corrigez d’abord leur lecture.');
            }

            // Whether each transaction an ambiguous line is tied to is removed, as the register is now.
            $rows->filter(fn (ImportRow $row) => $row->decision === 'match' && $row->transaction_id !== null)->load('transaction');
            $plan = $tied = $new = [];
            foreach ($rows as $index => $row) {
                $outcome = $row->planned();
                if ($outcome === null) {
                    throw new DomainException('Des lignes restent à trancher : rapprochez-les, créez-les ou ignorez-les.');
                }
                $target = $row->target();
                if ($target !== null) {
                    if (isset($tied[$target])) {
                        throw new DomainException('Deux lignes sont rapprochées de la même transaction : corrigez l’un des choix.');
                    }
                    $tied[$target] = true;
                }
                $plan[$index] = [$row, $outcome, $target];
                if ($outcome === RowOutcome::Created) {
                    $new[$index] = [
                        'amount_cents' => $row->amount_cents,
                        'booked_on' => $row->booked_on->toDateString(),
                        'label' => $row->label !== '' ? $row->label : self::NO_LABEL,
                    ];
                }
            }

            // Every new line and its history, written together (Transaction::recordMany).
            $created = Transaction::recordMany($account, array_values($new));
            $createdFor = array_combine(array_keys($new), $created);
            $done = [];
            foreach ($plan as $index => [$row, $outcome, $target]) {
                array_push($done, $row->id, $outcome->value, $createdFor[$index] ?? $target);
            }
            foreach (array_chunk($done, 3 * 500) as $chunk) {
                $values = implode(', ', array_fill(0, intdiv(count($chunk), 3), '(?::bigint, ?::varchar, ?::uuid)'));
                DB::update("update import_rows set outcome = v.outcome, transaction_id = v.transaction_id from (values {$values}) as v(id, outcome, transaction_id) where import_rows.id = v.id", $chunk);
            }

            $this->status = 'confirmed';
            $this->confirmed_at = CarbonImmutable::now();
            $this->source = null;   // the file is no longer needed: its lines are kept, not the file
            $this->save();
            // What this import proves about references stays with it whatever becomes of it, cancelled
            // or not (R-15): those of its lines that several transactions now carry repeat, for good.
            $this->repeated_references = $this->standingRows()->whereNotNull('reference')->groupBy('reference')
                ->havingRaw('count(distinct transaction_id) > 1 and bool_or(import_id = ?)', [$this->id])
                ->orderBy('reference')->pluck('reference')->all() ?: null;
            $this->save();
            $this->proposeTransfers($created);

            return false;
        });

        if ($stale) {
            throw new DomainException('Cette prévisualisation n’est plus à jour — le registre de ce compte a changé, ou l’une de ses lignes est désormais datée dans le futur : vérifiez-la de nouveau avant de confirmer.');
        }
    }

    /**
     * A mark of what the preview shows — the lines as read, compared and decided. The screen keeps
     * it and gives it back to confirm(): confirming what was not shown is refused. Each reading of
     * the file writes its lines anew, under new identifiers: read again, even to the same lines,
     * the draft has another mark.
     */
    public function state(): string
    {
        $mark = DB::selectOne(
            // The state of the transaction a line is tied to is part of what was shown: removed or restored since, the line is set aside or matched (R-16).
            "select md5(coalesce(string_agg(concat_ws('|', id, position, coalesce(booked_on::text, '-'), coalesce(amount_cents::text, '-'), label, classification, candidates::text, coalesce(decision, '-'), coalesce(transaction_id::text, '-'), (select (t.deleted_at is not null)::text from transactions t where t.id = import_rows.transaction_id)), ';' order by position), '')) as mark from import_rows where import_id = ?",
            [$this->id],
        );

        return (string) $mark->mark;
    }

    /**
     * Gives up a draft: the file and its lines are erased; the register was never touched.
     */
    public function abandon(): void
    {
        DB::transaction(function () {
            $this->lockOwnDraft();
            self::query()->whereKey($this->id)->delete();
        });
    }

    /**
     * What cancelling this import would do, transaction by transaction: shown before the user
     * confirms, and applied by cancel(). Only a transaction this import created can be removed,
     * and only when nothing else speaks for it.
     *
     * @return array{remove: list<string>, corrected: list<string>, transfer: list<string>, shared: list<string>, already_removed: int, untouched: int}
     */
    public function cancellation(): array
    {
        $fate = ['remove' => [], 'corrected' => [], 'transfer' => [], 'shared' => [], 'already_removed' => 0, 'untouched' => 0];
        $rows = $this->rows()->whereNotNull('transaction_id')->get(self::LIGHT);
        $fate['untouched'] = $rows->where('outcome', '!=', RowOutcome::Created)->count();
        $createdRows = $rows->where('outcome', RowOutcome::Created);
        $ids = $createdRows->pluck('transaction_id')->all();

        $lines = Transaction::withTrashed()->whereKey($ids)->get()->keyBy('id');
        $inTransfer = Transaction::query()->whereKey($ids)->inConfirmedTransfer()->pluck('id')->flip();
        $shared = ImportRow::query()->whereIn('transaction_id', $ids)->where('import_id', '!=', $this->id)
            ->whereIn('import_id', self::query()->where('status', 'confirmed')->select('id'))->pluck('transaction_id')->flip();

        foreach ($createdRows as $row) {
            $line = $lines->get($row->transaction_id);
            match (true) {
                $line === null || $line->trashed() => $fate['already_removed']++,
                $shared->has($line->id) => $fate['shared'][] = $line->id,
                $inTransfer->has($line->id) => $fate['transfer'][] = $line->id,
                // Created with the values of the bank: any difference is a correction made by hand.
                $line->account_id !== $this->account_id || $line->amount_cents !== $row->amount_cents
                    || ! $line->booked_on->equalTo($row->booked_on) || $line->label !== ($row->label !== '' ? $row->label : self::NO_LABEL) => $fate['corrected'][] = $line->id,
                default => $fate['remove'][] = $line->id,
            };
        }

        return $fate;
    }

    /**
     * Cancels a confirmed import, at once or not at all: the transactions it created and that
     * nobody touched go to the removed operations (from where each can be restored); every other
     * one stays. Its lines stop counting when later statements are compared with the register —
     * but for what they proved about references: those it saw on several transactions when it was
     * confirmed stay with it, so that cancelling does not make them identifiers again.
     *
     * @return array{remove: list<string>, corrected: list<string>, transfer: list<string>, shared: list<string>, already_removed: int, untouched: int} what was done
     */
    public function cancel(): array
    {
        return DB::transaction(function () {
            $account = Account::query()->whereKey($this->account_id)->lockForUpdate()->first();
            $own = self::query()->whereKey($this->id)->where('status', 'confirmed')->lockForUpdate()->first();
            $canceller = Auth::user();
            if ($account === null || $own === null || ! $canceller instanceof User) {
                throw new DomainException('Cet import n’existe pas, ou n’est pas un import confirmé.');
            }
            Gate::authorize('update', $account);

            $fate = $this->cancellation();
            Transaction::removeMany($fate['remove']);

            $this->status = 'cancelled';
            $this->cancelled_at = CarbonImmutable::now();
            $this->cancelled_by = $canceller->id;
            $this->save();

            return $fate;
        });
    }

    /**
     * Why a line dated after today is not imported, with its day: what the preview and the report say of it.
     */
    private static function notYet(CarbonImmutable $day): string
    {
        return 'Datée dans le futur ('.$day->format('d/m/Y').') : une opération n’est importée qu’à partir de son jour.';
    }

    /**
     * The classification of these lines against the register of the account as it is now.
     *
     * @param  list<array{position: int, booked_on: string, amount_cents: int, label: string, reference: ?string}>  $lines
     * @return array<int, array{0: RowMatch, 1: list<string>}>
     */
    private function matches(array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        // A reference counts in the comparison only where it names one operation (identifiesOperations()).
        // Elsewhere it is kept with the line, shown, and proves nothing; its text only helps to choose
        // between two transactions that nothing else tells apart ("seen_reference").
        $identifies = $this->identifiesOperations();
        $lines = array_map(fn (array $line) => ['seen_reference' => $line['reference'], 'reference' => $identifies ? $line['reference'] : null] + $line, $lines);
        $days = array_column($lines, 'booked_on');
        $from = CarbonImmutable::parse(min($days))->subDays(Matcher::DAYS)->toDateString();
        $to = CarbonImmutable::parse(max($days))->addDays(Matcher::DAYS)->toDateString();
        $references = array_values(array_unique(array_filter(array_column($lines, 'reference'), fn (?string $reference) => $reference !== null)));

        $nearby = Transaction::withTrashed()->toBase()->where('account_id', $this->account_id)->whereBetween('booked_on', [$from, $to])->select('id');
        $imported = $this->standingRows()
            ->where('import_id', '!=', $this->id)
            // By its own day, by its reference, or by the day of its transaction: every line that ties
            // a transaction looked at below must be known, or that transaction would pass for untied.
            ->where(fn ($earlier) => $earlier->whereBetween('booked_on', [$from, $to])->orWhereIn('reference', $references)->orWhereIn('transaction_id', $nearby))
            ->orderBy('id')   // in the order they were imported: between transactions alike, the one tied first is taken first
            ->get(['import_id', 'transaction_id', 'booked_on', 'amount_cents', 'label', 'reference', 'outcome']);
        $statements = $imported->pluck('import_id')->unique()->values();   // older ones first
        $rank = $statements->flip();
        $identifying = self::query()->withoutFile()->whereKey($statements)->get()
            ->filter(fn (self $earlier) => $earlier->identifiesOperations())->pluck('id')->flip();
        // What the imports of this account proved when they were confirmed, cancelled since or not:
        // references that named several transactions.
        $repeating = self::query()->where('account_id', $this->account_id)->whereNotNull('repeated_references')
            ->pluck('repeated_references')->flatten()->unique()->values()->all();

        // The transactions of the account around these days, and those the earlier lines became,
        // wherever they are now: one moved to another account is still the operation of this one.
        $transactions = Transaction::withTrashed()->toBase()
            ->where('kind', TransactionKind::Ordinary->value)
            ->where(fn ($line) => $line
                ->where(fn ($here) => $here->where('account_id', $this->account_id)->whereBetween('booked_on', [$from, $to]))
                ->orWhereIn('id', $imported->pluck('transaction_id')->unique()->values()))
            ->get(['id', 'booked_on', 'amount_cents', 'label', 'deleted_at']);

        return Matcher::classify(
            $lines,
            $transactions->map(fn (object $line) => [
                'id' => $line->id, 'booked_on' => $line->booked_on, 'amount_cents' => (int) $line->amount_cents,
                'label' => $line->label, 'deleted' => $line->deleted_at !== null,
            ])->all(),
            $imported->map(fn (object $earlier) => [
                'transaction_id' => $earlier->transaction_id, 'booked_on' => (string) $earlier->booked_on, 'amount_cents' => (int) $earlier->amount_cents,
                'label' => $earlier->label, 'reference' => $identifying->has($earlier->import_id) ? $earlier->reference : null,
                // The text itself, whatever its nature and whether the line created its transaction or was
                // matched with it: enough to know that a text is carried by several transactions.
                'seen_reference' => $earlier->reference,
                'statement' => $rank[$earlier->import_id], 'created' => $earlier->outcome === RowOutcome::Created->value,
            ])->all(),
            $repeating,
        );
    }

    /**
     * The lines that count when a statement is compared with the register of this account: those
     * of its confirmed imports. A cancelled import no longer counts, except for what it had created
     * and its cancellation kept: such a transaction is still what its line became. What it had only
     * matched is free again, as if that import had never been.
     */
    private function standingRows(): QueryBuilder
    {
        $imports = fn (string $status) => self::query()->where('account_id', $this->account_id)->where('status', $status)->select('id');

        return ImportRow::query()->toBase()
            ->whereNotNull('transaction_id')
            ->where(fn ($standing) => $standing
                ->whereIn('import_id', $imports('confirmed'))
                ->orWhere(fn ($kept) => $kept
                    ->whereIn('import_id', $imports('cancelled'))
                    ->where('outcome', RowOutcome::Created->value)
                    ->whereIn('transaction_id', Transaction::query()->toBase()->select('id'))));
    }

    /**
     * After an import, a line just created and one line of another account may be the two halves
     * of a transfer: opposite amounts, a few days apart, and no other line that could take the
     * place of either. Such a pair becomes a suspected transfer of the person who imports: both
     * lines stay ordinary until that person confirms it, or says it is not one (R-06).
     * Only lines this person sees are looked at, and the other half is only ever taken in an
     * account private to this person: a line of a joint account may be held by the guess of
     * another member, which an automatic proposal must neither reveal (by avoiding it) nor
     * displace (by taking it). Tying such lines stays a deliberate act, on the transfers screen.
     *
     * @param  list<string>  $created
     */
    private function proposeTransfers(array $created): void
    {
        /** @return Builder<Transaction> */
        $free = fn (): Builder => Transaction::query()->ordinary()->where('amount_cents', '!=', 0);
        $near = fn (Transaction $a, Transaction $b): bool => Matcher::daysBetween($a->booked_on->toDateString(), $b->booked_on->toDateString()) <= self::TRANSFER_DAYS;

        $mine = new Collection;
        foreach (array_chunk($created, 5000) as $chunk) {
            $mine = $mine->concat($free()->whereKey($chunk)->get());
        }
        if ($mine->isEmpty()) {
            return;
        }
        $from = $mine->min('booked_on')->subDays(2 * self::TRANSFER_DAYS);
        $to = $mine->max('booked_on')->addDays(2 * self::TRANSFER_DAYS);
        $amounts = $mine->pluck('amount_cents')->unique()->values();

        // Every free line that could be the other half of one of them…
        $halves = $free()->where('account_id', '!=', $this->account_id)->whereBetween('booked_on', [$from, $to])
            ->whereIn('amount_cents', $amounts->map(fn (int $cents) => -$cents))->with('account')->get()->groupBy('amount_cents');
        if ($halves->isEmpty()) {
            return;
        }
        // …and every free line that could take the place of one of mine.
        $rivals = $free()->whereBetween('booked_on', [$from, $to])->whereIn('amount_cents', $amounts)->get()->groupBy('amount_cents');

        foreach ($mine as $line) {
            $possible = ($halves->get(-$line->amount_cents) ?? new Collection)->filter(fn (Transaction $half) => $near($line, $half));
            if ($possible->count() !== 1) {
                continue;
            }
            $half = $possible->first();
            $others = ($rivals->get($line->amount_cents) ?? new Collection)
                ->filter(fn (Transaction $rival) => $rival->account_id !== $half->account_id && $near($rival, $half));
            $mineAlone = $half->account->owner_id === Auth::id() && ! $half->account->isJoint();
            if ($others->count() === 1 && $mineAlone) {
                Transfer::link($line, $half, confirmed: false);
            }
        }
    }

    /**
     * Re-reads this import under lock, as a draft of the current user: anything else is refused
     * the same way, whether it was confirmed meanwhile, belongs to someone else or does not exist.
     */
    private function lockOwnDraft(): void
    {
        $own = self::query()->whereKey($this->id)->where('status', 'draft')->where('user_id', Auth::id())->lockForUpdate()->first();
        if ($own === null) {
            throw new DomainException('Cet import n’existe pas, ou n’est plus un brouillon.');
        }
        $this->setRawAttributes($own->getAttributes(), true);
    }
}
