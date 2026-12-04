<?php

namespace App\Livewire;

use App\Finance\Period;
use App\Households\Sharing;
use App\Households\Split;
use App\Livewire\Concerns\EntersShares;
use App\Livewire\Concerns\ParsesAmounts;
use App\Models\Household;
use App\Models\SplitKey;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The household of the reader (DF-017, DF-027, AD-024, D): its members, the key by which its common
 * expenses are split and the history of its keys, the definition of a key — with what it would
 * change, to be read and confirmed, when it changes the split of lines that are there —, and, over
 * a period, what the reader spent once the common expenses are split.
 *
 * Nothing is computed here (App\Households\Sharing), and every rule of a key is in
 * App\Models\SplitKey. Everything is read through the visibility filter: the keys of the household
 * of the reader, and nothing of any other. A person without household is told so, and nothing else.
 * Nothing here writes a line of the register: a split is neither a transfer nor a debt.
 */
#[Layout('components.layout')]
#[Title('Foyer')]
class HouseholdPage extends Component
{
    use EntersShares, ParsesAmounts;

    /** One of Dashboard::PERIODS. */
    #[Url(as: 'periode')]
    public string $period = 'this-month';

    #[Url(as: 'du')]
    public string $from = '';

    #[Url(as: 'au')]
    public string $to = '';

    /** Whether a key is being defined. */
    public bool $defining = false;

    /** @var array<string, mixed> a key: its first day and the percentage of each member ("m" and their identifier), as the browser sends them */
    public array $key = ['starts_on' => '', 'shares' => []];

    /** Whether what the key typed would change is shown, to be confirmed: only while the form stays as it was read. */
    public bool $proposed = false;

    public ?string $notice = null;

    public function mount(): void
    {
        // Choices come from the address: text that is not valid UTF-8 names nothing, and is dropped.
        foreach (['period', 'from', 'to'] as $property) {
            if (! mb_check_encoding($this->{$property}, 'UTF-8')) {
                $this->{$property} = '';
            }
        }
    }

    /**
     * A browser sends texts for these properties. An update that would leave one of them without a
     * value is no request of this page: it is answered "not found".
     */
    public function updating(string $property, mixed $value): void
    {
        abort_if($value === null && $property !== 'notice', 404);
    }

    /** What was shown to be confirmed was the key as it was typed then: any change of it asks to read again. */
    public function updatedKey(): void
    {
        $this->proposed = false;
    }

    /**
     * Opens the form of a key: from today, with equal shares between the members — a proposal,
     * written nowhere until a member says so.
     */
    public function startDefining(): void
    {
        $this->begin();
        $this->defining = true;
        $this->proposed = false;
        $this->key = ['starts_on' => CarbonImmutable::today()->toDateString(), 'shares' => $this->typedShares($this->members())];
    }

    /**
     * A member asks for a key. One that changes the split of no line is written at once; otherwise
     * nothing is written: what it would change is shown, to be read and confirmed (confirm()).
     */
    public function propose(): void
    {
        $this->begin();
        [$on, $shares] = $this->typedKey();
        try {
            $told = Sharing::consequences($on, $shares);
        } catch (DomainException $refusal) {
            throw ValidationException::withMessages(['key' => $refusal->getMessage()]);
        }
        if ($told['lines'] > 0) {
            $this->proposed = true;

            return;
        }
        $this->record($on, $shares, null);
    }

    /**
     * The member confirms what the page showed the key would change: $token names it
     * (Sharing::consequences()). Should it be anything else by now, nothing is written, and the page
     * shows what it would change now.
     */
    public function confirm(string $token): void
    {
        $this->begin();
        abort_unless($this->defining && $this->proposed, 404);
        [$on, $shares] = $this->typedKey();
        $this->record($on, $shares, $token);
    }

    public function cancel(): void
    {
        $this->begin();
        $this->reset('defining', 'key', 'proposed');
    }

    public function render(): View
    {
        $reader = auth()->user();
        $household = $reader instanceof User && $reader->household_id !== null ? Household::query()->find($reader->household_id) : null;
        if ($household === null) {
            return view('livewire.household-page', ['household' => null]);
        }
        $today = CarbonImmutable::today();
        $period = $this->chosenPeriod($today);
        $history = $this->history($today);
        $inForce = null;
        foreach ($history as $entry) {
            $inForce = $entry['in_force'] ? $entry['key'] : $inForce;
        }
        $reading = $period === null ? null : Sharing::reading($period);
        // The members of each split by hand are named beside it: read together, not one split after the other.
        (new Collection(array_column($reading['corrected'] ?? [], 'correction')))->loadMissing('shares.member');

        return view('livewire.household-page', [
            'household' => $household,
            'members' => Sharing::members(),
            'today' => $today,
            'history' => $history,
            // The entry in force today: a key, the closing of one, or none.
            'inForce' => $inForce,
            // Not named "period": that is the choice made in the list, a public property the view receives too.
            'span' => $period,
            'reading' => $reading,
            'typedTotal' => $this->defining ? $this->typedTotal(Arr::get($this->key, 'shares'), Sharing::memberIds()) : null,
            'told' => $this->defining && $this->proposed ? $this->told() : null,
        ]);
    }

    /**
     * The keys of the household, latest first day first — for one day, the entry that stands before
     * those it replaced —, each with the last day it holds until when it stands, and whether it is
     * the one in force today.
     *
     * @return list<array{key: SplitKey, until: ?CarbonImmutable, in_force: bool}>
     */
    private function history(CarbonImmutable $today): array
    {
        $keys = SplitKey::query()->with(['shares.member', 'author', 'replacer'])
            ->orderByDesc('starts_on')->orderByRaw('replaced_at is not null')->orderByDesc('created_at')->orderBy('id')->get();

        [$history, $next, $found] = [[], null, false];
        foreach ($keys as $key) {
            $standing = $key->replaced_at === null;
            $inForce = $standing && ! $found && $key->starts_on->toDateString() <= $today->toDateString();
            $history[] = ['key' => $key, 'until' => $standing ? $next?->subDay() : null, 'in_force' => $inForce];
            $found = $found || $inForce;
            if ($standing) {
                $next = $key->starts_on;
            }
        }

        return $history;
    }

    /**
     * The period asked for; none while two days of a custom period are missing or make no period.
     */
    private function chosenPeriod(CarbonImmutable $today): ?Period
    {
        if ($this->period !== 'custom') {
            return Period::named($this->period, $today) ?? Period::named('this-month', $today);
        }
        try {
            return Period::between($this->from, $this->to);
        } catch (InvalidArgumentException $refusal) {
            if ($this->from !== '' && $this->to !== '') {
                $this->addError('period', $refusal->getMessage());
            }

            return null;
        }
    }

    /**
     * The identifiers of the members of the household of the reader; a person without household
     * defines no key: "not found".
     *
     * @return list<int>
     */
    private function members(): array
    {
        $members = Sharing::memberIds();
        abort_if($members === [], 404);

        return $members;
    }

    /**
     * The key as it is typed — its first day, and a share for each member of the moment —, or the refusal of its field.
     *
     * @return array{0: CarbonImmutable, 1: array<int, int>}
     */
    private function typedKey(): array
    {
        abort_unless($this->defining, 404);
        $members = $this->members();
        $on = is_string($typed = Arr::get($this->key, 'starts_on')) ? trim($typed) : '';
        $this->key = ['starts_on' => $on, 'shares' => Arr::get($this->key, 'shares')];
        $this->validate(['key.starts_on' => $this->day()], [
            'key.starts_on.before_or_equal' => 'Une clé de répartition prend effet aujourd’hui au plus tard : rien n’est décidé pour un jour à venir.',
            'key.starts_on.*' => 'Indiquez la date d’effet de la clé.',
        ]);

        return [CarbonImmutable::parse($on), $this->readShares('key.shares', Arr::get($this->key, 'shares'), $members)];
    }

    /**
     * What the key typed would change, as the page shows it to be confirmed; none when what is typed
     * is no key any more — the form is then shown as it is, with nothing to confirm.
     *
     * @return array{from: CarbonImmutable, until: ?CarbonImmutable, lines: int, cents: int, unassigned: array{lines: int, cents: int}, members: list<array{id: int, name: string, current: bool, before: int, after: int}>, token: string}|null
     */
    private function told(): ?array
    {
        $on = Arr::get($this->key, 'starts_on');
        $shares = [];
        foreach (Sharing::memberIds() as $member) {
            $share = $this->share(Arr::get($this->key, "shares.m{$member}"));
            if ($share !== null) {
                $shares[$member] = $share;
            }
        }
        try {
            if (! is_string($on) || Validator::make(['on' => $on], ['on' => $this->day()])->fails()) {
                throw new DomainException;
            }

            // Shares that no longer list every member of the moment are refused there.
            return Sharing::consequences(CarbonImmutable::parse($on), $shares);
        } catch (DomainException) {
            $this->proposed = false;

            return null;
        }
    }

    /**
     * Writes the key, or shows the refusal of the rules. A key whose consequences are not those
     * confirmed is not written: they are shown as they now are, to be read again.
     *
     * @param  array<int, int>  $shares
     */
    private function record(CarbonImmutable $on, array $shares, ?string $confirmed): void
    {
        try {
            SplitKey::define($on, $shares, $confirmed);
        } catch (DomainException $refusal) {
            $this->proposed = $refusal->getMessage() === SplitKey::UNCONFIRMED;
            throw ValidationException::withMessages(['key' => $refusal->getMessage()]);
        }
        $this->reset('defining', 'key', 'proposed');
        $this->notice = 'Clé de répartition enregistrée à partir du '.$on->format('d/m/Y').' : '
            .Sharing::members()->map(fn (User $member) => $member->name.' '.Split::percent($shares[$member->id] ?? 0))->implode(', ')
            .'. Aucune opération n’est créée ni modifiée, et aucun solde ne change : une répartition n’est ni un virement ni une dette.';
    }

    /** Clears what the previous action left on screen. */
    private function begin(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
    }
}
