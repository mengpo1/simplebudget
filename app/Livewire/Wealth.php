<?php

namespace App\Livewire;

use App\Enums\AssetType;
use App\Finance\Money;
use App\Livewire\Concerns\ParsesAmounts;
use App\Models\Asset;
use App\Models\AssetValuation;
use App\Wealth\NetWorth;
use App\Wealth\Savings;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Wealth (REQ-21, AD-024): for a perimeter and a day, what is owned, what is owed and the net
 * wealth, class by class, with what is missing; how it changed since another day; its history month
 * after month and year after year; the savings accounts; and the assets that are no bank account —
 * entered, valued by hand, corrected, archived and brought back here.
 *
 * Nothing is computed here (App\Wealth\NetWorth, App\Wealth\Savings) and every rule of an asset is
 * in App\Models\Asset. Every asset and valuation is found through the visibility filter — what is
 * not visible answers "not found" — and nothing here ever writes a line of the register: a
 * valuation is an amount a person says, on a day they say.
 */
#[Layout('components.layout')]
#[Title('Patrimoine')]
class Wealth extends Component
{
    use ParsesAmounts;

    private const BLANK = ['name' => '', 'type' => 'investment', 'sharing' => 'private', 'followed_from' => ''];

    /** The perimeter read: one of NetWorth::scopes(); anything else reads as the first of them. */
    #[Url(as: 'perimetre')]
    public string $scope = 'accessible';

    /** The day studied, as YYYY-MM-DD; '' for today. */
    #[Url(as: 'date')]
    public string $date = '';

    /** The earlier day the day studied is compared with; '' for the end of the month before. */
    #[Url(as: 'compare')]
    public string $reference = '';

    /** The asset whose valuations and history are shown. */
    #[Url(as: 'actif')]
    public string $openId = '';

    /** '' when no asset is being entered or corrected, 'new' for a new one, or the identifier of the one corrected. */
    public string $editing = '';

    /** @var array<string, mixed> an asset, as the browser sends it */
    public array $form = self::BLANK;

    /** The valuation being corrected; '' while the form enters a new one. */
    public string $valuingId = '';

    /** @var array<string, mixed> a valuation: its day and its amount, as the browser sends them */
    public array $valuation = ['on' => '', 'value' => ''];

    /** The day an asset is archived from, as the browser sends it; '' for today. */
    public string $archivedOn = '';

    public ?string $notice = null;

    public function mount(): void
    {
        // Choices come from the address: text that is not valid UTF-8 names nothing, and is dropped.
        foreach (['scope', 'date', 'reference', 'openId'] as $property) {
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

    /**
     * Opens the detail of an asset, or closes it. An identifier that names no asset of the reader opens nothing.
     */
    public function open(string $id): void
    {
        $this->begin();
        $this->reset('valuingId', 'valuation', 'archivedOn');
        $this->openId = $id === $this->openId || ! Str::isUuid($id) ? '' : $id;
    }

    public function startCreating(): void
    {
        $this->begin();
        $this->editing = 'new';
        $this->form = ['sharing' => $this->scope === 'common' ? 'common' : 'private'] + self::BLANK;
    }

    public function startEditing(string $id): void
    {
        $asset = $this->asset($id);
        $this->editing = $asset->id;
        $this->form = ['name' => $asset->name, 'type' => $asset->type->value, 'sharing' => $asset->isCommon() ? 'common' : 'private', 'followed_from' => $asset->followed_from->toDateString()];
    }

    /**
     * A person starts following an asset — private to them, or common to their household: chosen
     * here, once — or corrects its name, what it is or the day it is followed from.
     */
    public function save(): void
    {
        $this->begin();
        abort_if($this->editing === '', 404);
        $asset = $this->editing === 'new' ? null : $this->asset($this->editing);
        $text = fn (string $key): string => is_string($typed = Arr::get($this->form, $key)) ? trim($typed) : '';
        $this->form = array_combine(array_keys(self::BLANK), array_map($text, array_keys(self::BLANK)));
        $this->validate([
            // No control character: a name is one line, and the database refuses a NUL in the history it keeps of it.
            'form.name' => ['required', 'string', 'max:80', 'not_regex:/[\x00-\x1F\x7F]/'],
            'form.type' => ['required', Rule::enum(AssetType::class)],
            'form.sharing' => ['required', Rule::in(['private', 'common'])],
            'form.followed_from' => $this->day(),
        ], [
            'form.name.required' => 'Donnez un nom à l’actif.',
            'form.name.*' => 'Le nom d’un actif tient en 80 caractères.',
            'form.type.*' => 'Choisissez la nature de l’actif.',
            'form.sharing.*' => 'Choisissez si l’actif est privé ou commun au foyer.',
            'form.followed_from.before_or_equal' => 'Le suivi d’un actif commence aujourd’hui au plus tard : rien n’est suivi pour un jour à venir.',
            'form.followed_from.*' => 'Indiquez la date de début du suivi.',
        ]);
        [$name, $type, $from] = [$this->form['name'], AssetType::from($this->form['type']), CarbonImmutable::parse($this->form['followed_from'])];

        if ($asset === null) {
            $common = $this->form['sharing'] === 'common';
            $asset = $this->attempt(fn () => Asset::open($name, $type, $from, $common));
            $this->openId = $asset->id;
            // It is shown in the perimeter it belongs to: the one read, when it holds it, or everything the reader sees.
            if ($this->scope === ($common ? 'private' : 'common')) {
                $this->scope = 'accessible';
            }
            $this->notice = "« {$asset->name} » est suivi à partir du ".$from->format('d/m/Y').($common ? ', en commun avec votre foyer' : ', pour vous seul')
                .'. Saisissez sa première valorisation : sans elle, sa valeur est inconnue — jamais comptée pour zéro — et le patrimoine est dit incomplet. Aucune opération n’est créée.';
        } else {
            $this->attempt(fn () => $asset->amend($name, $type, $from));
            $this->notice = "« {$asset->name} » est modifié.";
        }
        $this->editing = '';
        $this->form = self::BLANK;
    }

    public function cancel(): void
    {
        $this->begin();
        $this->reset('editing', 'form', 'valuingId', 'valuation', 'archivedOn');
    }

    public function startValuing(string $id): void
    {
        $valuation = $this->valuationOf($id);
        $this->valuingId = $valuation->id;
        $this->valuation = ['on' => $valuation->valued_on->toDateString(), 'value' => $this->plain($valuation->value_cents)];
    }

    /**
     * A person says what an asset was worth at the end of a day, or corrects a valuation already
     * entered. Nothing is written in the register.
     */
    public function saveValuation(string $assetId): void
    {
        $asset = $this->asset($assetId);
        $corrected = $this->valuingId === '' ? null : $this->valuationOf($this->valuingId, $asset);
        $text = fn (string $key): string => is_string($typed = Arr::get($this->valuation, $key)) ? trim($typed) : '';
        $this->valuation = ['on' => $text('on'), 'value' => $text('value')];
        $this->validate(['valuation.on' => $this->day(), 'valuation.value' => ['required', 'string']], [
            'valuation.on.before_or_equal' => 'Une valorisation porte sur aujourd’hui au plus tard : une valeur à venir ne se constate pas.',
            'valuation.on.*' => 'Indiquez la date de la valorisation.',
            'valuation.value.required' => 'Indiquez la valeur de l’actif à cette date.',
        ]);
        $cents = $this->cents('valuation.value', $this->valuation['value']);
        $on = CarbonImmutable::parse($this->valuation['on']);

        $this->attempt(function () use ($asset, $corrected, $on, $cents): void {
            if ($corrected === null) {
                $asset->addValuation($on, $cents);
            } else {
                $asset->correctValuation($corrected, $on, $cents);
            }
        });
        $this->reset('valuingId', 'valuation');
        $this->notice = ($corrected === null ? 'Valorisation enregistrée' : 'Valorisation corrigée')." : « {$asset->name} » vaut ".Money::format($cents).' à la fin du '.$on->format('d/m/Y')
            .'. Aucune opération n’est créée : une valorisation n’est ni un revenu ni une dépense, et aucun total de revenus, de dépenses ou de liquidités ne change.';
    }

    public function removeValuation(string $id): void
    {
        $valuation = $this->valuationOf($id);
        $this->attempt(fn () => $valuation->asset->removeValuation($valuation));
        $this->reset('valuingId', 'valuation');
        $this->notice = 'Valorisation du '.$valuation->valued_on->format('d/m/Y').' retirée : la valeur de l’actif est relue sans elle. Ce qu’elle disait reste dans l’historique de l’actif.';
    }

    /**
     * A person says that an asset is no longer part of the wealth from a day on: today, unless
     * another day, today at the latest, is given.
     */
    public function archive(string $assetId): void
    {
        $asset = $this->asset($assetId);
        $this->archivedOn = trim($this->archivedOn);
        if ($this->archivedOn !== '') {
            $this->validate(['archivedOn' => $this->day()], [
                'archivedOn.before_or_equal' => 'Un actif s’archive à partir d’aujourd’hui au plus tard.',
                'archivedOn.*' => 'Date d’archivage invalide.',
            ]);
        }
        $on = $this->archivedOn === '' ? CarbonImmutable::today() : CarbonImmutable::parse($this->archivedOn);

        $this->attempt(fn () => $asset->archive($on));
        $this->reset('archivedOn');
        $this->notice = "« {$asset->name} » est archivé à partir du ".$on->format('d/m/Y').' : il n’est plus compté dans le patrimoine depuis ce jour, et le reste avant. Ses valorisations et son historique sont conservés ; il se réactive à tout moment.';
    }

    public function reactivate(string $assetId): void
    {
        $asset = $this->asset($assetId);
        $this->attempt(fn () => $asset->reactivate());
        $this->notice = "« {$asset->name} » est réactivé : il est de nouveau compté dans le patrimoine.";
    }

    public function render(): View
    {
        $today = CarbonImmutable::today();
        // A day that is none, or that has not come, shows today — and the page says so.
        $asked = $this->dayOf($this->date, $today);
        $day = $asked ?? $today;
        // Compared with an earlier day: the one asked for, or the end of the month before.
        $reference = $this->dayOf($this->reference, $today);
        if ($reference === null || ! $reference->lessThan($day)) {
            $reference = $day->startOfMonth()->subDay()->startOfDay();
        }

        $read = NetWorth::read($this->scope, $today);
        $state = NetWorth::on($read, $day);

        return view('livewire.wealth', [
            'today' => $today,
            'day' => $day,
            'refused' => $asked === null && $this->date !== '',
            'scopes' => NetWorth::scopes(),
            'chosen' => $read['scope'],
            'state' => $state,
            'evolution' => NetWorth::evolution(NetWorth::on($read, $reference), $state),
            'history' => NetWorth::history($read, $day),
            'savings' => Savings::of($read, $day),
            // Every asset of the perimeter, archived ones included: what is managed here.
            'assets' => $read['assets'],
            'open' => $read['assets']->firstWhere('id', $this->openId),
            'types' => AssetType::cases(),
        ]);
    }

    /**
     * A day of the address: a real calendar day, today at the latest. Anything else is none.
     */
    private function dayOf(string $text, CarbonImmutable $today): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) !== 1 || ! checkdate((int) substr($text, 5, 2), (int) substr($text, 8, 2), (int) substr($text, 0, 4))) {
            return null;
        }

        return $text > $today->toDateString() || $text < '1900-01-01' ? null : CarbonImmutable::parse($text)->startOfDay();
    }

    /** Clears what the previous action left on screen. */
    private function begin(): void
    {
        $this->resetErrorBag();
        $this->notice = null;
    }

    /** An asset the current user sees — and may therefore decide about — or "not found". */
    private function asset(string $id): Asset
    {
        $this->begin();
        $asset = Str::isUuid($id) ? Asset::query()->find($id) : null;
        abort_if($asset === null, 404);

        return $asset;
    }

    /** A valuation of an asset the current user sees — of that asset, when one is given — or "not found". */
    private function valuationOf(string $id, ?Asset $of = null): AssetValuation
    {
        $this->begin();
        $valuation = Str::isUuid($id) ? AssetValuation::query()->with('asset')->find($id) : null;
        abort_if($valuation === null || $valuation->asset === null || ($of !== null && ! $valuation->asset->is($of)), 404);

        return $valuation;
    }

    /**
     * Runs what the rules may refuse, and shows the refusal on the page.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    private function attempt(Closure $change): mixed
    {
        try {
            return $change();
        } catch (DomainException $refusal) {
            throw ValidationException::withMessages(['wealth' => $refusal->getMessage()]);
        }
    }
}
