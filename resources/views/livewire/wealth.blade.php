@use('App\Finance\Money')
@use('App\Wealth\NetWorth')

@php
    $date = fn ($day): string => $day->format('d/m/Y');
    // A change between two days, with its sign.
    $signed = fn (int $cents): string => ($cents > 0 ? '+' : '').Money::format($cents);
    $kinds = ['account' => 'Compte', 'asset' => 'Actif', 'loan' => 'Crédit'];
    $here = fn (array $more = []): array => array_filter(['perimetre' => $chosen] + $more);
    // The lines of the comparison between two days, in the order they are read.
    $compared = [
        'bank' => ['label' => 'Soldes bancaires (comptes courants et épargne, soldes positifs)', 'sum' => false],
        'other' => ['label' => 'Valeur des autres actifs', 'sum' => false],
        'gross' => ['label' => 'Patrimoine brut', 'sum' => true],
        'overdraft' => ['label' => 'dont découverts', 'sum' => false],
        'loan' => ['label' => 'dont crédits', 'sum' => false],
        'debts' => ['label' => 'Dettes', 'sum' => true],
        'net' => ['label' => 'Patrimoine net', 'sum' => true],
    ];
    // The net wealth of a point of the history, in words: what is not known is never said to be zero.
    $said = fn (array $point): string => match (NetWorth::known($point, 'net')) {
        NetWorth::NONE => 'aucun élément',
        NetWorth::UNKNOWN => 'inconnu',
        NetWorth::PARTIAL => Money::format($point['net']).' (incomplet)',
        default => Money::format($point['net']),
    };
    // What is missing of a class, element by element.
    $gaps = fn (string $class): array => array_values(array_filter($state['missing'], fn (array $gap) => $gap['class'] === $class));
@endphp

<div>
    <h1>Patrimoine</h1>

    <x-result :message="$notice" :error="$errors->first('wealth')" />

    <p class="hint">
        Le patrimoine est un état à une date, jamais un flux : ce qui est possédé (patrimoine brut), ce qui est dû (dettes), et la différence (patrimoine net).
        Ce qui n'est pas connu n'est jamais compté pour zéro : il est listé comme manquant, et le total est dit incomplet.
    </p>
    <details class="more-text">
        <summary>Comment il est calculé</summary>
        <p class="hint">
        Il est recalculé à chaque lecture à partir des soldes de vos comptes, des valorisations que vous saisissez et de vos crédits : rien n'est enregistré, et aucune opération n'est créée.
        </p>
    </details>

    <div class="dash-head">
        <h2>Patrimoine au {{ $date($day) }}</h2>
        <details class="dash-choose" wire:ignore.self @if ($refused || ! $day->isSameDay($today)) open @endif>
            <summary>{{ count($scopes) > 1 ? 'Périmètre et date' : 'Date' }}</summary>
            <div class="row">
                @if (count($scopes) > 1)
                    <div>
                        <label for="wealth-scope">Périmètre</label>
                        <select id="wealth-scope" wire:model.live="scope">
                            @foreach ($scopes as $value => $name)
                                <option value="{{ $value }}" @selected($value === $chosen)>{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div>
                    <label for="wealth-date">Date</label>
                    <input id="wealth-date" type="date" wire:model.live="date" max="{{ $today->toDateString() }}">
                </div>
            </div>
        </details>
    </div>
    @if ($refused)
        <p class="error" role="alert">Cette date n'est pas un jour passé ou d'aujourd'hui : le patrimoine est montré à aujourd'hui.</p>
    @endif
    <p class="hint">
        @if ($chosen === 'accessible')
            Périmètre accessible : ce que vous voyez — vos comptes et vos actifs privés, et ce qui est commun à votre foyer.
            C'est ce que vous voyez, pas ce que vous détenez juridiquement : aucune quote-part de propriété n'est calculée.
        @elseif ($chosen === 'private')
            Périmètre privé : vos comptes privés, vos actifs privés et les crédits de ces comptes.
            @if (count($scopes) === 1) Vous n'appartenez à aucun foyer : il n'y a pas de patrimoine commun. @endif
        @else
            Périmètre commun : les comptes joints de votre foyer, ses actifs communs et les crédits de ces comptes.
            Il est le même pour chaque membre du foyer, et rien de ce qui est privé à l'un d'eux n'y entre.
        @endif
    </p>


    @if ($state['elements'] === [])
        <p class="card">Aucun compte, aucun actif et aucun crédit n'est suivi dans ce périmètre à cette date.</p>
    @elseif (! $state['complete'])
        <div class="notice" role="status">
            <strong>Patrimoine incomplet.</strong>
            {{ count($state['missing']) }} élément(s) de ce périmètre n'ont pas de valeur connue à cette date. Ils ne sont pas comptés pour zéro :
            les sommes ci-dessous sont celles des seuls éléments connus.
            <ul>
                @foreach ($state['missing'] as $gap)
                    <li>{{ $kinds[$gap['kind']] }} « {{ $gap['name'] }} » : {{ $gap['reason'] }}.</li>
                @endforeach
            </ul>
            Une somme dont rien n'est connu n'est pas chiffrée : elle est dite inconnue, jamais 0,00 €.
            @if (in_array('account', array_column($state['missing'], 'kind'), true))
                Un compte dont le solde n'est pas connu est rangé avec ce qui est possédé ; il peut être à découvert : les dettes ne sont alors jamais dites complètes.
            @endif
        </div>
    @endif

    <div class="tiles wide trio">
        <div class="tile">
            <p class="label">Patrimoine brut</p>
            <p class="value">@include('livewire.partials.wealth-figure', ['what' => 'gross'])</p>
            <p class="hint">Ce qui est possédé : les soldes positifs des comptes et la valeur des autres actifs.</p>
        </div>
        <div class="tile">
            <p class="label">Dettes</p>
            <p class="value">@include('livewire.partials.wealth-figure', ['what' => 'debts'])</p>
            <p class="hint">Ce qui est dû : le capital restant dû des crédits et les découverts, comptés une seule fois, de ce côté.</p>
        </div>
        <div class="tile">
            <p class="label">Patrimoine net</p>
            <p class="value">@include('livewire.partials.wealth-figure', ['what' => 'net'])</p>
            <p class="hint">
                Patrimoine brut − dettes ; il peut être négatif. Ce n'est ni le solde des flux d'une période, ni les liquidités disponibles.
                @include('livewire.partials.wealth-uncomputed')
            </p>
        </div>
    </div>

    <div class="side-by-side">
        <section class="card">
            <h2>Ce qui est possédé</h2>
            @if (NetWorth::known($state, 'assets') === NetWorth::NONE)
                <p class="hint">Aucun élément possédé dans ce périmètre à cette date.</p>
            @else
                <x-table class="plain compact" label="Ce qui est possédé">
                    <thead><tr><th>Classe, élément</th><th>D'où vient la valeur</th><th class="amount">Valeur au {{ $date($day) }}</th></tr></thead>
                    <tbody>
                        @foreach (NetWorth::ASSETS as $class => $label)
                            @continue(NetWorth::known($state, 'assets', [$class]) === NetWorth::NONE)
                            <tr><th>{{ $label }}</th><td></td><td class="amount"><strong>@include('livewire.partials.wealth-figure', ['of' => ['assets', [$class]]])</strong></td></tr>
                            @foreach ($state['assets'][$class]['items'] as $item)
                                <tr class="sub" wire:key="owned-{{ $item['kind'] }}-{{ $item['id'] }}">
                                    <td class="lead">{{ $item['name'] }}</td>
                                    <td>@include('livewire.partials.wealth-origin')</td>
                                    <td class="amount">{{ Money::format($item['cents']) }}</td>
                                </tr>
                            @endforeach
                            @foreach ($gaps($class) as $gap)
                                <tr class="sub" wire:key="owned-unknown-{{ $gap['kind'] }}-{{ $gap['id'] }}">
                                    <td class="lead">{{ $gap['name'] }}</td>
                                    <td>{{ $gap['reason'] }}</td>
                                    <td class="amount"><span class="unknown">{{ $gap['kind'] === 'account' ? 'inconnu' : 'inconnue' }}</span></td>
                                </tr>
                            @endforeach
                        @endforeach
                        <tr><th>Patrimoine brut</th><td></td><td class="amount"><strong>@include('livewire.partials.wealth-figure', ['what' => 'gross'])</strong></td></tr>
                    </tbody>
                </x-table>
            @endif
        </section>

        <section class="card">
            <h2>Ce qui est dû</h2>
            @if (NetWorth::known($state, 'liabilities') === NetWorth::NONE)
                <p class="hint">Aucune dette connue dans ce périmètre à cette date : ni crédit en cours, ni découvert.</p>
            @elseif (NetWorth::known($state, 'liabilities') === NetWorth::OPEN)
                <p class="hint">
                    Aucune dette connue dans ce périmètre à cette date : aucun crédit en cours, aucun découvert connu.
                    Le solde d'un compte n'est pas connu : il peut être à découvert, et les dettes ne sont donc pas dites nulles.
                </p>
            @else
                <x-table class="plain compact" label="Ce qui est dû">
                    <thead><tr><th>Classe, élément</th><th>D'où vient la valeur</th><th class="amount">Dû au {{ $date($day) }}</th></tr></thead>
                    <tbody>
                        @foreach (NetWorth::DEBTS as $class => $label)
                            {{-- A class nothing is part of is left out; the overdrafts stay, in words, while a balance that is not known may be one. --}}
                            @continue(NetWorth::known($state, 'liabilities', [$class]) === NetWorth::NONE)
                            <tr><th>{{ $label }}</th><td></td><td class="amount"><strong>@include('livewire.partials.wealth-figure', ['of' => ['liabilities', [$class]]])</strong></td></tr>
                            @foreach ($state['liabilities'][$class]['items'] as $item)
                                <tr class="sub" wire:key="owed-{{ $item['kind'] }}-{{ $item['id'] }}">
                                    <td>
                                        @if ($item['kind'] === 'loan')
                                            <a href="{{ route('loans', ['detail' => $item['id']]) }}">{{ $item['name'] }}</a>
                                        @else
                                            {{ $item['name'] }}
                                        @endif
                                    </td>
                                    <td>@include('livewire.partials.wealth-origin')</td>
                                    <td class="amount">{{ Money::format($item['cents']) }}</td>
                                </tr>
                            @endforeach
                            @foreach ($gaps($class) as $gap)
                                <tr class="sub" wire:key="owed-unknown-{{ $gap['kind'] }}-{{ $gap['id'] }}">
                                    <td><a href="{{ route('loans', ['detail' => $gap['id']]) }}">{{ $gap['name'] }}</a></td>
                                    <td>{{ $gap['reason'] }}</td>
                                    <td class="amount"><span class="unknown">inconnu</span></td>
                                </tr>
                            @endforeach
                        @endforeach
                        <tr><th>Dettes</th><td></td><td class="amount"><strong>@include('livewire.partials.wealth-figure', ['what' => 'debts'])</strong></td></tr>
                    </tbody>
                </x-table>
            @endif
            <p class="hint">
                Un crédit est compté pour son capital restant dû retenu, tel que le détaille <a href="{{ route('loans') }}">Crédits</a> : il ne se saisit pas ici.
                Un découvert est le solde négatif d'un compte : il est compté en dette, et n'est pas retranché une seconde fois de ce qui est possédé.
            </p>
        </section>
    </div>

    <section class="card">
        <h2>Actifs hors comptes bancaires</h2>
        <details class="more-text">
            <summary>Comment leur valeur est suivie</summary>
        <p class="hint">
            Placements financiers, assurance-vie, portefeuilles de titres, immobilier, autres biens : leur valeur est celle que vous saisissez, à la date que vous indiquez.
            Rien n'est coté ni revalorisé automatiquement, et chaque valeur est montrée avec la date de sa valorisation.
            Une valorisation ne crée aucune opération : un changement de valeur n'est ni un revenu, ni une dépense.
        </p>
        </details>

        @if ($editing === '')
            <p><button type="button" wire:click="startCreating">Ajouter un actif</button></p>
        @else
            <form wire:submit="save" wire:key="asset-form-{{ $editing }}">
                <h3>{{ $editing === 'new' ? 'Nouvel actif' : 'Modifier l\'actif' }}</h3>
                <div class="row">
                    <div class="wide">
                        <label for="asset-name">Nom</label>
                        <input id="asset-name" type="text" wire:model="form.name" maxlength="80" required>
                    </div>
                    <div>
                        <label for="asset-type">Nature</label>
                        <select id="asset-type" wire:model="form.type">
                            @foreach ($types as $type)
                                <option value="{{ $type->value }}">{{ $type->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="asset-sharing">Appartenance</label>
                        @if ($editing === 'new' && count($scopes) > 1)
                            <select id="asset-sharing" wire:model="form.sharing">
                                <option value="private">Privé : vous seul le voyez</option>
                                <option value="common">Commun au foyer : chaque membre le voit et peut le modifier</option>
                            </select>
                        @else
                            <input id="asset-sharing" type="text" value="{{ ($form['sharing'] ?? '') === 'common' ? 'Commun au foyer' : 'Privé' }}" disabled>
                        @endif
                    </div>
                    <div>
                        <label for="asset-followed">Suivi à partir du</label>
                        <input id="asset-followed" type="date" wire:model="form.followed_from" max="{{ $today->toDateString() }}" required>
                    </div>
                </div>
                @foreach (['name', 'type', 'sharing', 'followed_from'] as $field)
                    @error('form.'.$field) <p class="error" role="alert">{{ $message }}</p> @enderror
                @endforeach
                <p class="hint">
                    Un compte bancaire ou d'épargne suivi dans <a href="{{ route('accounts') }}">Gestion des comptes</a> fait déjà partie du patrimoine, par son solde : ne le saisissez pas ici, il serait compté deux fois.
                    De même, un crédit suivi dans <a href="{{ route('loans') }}">Crédits</a> y figure déjà en dette.
                    L'appartenance — privé ou commun au foyer — se choisit à la création et ne change plus. Avant le début de son suivi, un actif n'est pas compté.
                </p>
                <button type="submit">{{ $editing === 'new' ? 'Suivre cet actif' : 'Enregistrer' }}</button>
                <button type="button" class="secondary" wire:click="cancel">Annuler</button>
            </form>
        @endif

        @if ($assets->isEmpty())
            <p class="hint">Aucun actif hors compte bancaire n'est suivi dans ce périmètre.</p>
        @else
            <x-table class="plain compact" label="Actifs suivis">
                <thead><tr><th>Actif</th><th>Nature</th><th>Appartenance</th><th>Suivi</th><th class="amount">Valeur au {{ $date($day) }}</th><th>Actions</th></tr></thead>
                <tbody>
                    @foreach ($assets as $asset)
                        @php($valued = $asset->valuationOn($day->toDateString()))
                        <tr wire:key="asset-{{ $asset->id }}">
                            <td class="lead">{{ $asset->name }}</td>
                            <td>{{ $asset->type->label() }}</td>
                            <td>{{ $asset->isCommon() ? 'Commun au foyer' : 'Privé' }}</td>
                            <td>
                                depuis le {{ $date($asset->followed_from) }}
                                @if ($asset->isArchived()) <br><span class="hint">archivé à partir du {{ $date($asset->ended_on) }}</span> @endif
                            </td>
                            <td class="amount key">
                                @if (! $asset->isHeldOn($day->toDateString()))
                                    <span class="unknown">hors patrimoine à cette date</span>
                                @elseif ($valued === null)
                                    <span class="unknown">inconnue</span><br><span class="hint">aucune valorisation à cette date</span>
                                @else
                                    {{ Money::format($valued->value_cents) }}<br><span class="hint">valorisation du {{ $date($valued->valued_on) }}</span>
                                @endif
                            </td>
                            <td class="actions">
                                <button type="button" class="link" wire:click="open('{{ $asset->id }}')">{{ $open && $open->is($asset) ? 'Fermer' : 'Valorisations et historique' }}</button>
                                <button type="button" class="link" wire:click="startEditing('{{ $asset->id }}')">Modifier</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif

        @if ($open)
            <div wire:key="asset-detail-{{ $open->id }}">
                <h3>{{ $open->name }} — valorisations</h3>
                @if ($open->valuations->isEmpty())
                    <p class="hint">Aucune valorisation n'est saisie : la valeur de cet actif est inconnue, et le patrimoine qui le contient est incomplet.</p>
                @else
                    <x-table class="plain" :label="$open->name.' — valorisations'">
                        <thead><tr><th>Date de la valorisation</th><th class="amount">Valeur</th><th>Actions</th></tr></thead>
                        <tbody>
                            @foreach ($open->valuations->reverse() as $valued)
                                <tr wire:key="valuation-{{ $valued->id }}">
                                    <td>{{ $date($valued->valued_on) }}</td>
                                    <td class="amount">{{ Money::format($valued->value_cents) }}</td>
                                    <td class="actions">
                                        <button type="button" class="link" wire:click="startValuing('{{ $valued->id }}')">Corriger la valorisation</button>
                                        <button type="button" class="link danger" wire:click="removeValuation('{{ $valued->id }}')"
                                            wire:confirm="Retirer la valorisation du {{ $date($valued->valued_on) }} ? La valeur de l'actif sera relue sans elle ; ce qu'elle disait reste dans l'historique.">Retirer</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-table>
                @endif
                <form wire:submit="saveValuation('{{ $open->id }}')" wire:key="valuation-form-{{ $valuingId }}">
                    <div class="row">
                        <div>
                            <label for="valuation-on">Date de la valorisation</label>
                            <input id="valuation-on" type="date" wire:model="valuation.on" max="{{ $today->toDateString() }}" required>
                        </div>
                        <div>
                            <label for="valuation-value">Valeur à la fin de ce jour</label>
                            <input id="valuation-value" type="text" inputmode="decimal" wire:model="valuation.value" placeholder="10 000,00" required>
                        </div>
                        <button type="submit" class="secondary">{{ $valuingId === '' ? 'Ajouter la valorisation' : 'Enregistrer la correction' }}</button>
                        @if ($valuingId !== '')
                            <button type="button" class="secondary" wire:click="cancel">Annuler</button>
                        @endif
                    </div>
                    @foreach (['on', 'value'] as $field)
                        @error('valuation.'.$field) <p class="error" role="alert">{{ $message }}</p> @enderror
                    @endforeach
                    <p class="hint">
                        À une date donnée, la valeur retenue est la dernière valorisation de ce jour ou d'avant, jamais une valorisation postérieure.
                        Une valeur de 0,00 € est une valeur ; l'absence de valorisation est une valeur inconnue.
                    </p>
                </form>

                @if ($open->isArchived())
                    <p>
                        Archivé à partir du {{ $date($open->ended_on) }} : il n'est plus compté dans le patrimoine depuis ce jour.
                        <button type="button" class="secondary" wire:click="reactivate('{{ $open->id }}')">Réactiver l'actif</button>
                    </p>
                @else
                    <form wire:submit="archive('{{ $open->id }}')" wire:key="archive-form-{{ $open->id }}"
                        wire:confirm="Archiver « {{ $open->name }} » ? Il ne sera plus compté dans le patrimoine à partir de ce jour ; ses valorisations et son historique sont conservés.">
                        <div class="row">
                            <div>
                                <label for="asset-archived">Archiver à partir du (aujourd'hui si vide)</label>
                                <input id="asset-archived" type="date" wire:model="archivedOn" max="{{ $today->toDateString() }}">
                            </div>
                            <button type="submit" class="secondary">Archiver l'actif</button>
                        </div>
                        @error('archivedOn') <p class="error" role="alert">{{ $message }}</p> @enderror
                        <p class="hint">Un actif vendu, clôturé ou cédé s'archive : il ne se supprime pas, et se réactive à tout moment.</p>
                    </form>
                @endif

                <h3>Historique de l'actif</h3>
                <ul class="hint">
                    @foreach ($open->history as $entry)
                        <li>{{ \Carbon\CarbonImmutable::parse($entry['at'])->setTimezone(config('app.timezone'))->format('d/m/Y H:i') }} — {{ $entry['action'] }}{{ ($entry['name'] ?? null) ? ', par '.$entry['name'] : '' }}</li>
                    @endforeach
                </ul>
                <button type="button" class="secondary" wire:click="open('{{ $open->id }}')">Fermer</button>
            </div>
        @endif
    </section>

    <section class="card">
        <h2>Évolution</h2>
        @php([$before, $after] = [$evolution['first'], $evolution['second']])
        <details class="more-text" wire:ignore.self @if ($this->reference !== '') open @endif>
            <summary>Comparer avec une autre date</summary>
        <div class="row">
            <div>
                <label for="wealth-reference">Comparer avec le</label>
                <input id="wealth-reference" type="date" wire:model.live="reference" max="{{ $day->subDay()->toDateString() }}">
            </div>
        </div>
        <p class="hint">
            Du {{ $date($before['day']) }} au {{ $date($after['day']) }} (sans autre choix : la fin du mois précédent).
            Une variation est la différence entre deux états : elle mêle ce qui a été versé, retiré ou remboursé et les changements de valeur saisis.
            Un changement de valeur n'est ni un revenu, ni une dépense, et aucune performance n'est calculée.
        </p>
        </details>
        @if (! $evolution['comparable'])
            <div class="notice" role="status">
                <strong>Ces deux dates ne sont pas directement comparables.</strong>
                <ul>
                    @foreach ($evolution['reasons'] as $reason)
                        <li>{{ Str::ucfirst($reason) }}.</li>
                    @endforeach
                </ul>
                @php($unchanged = count(array_filter($evolution['rows'], fn (array $row) => $row['change'] === null)))
                @if ($unchanged === count($evolution['rows']))
                    Aucune variation n'est chiffrée : à l'une de ces dates, rien n'est suivi ou rien n'a de valeur connue.
                @elseif ($unchanged > 0)
                    Les variations chiffrées comparent les seuls éléments connus à chaque date ; une somme dont rien n'est connu à l'une des deux dates n'a ni montant, ni variation.
                @else
                    Les variations ci-dessous comparent les seuls éléments connus à chaque date.
                @endif
            </div>
        @endif
        <div class="side-by-side">
            <div>
                <x-table class="plain compact" label="Évolution du patrimoine">
                    <thead><tr><th><span class="sr">Élément</span></th><th class="amount">Au {{ $date($before['day']) }}</th><th class="amount">Au {{ $date($after['day']) }}</th><th class="amount">Variation</th></tr></thead>
                    <tbody>
                        @foreach ($compared as $what => $line)
                            @php($row = $evolution['rows'][$what])
                            <tr @class(['sub' => in_array($what, ['overdraft', 'loan'], true)])>
                                @if ($line['sum']) <th>{{ $line['label'] }}</th> @else <td>{{ $line['label'] }}</td> @endif
                                {{-- Each sum as the tiles say it: a figure, said incomplete when it is, or the words for what is no figure — and then no change is given. --}}
                                <td class="amount">@include('livewire.partials.wealth-figure', ['state' => $before])</td>
                                <td class="amount">@include('livewire.partials.wealth-figure', ['state' => $after])</td>
                                <td class="amount">@if ($row['change'] === null) <span class="unknown">—</span> @else {{ $signed($row['change']) }} @endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            </div>
            <div>
                <h3>Patrimoine net à la fin de chaque mois</h3>
                @include('livewire.partials.columns', [
                    'name' => 'Patrimoine net à la fin de chaque mois',
                    'columns' => array_map(fn (array $point) => [
                        'label' => $point['day']->locale('fr')->translatedFormat('M'),
                        'year' => $point['day']->format('Y'),
                        // A net wealth that is no figure has no column: neither zero, nor the sum of one side alone.
                        'amount' => NetWorth::figure($point, 'net') ?? 0,
                        'soft' => NetWorth::known($point, 'net') === NetWorth::PARTIAL,
                        'href' => route('wealth', $here(['date' => $point['day']->toDateString()])),
                        'title' => 'Patrimoine net au '.$date($point['day']).' : '.$said($point),
                    ], $history['months']),
                ])
                @if (collect($history['months'])->contains(fn (array $point) => NetWorth::known($point, 'net') === NetWorth::PARTIAL))
                    <p class="legend"><span><span class="swatch soft"></span>Patrimoine incomplet à cette date : somme des seuls éléments connus</span></p>
                @endif
                @if (collect($history['months'])->contains(fn (array $point) => NetWorth::known($point, 'net') === NetWorth::UNKNOWN))
                    <p class="hint">Sans colonne : le patrimoine net de cette date est inconnu — il n'est ni nul, ni chiffré.</p>
                @endif
                <details class="more-text" wire:ignore.self>
                    <summary>Voir les chiffres de chaque mois</summary>
                <x-table class="plain compact" label="Patrimoine net à la fin de chaque mois">
                    <thead><tr><th>Date</th><th class="amount">Patrimoine brut</th><th class="amount">Dettes</th><th class="amount">Patrimoine net</th></tr></thead>
                    <tbody>
                        @foreach ($history['months'] as $point)
                            <tr>
                                <td><a href="{{ route('wealth', $here(['date' => $point['day']->toDateString()])) }}">{{ $date($point['day']) }}</a></td>
                                @foreach (['gross', 'debts', 'net'] as $what)
                                    <td class="amount">@include('livewire.partials.wealth-figure', ['state' => $point])</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
                </details>
            </div>
        </div>

        {{-- A folded table never hides that a figure is incomplete or unknown: its title says how many are (UX07-C02). --}}
        @php($yearsShort = collect($history['years'])->filter(fn (array $point) => in_array(NetWorth::known($point, 'net'), [NetWorth::PARTIAL, NetWorth::UNKNOWN], true))->count())
        <details class="more-text" wire:ignore.self>
            <summary>Patrimoine à la fin de chaque année
                @if ($yearsShort > 0) <span class="error">— {{ $yearsShort }} fin(s) d'année incomplète(s) ou inconnue(s)</span>
                @endif
            </summary>
            <x-table class="plain compact" label="Patrimoine à la fin de chaque année">
                <thead><tr><th>Date</th><th class="amount">Patrimoine brut</th><th class="amount">Dettes</th><th class="amount">Patrimoine net</th></tr></thead>
                <tbody>
                    @foreach ($history['years'] as $point)
                        <tr>
                            <td><a href="{{ route('wealth', $here(['date' => $point['day']->toDateString()])) }}">{{ $date($point['day']) }}</a></td>
                            @foreach (['gross', 'debts', 'net'] as $what)
                                <td class="amount">@include('livewire.partials.wealth-figure', ['state' => $point])</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        </details>
        <p class="hint">Chaque point est recalculé à sa date, à partir du registre, des valorisations et des crédits tels qu'ils sont connus aujourd'hui : aucun instantané n'est conservé.</p>
    </section>

    <section class="card">
        <h2>Épargne</h2>
        @if ($savings['accounts'] === [])
            <p class="hint">Aucun compte d'épargne dans ce périmètre. Un compte d'épargne se crée dans <a href="{{ route('accounts') }}">Gestion des comptes</a>.</p>
        @else
            <p class="hint">
                Les comptes d'épargne de ce périmètre, déjà comptés plus haut dans la classe « Épargne » : rien n'est ajouté ici.
                Un virement vers l'épargne reste un virement — ni une dépense, ni un revenu.
            </p>
            <x-table class="plain compact" label="Épargne">
                <thead><tr><th>Compte d'épargne</th><th class="amount">Solde au {{ $date($day) }}</th></tr></thead>
                <tbody>
                    @foreach ($savings['accounts'] as $entry)
                        <tr wire:key="savings-{{ $entry['account']->id }}">
                            <td>{{ $entry['account']->name }}@if ($entry['account']->isArchived()) (archivé)@endif</td>
                            <td class="amount">@if ($entry['balance'] === null) <span class="unknown">inconnu</span> @else {{ Money::format($entry['balance']) }} @endif</td>
                        </tr>
                    @endforeach
                    <tr>
                        <th>Total de l'épargne</th>
                        <td class="amount"><strong>
                            @if ($savings['unknown'] === count($savings['accounts'])) <span class="unknown">inconnu</span>
                            @else {{ Money::format($savings['total']) }}@if ($savings['unknown'] > 0) <span class="hint">partiel</span>@endif
                            @endif
                        </strong></td>
                    </tr>
                </tbody>
            </x-table>

            @php($movesUnknown = collect($savings['years'])->sum(fn (array $year) => collect($year['rows'])->filter(fn (array $row) => $row['moved']['change'] === null)->count()))
            <details class="more-text" wire:ignore.self>
                <summary>Mouvements de l'épargne, année par année
                @if ($movesUnknown > 0) <span class="error">— {{ $movesUnknown }} variation(s) de solde inconnue(s)</span>
                @endif
            </summary>
            @foreach ($savings['years'] as $year)
                <h3>Mouvements de l'épargne du {{ $date($year['from']) }} au {{ $date($year['to']) }}</h3>
                <x-table class="plain" :label="'Mouvements de l’épargne du '.$date($year['from']).' au '.$date($year['to'])">
                    <thead>
                        <tr>
                            <th>Compte d'épargne</th><th class="amount">Versements</th><th class="amount">Retraits</th><th class="amount">Intérêts réellement perçus</th>
                            <th class="amount">Ajustements</th><th class="amount">Variation du solde</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ([...$year['rows'], ['account' => null, 'moved' => $year['total']]] as $row)
                            <tr>
                                @if ($row['account'] === null) <th>Total</th> @else <td>{{ $row['account']->name }}</td> @endif
                                <td class="amount">{{ Money::format($row['moved']['deposits']) }}</td>
                                <td class="amount">{{ Money::format($row['moved']['withdrawals']) }}</td>
                                <td class="amount">{{ Money::format($row['moved']['interest']) }}</td>
                                <td class="amount">{{ Money::format($row['moved']['adjustments']) }}</td>
                                <td class="amount">@if ($row['moved']['change'] === null) <span class="unknown">inconnue</span> @else {{ $signed($row['moved']['change']) }} @endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            @endforeach
            <p class="hint">
                Versements : l'argent entré hors intérêts, virements reçus compris. Retraits : l'argent sorti. Intérêts réellement perçus : les opérations de ces comptes
                classées dans la catégorie « Intérêts et dividendes ». Ajustements : les écarts de rapprochement, comptés à part.
                Versements + retraits + intérêts + ajustements = variation du solde, dès que le solde est connu au début et à la fin ; aucun taux n'est calculé.
            </p>

            </details>

            @php($monthsShort = collect($savings['months'])->filter(fn (array $point) => $point['unknown'] > 0)->count())
            <details class="more-text" wire:ignore.self>
                <summary>Épargne à la fin de chaque mois
                @if ($monthsShort > 0) <span class="error">— {{ $monthsShort }} fin(s) de mois partielle(s) ou inconnue(s)</span>
                @endif
            </summary>
            @include('livewire.partials.columns', [
                'name' => 'Total de l\'épargne à la fin de chaque mois',
                'columns' => array_map(fn (array $point) => [
                    'label' => $point['day']->locale('fr')->translatedFormat('M'),
                    'year' => $point['day']->format('Y'),
                    'amount' => $point['total'],
                    'soft' => $point['unknown'] > 0,
                    'href' => route('wealth', $here(['date' => $point['day']->toDateString()])),
                    'title' => 'Épargne au '.$date($point['day']).' : '.($point['unknown'] === count($savings['accounts']) ? 'inconnue' : Money::format($point['total']).($point['unknown'] > 0 ? ' ('.$point['unknown'].' solde(s) inconnu(s))' : '')),
                ], $savings['months']),
            ])
            <details>
                <summary>Voir les chiffres</summary>
                <x-table class="plain" label="Total de l’épargne à la fin de chaque mois">
                    <thead><tr><th>Date</th><th class="amount">Total de l'épargne</th></tr></thead>
                    <tbody>
                        @foreach ($savings['months'] as $point)
                            <tr>
                                <td>{{ $date($point['day']) }}</td>
                                <td class="amount">
                                    @if ($point['unknown'] === count($savings['accounts'])) <span class="unknown">inconnu</span>
                                    @else {{ Money::format($point['total']) }}@if ($point['unknown'] > 0) <span class="hint">partiel</span>@endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            </details>
            </details>
        @endif
    </section>
</div>
