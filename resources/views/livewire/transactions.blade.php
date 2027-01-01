@use('App\Finance\Money')
@use('App\Finance\RegisterFilter')

@php
    $categoryGroups = ['expense' => 'Dépenses', 'income' => 'Revenus'];
    $filtersInForce = collect($chips)->reject(fn (array $chip) => $chip[0] === 'search')->count();
    $found = number_format($lines->total(), 0, ',', "\u{202F}").' '.($lines->total() > 1 ? 'opérations' : 'opération');
@endphp
<div>
    <x-offline />
    <div class="page-head">
        <h1>Opérations</h1>
        {{-- « Importer » is in the menu at every width (REC-008). Below 1 024 px the « + » of the bottom bar is the way
             to enter an operation, and it keeps the register's filters (Transactions::referringRegister). --}}
        @if ($inService->isNotEmpty() && $entering !== '1')
            <div class="actions wide-only">
                <button type="button" wire:click="$set('entering', '1')"><x-icon name="plus" />Saisir</button>
            </div>
        @endif
    </div>

    <x-register-tabs :current="match (true) { $this->category === 'none' => 'uncategorised', $this->fixed === '1' => 'fixed', $this->future === '1' => 'future', default => 'all' }" />

    <x-result :message="$notice" :error="$errors->first('register')"
        :href="$changedCount > 0 ? route('transactions', ['modifiees' => '1']) : null" :more="'Voir les '.$changedCount.' opération(s) modifiée(s)'" />

    @if ($inService->isEmpty())
        <p class="card">Pour saisir des opérations, <a href="{{ route('accounts') }}">créez d'abord un compte</a>.</p>
    @elseif ($entering === '1')
        @php
            $entryAccount = $inService->firstWhere('id', $entry['account'] ?? '');
        @endphp
        <form wire:submit="add" class="card entry" id="saisie">
            <h2>Nouvelle opération</h2>
            <div class="row">
                <div>
                    <label for="entry-type">Type</label>
                    <select id="entry-type" wire:model.live="entry.type">
                        <option value="expense">Dépense</option>
                        <option value="income">Revenu</option>
                        <option value="transfer">Virement</option>
                    </select>
                </div>
                <div>
                    <label for="entry-on">Date</label>
                    <input id="entry-on" type="date" wire:model.live.blur="entry.on" required>
                </div>
                <div>
                    <label for="entry-account">{{ $entry['type'] === 'transfer' ? 'Depuis le compte' : 'Compte' }}</label>
                    {{-- The categories a line may take depend on its account (R-17): the list below follows this choice. --}}
                    <select id="entry-account" wire:model.live="entry.account" required>
                        <option value="">Choisir…</option>
                        @foreach ($inService as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($entry['type'] === 'transfer')
                    <div>
                        <label for="entry-to">Vers le compte</label>
                        <select id="entry-to" wire:model="entry.to" required>
                            <option value="">Choisir…</option>
                            @foreach ($inService as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div>
                    <label for="entry-amount">Montant</label>
                    <input id="entry-amount" type="text" inputmode="decimal" wire:model.live.blur="entry.amount" placeholder="12,50" required>
                </div>
                <div class="wide">
                    <label for="entry-label">Libellé</label>
                    <input id="entry-label" type="text" wire:model.live.blur="entry.label" maxlength="255" required>
                </div>
                @if ($entry['type'] !== 'transfer')
                    <div class="wide">
                        <label for="entry-category">Catégorie (facultative)</label>
                        {{-- The groups change order with the type: a list rebuilt whole keeps showing the category the form holds. --}}
                        <select id="entry-category" wire:key="entry-category-{{ $entry['type'] === 'income' ? 'income' : 'expense' }}" wire:model.live="entry.category" aria-describedby="entry-category-note">
                            <option value="">Automatique, d'après le libellé</option>
                            @foreach ($entry['type'] === 'income' ? array_reverse($categoryGroups, true) : $categoryGroups as $kind => $title)
                                <optgroup label="{{ $title }}">
                                    {{-- On a joint account, only what every member sees. --}}
                                    @foreach (($choices[$kind] ?? collect())->filter(fn ($option) => $option->isCommon() || ! $entryAccount?->isJoint()) as $option)
                                        <option value="{{ $option->id }}">{{ $option->path() }}{{ $option->isCommon() ? '' : ' (privée)' }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                    </div>
                @endif
                <button type="submit">Ajouter</button>
                <button type="button" class="secondary" wire:click="$set('entering', '')">Fermer</button>
            </div>
            @if ($entry['type'] !== 'transfer')
                {{-- What a category chosen here does to other lines is said before the entry is validated (R-18): add() records nothing else. --}}
                <p class="hint" id="entry-category-note" role="status">
                    @if (($entry['category'] ?? '') === '')
                        Sans catégorie choisie, l'opération est classée automatiquement d'après son libellé, quand c'est possible.
                    @else
                        Une catégorie choisie ici est un choix fait à la main : il peut changer la catégorie des autres opérations de même libellé que personne n'a classées à la main.
                        @if ($announced === null && $announcedFor === null)
                            Ce qu'il leur fera s'affiche ici dès que le compte, le montant et le libellé sont saisis.
                        @elseif ($announced === null)
                            {{-- The entry is complete and nothing could be said of it: somebody else was writing, or the rules refuse it. --}}
                            S'il change d'autres opérations, ce sera dit à la validation, avant tout enregistrement.
                        @elseif ($following === '')
                            <strong>Aucune autre opération ne changera.</strong>
                        @else
                            <strong>{{ $following }}</strong>
                        @endif
                        {{-- A category of the other kind changes how the line counts (R-19): said before, not found out after; a nil amount counts nowhere. --}}
                        @if ($crossing !== null) {{ $crossing }} @endif
                    @endif
                </p>
            @endif
            @foreach (['entry.type', 'entry.on', 'entry.account', 'entry.to', 'entry.amount', 'entry.label', 'entry.category'] as $field)
                @error($field) <p class="error" role="alert">{{ $message }}</p> @enderror
            @endforeach
        </form>
    @endif

    @if ($editing && ! $lines->contains('id', $editing->id))
        @include('livewire.partials.transaction-edit')
    @endif
    @if ($splitting && ! $lines->contains('id', $splitting->id))
        @include('livewire.partials.transaction-split')
    @endif

    {{-- What changes the list, and nothing else: while one of these is under way the list says it is not up to date. --}}
    @php
        $reading = 'search, account, type, category, from, to, min, max, fixed, exceptional, future, sharing, sort, direction, sortBy, showMonth, clearFilter, clearFilters, gotoPage, nextPage, previousPage';
    @endphp
    <section class="card register-card" aria-label="Liste des opérations" wire:loading.class.delay="reading" wire:target="{{ $reading }}">
        <div class="toolbar">
            <div class="search">
                <label class="sr" for="filter-search">Rechercher une opération par son libellé ou son montant</label>
                <x-icon name="search" />
                <input id="filter-search" type="search" wire:model.live.debounce.300ms="search" placeholder="Libellé ou montant" maxlength="255">
            </div>
            <button type="button" class="secondary" popovertarget="filtres"><x-icon name="funnel" />Filtres @if ($filtersInForce > 0)<span class="count">{{ $filtersInForce }}<span class="sr"> en vigueur</span></span>@endif</button>
            <div class="period" role="group" aria-label="Période">
                @if ($month)
                    <button type="button" class="icon-btn" wire:click="showMonth(-1)" aria-label="Mois précédent"><x-icon name="chevron-left" /></button>
                    <strong>{{ $period }}</strong>
                    <button type="button" class="icon-btn" wire:click="showMonth(1)" aria-label="Mois suivant"><x-icon name="chevron-right" /></button>
                @else
                    <span class="from-720">{{ $period ?? 'Toutes les dates' }}</span>
                    <button type="button" class="secondary" wire:click="showMonth" aria-label="Afficher le mois : {{ $starting }}">{{ $starting }}</button>
                @endif
            </div>
            {{-- Below 720 px the tick boxes are folded away: this shows them. --}}
            @if ($lines->isNotEmpty())
                @if ($selecting)
                    <button type="button" class="secondary under-720" wire:click="tickPage">Tout cocher</button>
                    <button type="button" class="secondary under-720" wire:click="cancelSelection">Annuler la sélection</button>
                @else
                    <button type="button" class="secondary under-720" wire:click="$set('selecting', true)" aria-label="Sélectionner des opérations" title="Sélectionner des opérations"><x-icon name="list-checks" /></button>
                @endif
            @endif
            <p class="found" role="status">{{ $found }}</p>
            <p class="found wait" role="status"><span wire:loading.delay wire:target="{{ $reading }}">Recherche…</span></p>
        </div>

        {{-- The filters: a panel that the browser opens and closes by itself. What is chosen there applies at once. --}}
        <div class="panel" id="filtres" popover role="dialog" aria-label="Filtres">
            <div class="panel-head">
                <h2>Filtres</h2>
                <button type="button" class="icon-btn" popovertarget="filtres" popovertargetaction="hide" aria-label="Fermer les filtres"><x-icon name="x" /></button>
            </div>
            <div class="row">
                <div>
                    <label for="filter-account">Compte</label>
                    <select id="filter-account" wire:model.live="account">
                        <option value="">Tous</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}{{ $account->isArchived() ? ' (archivé)' : '' }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filter-type">Type</label>
                    <select id="filter-type" wire:model.live="type">
                        <option value="">Toutes les opérations</option>
                        <option value="expense">Dépenses</option>
                        <option value="income">Revenus</option>
                        <option value="transfer">Virements</option>
                        <option value="funds_in">Entrées de fonds (virements venus d'ailleurs)</option>
                        <option value="funds_out">Sorties de fonds (virements partis ailleurs)</option>
                        <option value="adjustment">Ajustements</option>
                        <option value="deleted">Opérations supprimées</option>
                    </select>
                </div>
                <div>
                    <label for="filter-category">Catégorie</label>
                    <select id="filter-category" wire:model.live="category">
                        <option value="">Toutes</option>
                        <option value="none">Non catégorisées</option>
                        @foreach ($categories as $option)
                            <option value="{{ $option->id }}">{{ $option->path() }}{{ $option->isArchived() ? ' (archivée)' : '' }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filter-from">Du</label>
                    <input id="filter-from" type="date" wire:model.live="from">
                </div>
                <div>
                    <label for="filter-to">Au</label>
                    <input id="filter-to" type="date" wire:model.live="to">
                </div>
                <div>
                    <label for="filter-min">Montant min.</label>
                    <input id="filter-min" type="text" inputmode="decimal" wire:model.live.debounce.400ms="min">
                </div>
                <div>
                    <label for="filter-max">Montant max.</label>
                    <input id="filter-max" type="text" inputmode="decimal" wire:model.live.debounce.400ms="max">
                </div>
                <div>
                    <label for="filter-fixed">Charges fixes</label>
                    <select id="filter-fixed" wire:model.live="fixed">
                        <option value="">Indifférent</option>
                        <option value="1">Charges fixes</option>
                    </select>
                </div>
                <div>
                    <label for="filter-exceptional">Exceptionnelles</label>
                    <select id="filter-exceptional" wire:model.live="exceptional">
                        <option value="">Indifférent</option>
                        <option value="1">Dépenses exceptionnelles</option>
                    </select>
                </div>
                <div>
                    <label for="filter-future">Datées dans le futur</label>
                    <select id="filter-future" wire:model.live="future">
                        <option value="">Indifférent</option>
                        <option value="1">Datées dans le futur (non comptées)</option>
                    </select>
                </div>
                @if ($members->isNotEmpty())
                    <div>
                        <label for="filter-sharing">Répartition</label>
                        <select id="filter-sharing" wire:model.live="sharing">
                            <option value="">Indifférent</option>
                            <option value="none">Dépenses communes non réparties</option>
                            <option value="corrected">Répartition corrigée</option>
                        </select>
                    </div>
                @endif
                <div>
                    <label for="filter-sort">Trier par</label>
                    <select id="filter-sort" wire:model.live="sort">
                        <option value="date">Date</option>
                        <option value="label">Libellé</option>
                        <option value="amount">Montant</option>
                    </select>
                </div>
                <div>
                    <label for="filter-direction">Ordre</label>
                    <select id="filter-direction" wire:model.live="direction">
                        <option value="desc">Décroissant</option>
                        <option value="asc">Croissant</option>
                    </select>
                </div>
            </div>
            <div class="actions">
                <button type="button" class="secondary" wire:click="clearFilters">Tout effacer</button>
                <button type="button" popovertarget="filtres" popovertargetaction="hide">Voir : {{ $found }}</button>
            </div>
        </div>

        @if ($chips !== [])
            <div class="chips">
                <span class="hint lead">Filtres actifs :</span>
                @foreach ($chips as [$filter, $said])
                    <button type="button" class="chip" wire:key="chip-{{ $filter }}" wire:click="clearFilter('{{ $filter }}')" aria-label="Retirer le filtre : {{ $said }}">{{ $said }}<x-icon name="x" /></button>
                @endforeach
                <button type="button" class="link" wire:click="clearFilters">Tout effacer</button>
            </div>
        @endif

        @error('min') <p class="error note" role="alert">Montant minimal : {{ $message }}</p> @enderror
        @error('max') <p class="error note" role="alert">Montant maximal : {{ $message }}</p> @enderror
        @if ($this->changed === '1')
            <p class="hint note">Seules les opérations modifiées par votre dernier classement sont listées.</p>
        @endif
        @if ($this->category === 'none')
            <p class="hint note">Les opérations sans catégorie, une à une. <a href="{{ route('uncategorised') }}">Les classer par groupes de même libellé</a></p>
        @endif
        @if ($this->label !== '')
            <p class="hint note">Seules les opérations du libellé « {{ $this->label }} » sont listées.</p>
        @endif
        @if ($this->future === '1')
            <p class="hint note">Seules les opérations datées après aujourd'hui sont listées. Elles sont conservées, mais ne comptent dans aucun solde, total ni analyse avant leur date :
                les filtres qui listent ce qui est compté — dépenses, revenus, entrées et sorties de fonds, ajustements, catégorie, charges fixes, dépenses exceptionnelles — ne les listent pas.</p>
        @endif
        @if ($this->sharing !== '')
            <p class="hint note">
                {{ $this->sharing === 'corrected'
                    ? 'Seules les dépenses des comptes joints de votre foyer dont la répartition a été corrigée à la main sont listées.'
                    : 'Seules les dépenses des comptes joints de votre foyer qu\'aucune clé de répartition ne couvre sont listées : elles ne sont dans la part de personne.' }}
                <a href="{{ route('household') }}">Clés de répartition du foyer</a>
            </p>
        @endif
        @if ($errors->getBag('export')->has('ids'))
            <p class="error note" role="alert">{{ $errors->getBag('export')->first('ids') }}</p>
        @endif

        @if ($lines->isEmpty())
            <p class="note">Aucune opération ne correspond.</p>
        @else
            <x-table :class="$selecting ? 'register selecting' : 'register'" label="Opérations">
                <thead>
                    <tr>
                        <th class="c"><button type="button" class="icon-btn" wire:click="tickPage" aria-label="Tout cocher ou décocher sur cette page"><x-icon name="list-checks" /></button></th>
                        @foreach (['date' => 'Date', 'label' => 'Libellé'] as $column => $title)
                            <th><button type="button" class="link" wire:click="sortBy('{{ $column }}')">{{ $title }}{{ $sort === $column ? ($direction === 'asc' ? ' ▲' : ' ▼') : '' }}</button></th>
                        @endforeach
                        <th>Catégorie</th>
                        <th>Compte</th>
                        <th class="amount"><button type="button" class="link" wire:click="sortBy('amount')">Montant{{ $sort === 'amount' ? ($direction === 'asc' ? ' ▲' : ' ▼') : '' }}</button></th>
                        <th><span class="sr">Détail et actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lines as $line)
                        @php
                            $nature = $line->nature()->value;
                            $natureSaid = $nature === 'expense' && $line->amount_cents > 0 ? 'Remboursement' : $line->nature()->label();
                            $categorisable = ! $line->trashed() && in_array($nature, ['income', 'expense', 'nil'], true);
                            $split = $splits[$line->id] ?? null;
                            $open = ! $line->trashed() && ($detailId === $line->id || ($editing && $editing->id === $line->id) || ($splitting && $splitting->id === $line->id));
                            $named = $line->booked_on->format('d/m/Y').', '.$line->label;
                        @endphp
                        {{-- A removed line has no detail: its row gives its label whole. --}}
                        <tr wire:key="line-{{ $line->id }}" @class(['open' => $open, 'gone' => $line->trashed()])>
                            <td class="c">
                                @if (! $line->trashed())
                                    <label class="tick"><input type="checkbox" wire:model.live="selected" value="{{ $line->id }}" aria-label="Cocher l'opération du {{ $named }}"></label>
                                @endif
                            </td>
                            <td class="date">{{ $line->booked_on->format('d/m/Y') }}</td>
                            <td class="label">
                                <div class="line">
                                    <span class="text" title="{{ $line->label }}">{{ $line->label }}</span>
                                    <span class="marks">
                                        {{-- What the sign of the amount does not say: money received that counts as an expense given back, and the reverse (R-19). --}}
                                        @if ($nature === 'expense' && $line->amount_cents > 0) <x-badge>Remboursement</x-badge> @endif
                                        @if ($nature === 'income' && $line->amount_cents < 0) <x-badge>Revenu</x-badge> @endif
                                        @if ($line->isFixedCharge()) <x-badge>Charge fixe</x-badge> @endif
                                        @if ($line->exceptional && $nature === 'expense') <x-badge>Exceptionnelle</x-badge> @endif
                                        {{-- Kept and shown, but counted nowhere before its day (AD-022): said on the line itself. --}}
                                        @if (! $line->trashed() && $line->isFutureDated()) <x-badge type="warning" class="long">datée dans le futur · non comptée avant le {{ $line->booked_on->format('d/m/Y') }}</x-badge> @endif
                                        {{-- A common expense of the household of the reader that no key covers (AD-024); how the others are split is in the detail. --}}
                                        @if ($split !== null && $split['parts'] === null) <x-badge type="warning">non répartie</x-badge> @endif
                                    </span>
                                </div>
                            </td>
                            <td class="category">
                                @if (! $categorisable)
                                    <span class="nature">{{ $natureSaid }}</span>
                                @else
                                    {{-- The category is what changes it: a click on it goes to the field in which a category is searched,
                                         in its place (DESIGN.md §4.2). From 720 px it is a column; below, a word of the second line. --}}
                                    <span @class(['pick', 'open' => $chooser !== null && $chooser['line']->id === $line->id && ! $open])>
                                        <label for="category-of-{{ $line->id }}" @class(['from-720', 'cat', 'none' => $line->category === null]) title="{{ $line->category ? $line->category->path().' — catégorie '.$line->category_source->label().' : la changer' : 'Choisir une catégorie' }}">{!! $line->category?->parent ? '<span class="parent">'.e($line->category->parent->name).'</span><span class="sep">&nbsp;› </span><span class="leaf">'.e($line->category->name).'</span>' : e($line->category?->path() ?? 'À catégoriser') !!}</label>
                                        <input id="category-of-{{ $line->id }}" type="search" class="cat-search" wire:model.live.debounce.250ms="categorySearch.{{ $line->id }}" wire:keydown.enter="pick('{{ $line->id }}')"
                                            placeholder="Chercher une catégorie" autocomplete="off" maxlength="80" aria-label="Catégorie de l'opération du {{ $named }} : {{ $line->category?->path() ?? 'À catégoriser' }}. Chercher pour la changer, Entrée pour valider la première trouvée">
                                        @if ($line->category && $line->category_source->value !== 'manual') <span class="hint wide-only">auto</span> @endif
                                    </span>
                                    <label for="category-of-{{ $line->id }}" @class(['under-720', 'todo' => $line->category === null])>{{ $line->category?->name ?? 'À catégoriser' }}</label>
                                @endif
                            </td>
                            <td class="account" title="{{ $line->account->name }}"><span>{{ $line->account->name }}</span></td>
                            <td @class(['amount', 'in' => $line->amount_cents > 0])>{{ Money::format($line->amount_cents) }}</td>
                            <td class="more">
                                @if ($line->trashed())
                                    <button type="button" class="link" wire:click="restore('{{ $line->id }}')">Restaurer</button>
                                @else
                                    <button type="button" class="icon-btn" wire:click="toggleDetail('{{ $line->id }}')" aria-expanded="{{ $open ? 'true' : 'false' }}" aria-label="Détail et actions de l'opération du {{ $named }}"><x-icon name="ellipsis" /></button>
                                @endif
                            </td>
                        </tr>
                        @if ($chooser !== null && $chooser['line']->id === $line->id && ! $open)
                            <tr class="detail" wire:key="chooser-{{ $line->id }}">
                                <td colspan="7">@include('livewire.partials.category-chooser')</td>
                            </tr>
                        @endif
                        @if ($open)
                            <tr class="detail" wire:key="detail-{{ $line->id }}">
                                <td colspan="7">
                                    {{-- The search of the row stays while the line is corrected or split: what it finds, and what
                                         choosing it does, is drawn here, right under the row — nothing is chosen that the page did
                                         not show (TellsChoices). --}}
                                    @if ((($editing && $editing->id === $line->id) || ($splitting && $splitting->id === $line->id)) && $chooser !== null && $chooser['line']->id === $line->id)
                                        @include('livewire.partials.category-chooser')
                                    @endif
                                    @if ($editing && $editing->id === $line->id)
                                        @include('livewire.partials.transaction-edit')
                                    @elseif ($splitting && $splitting->id === $line->id)
                                        @include('livewire.partials.transaction-split')
                                    @else
                                        @include('livewire.partials.transaction-detail')
                                    @endif
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </x-table>

            <div class="foot">
                <p>
                    {{ $lines->firstItem() }} à {{ $lines->lastItem() }} sur {{ $lines->total() }} · page {{ $lines->currentPage() }} sur {{ $lines->lastPage() }}
                </p>
                <div class="pager">
                    @if (! $lines->onFirstPage())
                        <button type="button" class="secondary" wire:click="previousPage"><x-icon name="chevron-left" />Page précédente</button>
                    @endif
                    @if ($lines->hasMorePages())
                        <button type="button" class="secondary" wire:click="nextPage">Page suivante<x-icon name="chevron-right" /></button>
                    @endif
                </div>
            </div>

            <div class="tools">
                <button type="button" class="secondary" popovertarget="exporter"><x-icon name="download" />Exporter</button>
                <button type="button" class="secondary" wire:click="recategorise" title="Applique de nouveau le dictionnaire et vos choix aux opérations que personne n'a classées à la main">Classer automatiquement</button>
                <p class="hint">Classer une opération classe aussi celles de même libellé et de même sens non classées à la main. Un choix fait à la main n'est jamais remplacé.</p>
            </div>

            {{-- Plain forms, sent by the browser itself: the file is a direct download, never a Livewire answer. The filters
                 are those of the page; the ticked lines are those the page knows, written in one field. --}}
            <div class="panel" id="exporter" popover role="dialog" aria-label="Exporter">
                <div class="panel-head">
                    <h2>Exporter</h2>
                    <button type="button" class="icon-btn" popovertarget="exporter" popovertargetaction="hide" aria-label="Fermer l'export"><x-icon name="x" /></button>
                </div>
                {{-- The lines changed by a choice are no filter of the address: they are exported like any lines ticked. --}}
                @if ($this->changed === '1')
                    <p class="hint">Les opérations modifiées par un classement ne s'exportent pas d'un bloc : cochez-les, la barre de sélection propose leur export.</p>
                @else
                    <form method="POST" action="{{ route('exports.transactions') }}" class="actions">
                        @csrf
                        @foreach (RegisterFilter::ADDRESS as $filter => $as)
                            <input type="hidden" name="{{ $as }}" value="{{ $this->{$filter} }}">
                        @endforeach
                        <span>Exporter toutes les opérations filtrées ({{ $lines->total() }}) :</span>
                        <button type="submit" class="secondary" name="format" value="csv">CSV</button>
                        <button type="submit" class="secondary" name="format" value="json">JSON</button>
                    </form>
                @endif
                <p class="hint">CSV pour un tableur, JSON pour un autre programme : ce que montre cette page. Pour quelques opérations, cochez-les.
                    <a href="{{ route('exports') }}">Exporter toutes mes données</a></p>
            </div>
        @endif
    </section>

    @if (count($selected) > 0)
        <section class="selection" aria-label="Actions sur la sélection">
            <strong>{{ count($selected) }} sélectionnée(s)</strong>
            <label class="sr" for="bulk-category">Catégorie à donner aux opérations sélectionnées</label>
            <select id="bulk-category" wire:model.live="bulkCategory" aria-describedby="bulk-told{{ $bulkCounted !== '' && $bulkReady ? ' bulk-counted' : '' }}">
                <option value="">Choisir une catégorie…</option>
                <option value="rules">Automatique (rendre le choix aux règles)</option>
                @foreach ($categoryGroups as $kind => $title)
                    <optgroup label="{{ $title }}">
                        @foreach ($choices[$kind] ?? [] as $option)
                            <option value="{{ $option->id }}">{{ $option->path() }}{{ $option->isCommon() ? '' : ' (privée)' }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
            <button type="button" wire:click="categoriseSelected">Catégoriser</button>
            <button type="button" class="secondary" popovertarget="selection-plus">Autres actions</button>
            <button type="button" class="icon-btn" wire:click="cancelSelection" aria-label="Annuler la sélection"><x-icon name="x" /></button>

            <div class="panel" id="selection-plus" popover role="dialog" aria-label="Autres actions sur la sélection">
                <div class="panel-head">
                    <h2>{{ count($selected) }} opération(s) sélectionnée(s)</h2>
                    <button type="button" class="icon-btn" popovertarget="selection-plus" popovertargetaction="hide" aria-label="Fermer les autres actions"><x-icon name="x" /></button>
                </div>
                <div class="actions">
                    <button type="button" class="secondary" wire:click="markSelectedFixed(true)">Marquer charges fixes</button>
                    <button type="button" class="secondary" wire:click="markSelectedFixed(false)">Retirer la marque</button>
                    <button type="button" class="secondary" wire:click="markSelectedExceptional(true)">Marquer exceptionnelles</button>
                    <button type="button" class="secondary" wire:click="markSelectedExceptional(false)">Retirer « exceptionnelle »</button>
                </div>
                <form method="POST" action="{{ route('exports.transactions') }}" class="actions">
                    @csrf
                    @foreach (RegisterFilter::ADDRESS as $filter => $as)
                        <input type="hidden" name="{{ $as }}" value="{{ $this->{$filter} }}">
                    @endforeach
                    <input type="hidden" name="ids" value="{{ implode(',', array_filter($selected, 'is_string')) }}">
                    <span>Exporter les opérations cochées :</span>
                    <button type="submit" class="secondary" name="format" value="csv">CSV</button>
                    <button type="submit" class="secondary" name="format" value="json">JSON</button>
                </form>
            </div>
                {{-- What the category chosen does to the ticked lines and to the other lines of their labels, before it is validated (R-18). --}}
            <p class="told" id="bulk-told" role="status">
                @if ($bulkCategory !== '' && $bulkReady)
                    @if ($bulkTold === null)
                        Ce que ce choix fera sera dit à la validation, avant tout enregistrement.
                    @else
                        {{ $bulkTold }}
                    @endif
                    @if ($bulkLeft > 0) {{ $bulkLeft }} laissée(s) : cette catégorie n'y est pas utilisable. @endif
                    @if ($bulkCategory !== 'rules') Chaque opération cochée devient un choix fait à la main. @endif
                @elseif ($bulkCategory !== '')
                    Aucune opération cochée ne peut prendre cette catégorie.
                @endif
            </p>
            {{-- Those of the ticked lines that will not count as their amount says under this category (R-19), each for what it becomes. --}}
            @if ($bulkCounted !== '' && $bulkReady)
                <x-message type="warning" role="status" class="crossing" id="bulk-counted">{{ $bulkCounted }}</x-message>
            @endif
    </section>
    @endif
</div>
