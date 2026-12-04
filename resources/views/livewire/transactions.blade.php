@use('App\Finance\Money')
@use('App\Finance\RegisterFilter')

<div>
    <h1>Transactions</h1>

    @if ($notice)
        <p class="notice" role="status">{{ $notice }}</p>
    @endif
    @error('register') <p class="error" role="alert">{{ $message }}</p> @enderror

    @if ($inService->isEmpty())
        <p class="card">Pour saisir des opérations, <a href="{{ route('accounts') }}">créez d'abord un compte</a>.</p>
    @else
        <form wire:submit="add" class="card entry">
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
                    <input id="entry-on" type="date" wire:model="entry.on" required>
                </div>
                <div>
                    <label for="entry-account">{{ $entry['type'] === 'transfer' ? 'Depuis le compte' : 'Compte' }}</label>
                    <select id="entry-account" wire:model="entry.account" required>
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
                    <input id="entry-amount" type="text" inputmode="decimal" wire:model="entry.amount" placeholder="12,50" required>
                </div>
                <div class="wide">
                    <label for="entry-label">Libellé</label>
                    <input id="entry-label" type="text" wire:model="entry.label" maxlength="255" required>
                </div>
                <button type="submit">Ajouter</button>
            </div>
            @foreach (['entry.type', 'entry.on', 'entry.account', 'entry.to', 'entry.amount', 'entry.label'] as $field)
                @error($field) <p class="error" role="alert">{{ $message }}</p> @enderror
            @endforeach
        </form>
    @endif

    <section class="card filters">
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
            <div class="wide">
                <label for="filter-search">Recherche dans le libellé</label>
                <input id="filter-search" type="search" wire:model.live.debounce.300ms="search">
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
            <button type="button" class="secondary" wire:click="clearFilters">Effacer les filtres</button>
        </div>
        @if ($this->label !== '')
            <p class="hint">Seules les opérations du libellé « {{ $this->label }} » sont listées. <button type="button" class="link" wire:click="$set('label', '')">Voir tous les libellés</button></p>
        @endif
        @if ($this->future === '1')
            <p class="hint">Seules les opérations datées après aujourd'hui sont listées. Elles sont conservées, mais ne comptent dans aucun solde, total ni analyse avant leur date :
                les filtres qui listent ce qui est compté — dépenses, revenus, entrées et sorties de fonds, ajustements, catégorie, charges fixes, dépenses exceptionnelles — ne les listent pas.
                <button type="button" class="link" wire:click="$set('future', '')">Voir toutes les opérations</button></p>
        @endif
        @if ($this->sharing !== '')
            <p class="hint">
                {{ $this->sharing === 'corrected'
                    ? 'Seules les dépenses des comptes joints de votre foyer dont la répartition a été corrigée à la main sont listées.'
                    : 'Seules les dépenses des comptes joints de votre foyer qu\'aucune clé de répartition ne couvre sont listées : elles ne sont dans la part de personne.' }}
                <a href="{{ route('household') }}">Clés de répartition du foyer</a>
                <button type="button" class="link" wire:click="$set('sharing', '')">Voir toutes les opérations</button>
            </p>
        @endif
        @error('min') <p class="error" role="alert">Montant minimal : {{ $message }}</p> @enderror
        @error('max') <p class="error" role="alert">Montant maximal : {{ $message }}</p> @enderror
    </section>

    @php($editingIsListed = $editing && $lines->contains('id', $editing->id))
    @if ($editing && ! $editingIsListed)
        @include('livewire.partials.transaction-edit')
    @endif
    @if ($splitting && ! $lines->contains('id', $splitting->id))
        @include('livewire.partials.transaction-split')
    @endif

    @if ($lines->isEmpty())
        <p class="card">Aucune opération ne correspond.</p>
    @else
        <section class="card bulk">
            <div class="row">
                <button type="button" class="secondary" wire:click="tickPage">Tout cocher / décocher sur cette page</button>
                <div class="wide">
                    <label for="bulk-category">Catégorie des opérations cochées ({{ count($selected) }})</label>
                    <select id="bulk-category" wire:model="bulkCategory">
                        <option value="">Automatique (rendre le choix aux règles)</option>
                        @foreach (['expense' => 'Dépenses', 'income' => 'Revenus'] as $kind => $title)
                            <optgroup label="{{ $title }}">
                                @foreach ($choices[$kind] ?? [] as $option)
                                    <option value="{{ $option->id }}">{{ $option->path() }}{{ $option->isCommon() ? '' : ' (privée)' }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>
                <button type="button" wire:click="categoriseSelected">Appliquer aux cochées</button>
                <button type="button" class="secondary" wire:click="markSelectedFixed(true)">Marquer charges fixes</button>
                <button type="button" class="secondary" wire:click="markSelectedFixed(false)">Retirer la marque</button>
                <button type="button" class="secondary" wire:click="markSelectedExceptional(true)">Marquer exceptionnelles</button>
                <button type="button" class="secondary" wire:click="markSelectedExceptional(false)">Retirer « exceptionnelle »</button>
                <button type="button" class="secondary" wire:click="recategorise" title="Applique de nouveau le dictionnaire et vos choix aux opérations que personne n'a classées à la main">Classer automatiquement</button>
            </div>
            <p class="hint">Classer une opération classe aussi les autres opérations de même libellé que personne n'a classées à la main.
                Un choix fait à la main n'est jamais remplacé.</p>
        </section>

        <table class="register">
            <thead>
                <tr>
                    @foreach (['date' => 'Date', 'label' => 'Libellé'] as $column => $title)
                        <th><button type="button" class="link" wire:click="sortBy('{{ $column }}')">{{ $title }}{{ $sort === $column ? ($direction === 'asc' ? ' ▲' : ' ▼') : '' }}</button></th>
                    @endforeach
                    <th>Compte</th>
                    <th>Catégorie</th>
                    <th>Nature</th>
                    <th class="amount"><button type="button" class="link" wire:click="sortBy('amount')">Montant{{ $sort === 'amount' ? ($direction === 'asc' ? ' ▲' : ' ▼') : '' }}</button></th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    @php($categorisable = ! $line->trashed() && in_array($line->nature()->value, ['income', 'expense', 'nil'], true))
                    <tr wire:key="line-{{ $line->id }}">
                        <td>
                            @if (! $line->trashed())
                                <input type="checkbox" wire:model="selected" value="{{ $line->id }}" aria-label="Cocher l'opération du {{ $line->booked_on->format('d/m/Y') }}, {{ $line->label }}">
                            @endif
                            {{ $line->booked_on->format('d/m/Y') }}
                        </td>
                        <td>{{ $line->label }}</td>
                        <td>{{ $line->account->name }}</td>
                        <td class="category">
                            @if (! $categorisable)
                                <span class="unknown">—</span>
                            @elseif ($categorisingId === $line->id)
                                <select wire:change="categorise('{{ $line->id }}', $event.target.value)" aria-label="Catégorie de l'opération {{ $line->label }}">
                                    <option value="" @selected($line->category === null)>Automatique</option>
                                    @foreach (['expense' => 'Dépenses', 'income' => 'Revenus'] as $kind => $title)
                                        <optgroup label="{{ $title }}">
                                            {{-- On a joint account, only what every member sees. --}}
                                            @foreach (($choices[$kind] ?? collect())->filter(fn ($option) => $option->isCommon() || ! $line->account->isJoint()) as $option)
                                                <option value="{{ $option->id }}" @selected($line->category_id === $option->id)>{{ $option->path() }}{{ $option->isCommon() ? '' : ' (privée)' }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endforeach
                                </select>
                                <button type="button" class="link" wire:click="$set('categorisingId', null)">Fermer</button>
                            @else
                                <button type="button" class="link" wire:click="$set('categorisingId', '{{ $line->id }}')" title="{{ $line->category ? 'Catégorie '.$line->category_source->label() : 'Choisir une catégorie' }}">{{ $line->category?->path() ?? 'Non catégorisée' }}</button>
                                @if ($line->category && $line->category_source->value !== 'manual') <span class="hint">auto</span> @endif
                            @endif
                        </td>
                        <td>
                            {{ $line->nature()->value === 'expense' && $line->amount_cents > 0 ? 'Remboursement' : $line->nature()->label() }}
                            @if ($line->isFixedCharge()) <span class="hint">· charge fixe</span> @endif
                            @if ($line->exceptional && $line->nature()->value === 'expense') <span class="hint">· exceptionnelle</span> @endif
                            {{-- Kept and shown, but counted nowhere before its day (AD-022). --}}
                            @if (! $line->trashed() && $line->isFutureDated()) <span class="hint">· datée dans le futur · non comptée avant le {{ $line->booked_on->format('d/m/Y') }}</span> @endif
                            {{-- A common expense of the household of the reader: how it is split, or that it is not (AD-024). --}}
                            @if (isset($splits[$line->id]))
                                @php($split = $splits[$line->id])
                                <span class="hint">
                                    @if ($split['parts'] === null)
                                        · non répartie
                                    @else
                                        · répartie : {{ collect($split['parts'])->map(fn (int $part, int $member) => ($people[$member] ?? 'Ancien membre').' '.Money::format($part))->implode(', ') }}
                                        ({{ $split['correction'] !== null
                                            ? 'corrigée par '.($split['correction']->author?->name ?? '—').' le '.$split['correction']->created_at->format('d/m/Y')
                                            : 'clé du '.$split['key']?->starts_on->format('d/m/Y') }})
                                    @endif
                                </span>
                            @endif
                        </td>
                        <td class="amount">{{ Money::format($line->amount_cents) }}</td>
                        <td class="actions">
                            @if ($line->trashed())
                                <button type="button" class="link" wire:click="restore('{{ $line->id }}')">Restaurer</button>
                            @else
                                <button type="button" class="link" wire:click="startEditing('{{ $line->id }}')">{{ $line->nature()->value === 'adjustment' ? 'Historique' : 'Modifier' }}</button>
                                @if ($line->nature()->value === 'expense' || $line->fixed_charge)
                                    @php($marked = $line->isFixedCharge() || $line->fixed_charge === true)
                                    <button type="button" class="link" wire:click="markFixed('{{ $line->id }}', {{ $marked ? 'false' : 'true' }})">{{ $marked ? 'N\'est plus une charge fixe' : 'Charge fixe' }}</button>
                                @endif
                                @if ($line->nature()->value === 'expense' && $line->amount_cents < 0)
                                    <a href="{{ route('recurrences', ['depuis' => $line->id]) }}" title="Suivre les paiements de ce libellé comme charge fixe ou abonnement">Suivre</a>
                                @endif
                                @if ($line->nature()->value === 'expense' || $line->exceptional)
                                    <button type="button" class="link" wire:click="markExceptional('{{ $line->id }}', {{ $line->exceptional ? 'false' : 'true' }})">{{ $line->exceptional ? 'N\'est plus exceptionnelle' : 'Exceptionnelle' }}</button>
                                @endif
                                @if (isset($splits[$line->id]))
                                    <button type="button" class="link" wire:click="startSplitting('{{ $line->id }}')">Corriger la répartition</button>
                                    @if ($splits[$line->id]['correction'] !== null)
                                        <button type="button" class="link" wire:click="revertSplit('{{ $line->id }}')">Revenir à la clé</button>
                                    @endif
                                @endif
                                @if (in_array($line->nature()->value, ['income', 'expense', 'adjustment', 'nil'], true))
                                    <button type="button" class="link danger" wire:click="remove('{{ $line->id }}')" wire:confirm="Supprimer cette opération ? Elle pourra être restaurée.">Supprimer</button>
                                @endif
                            @endif
                        </td>
                    </tr>
                    @if ($editing && $editing->id === $line->id)
                        <tr wire:key="edit-{{ $line->id }}">
                            <td colspan="7">@include('livewire.partials.transaction-edit')</td>
                        </tr>
                    @endif
                    @if ($splitting && $splitting->id === $line->id)
                        <tr wire:key="split-{{ $line->id }}">
                            <td colspan="7">@include('livewire.partials.transaction-split')</td>
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>

        <p class="pages">
            {{ $lines->total() }} opération(s) · page {{ $lines->currentPage() }} sur {{ $lines->lastPage() }}
            @if (! $lines->onFirstPage())
                <button type="button" class="link" wire:click="previousPage">Page précédente</button>
            @endif
            @if ($lines->hasMorePages())
                <button type="button" class="link" wire:click="nextPage">Page suivante</button>
            @endif
        </p>

        {{-- Plain forms, sent by the browser itself: the file is a direct download, never a Livewire answer. The filters are
             those of the page; the ticked lines are read from the page as it stands, in one field (Alpine, as Livewire ships it).
             Its script is the one that evaluates no text as code (config/livewire.php): only the list itself and its own
             members are read here, no global object. --}}
        <section class="card">
            <h2>Exporter</h2>
            @if ($errors->getBag('export')->has('ids'))
                <p class="error" role="alert">{{ $errors->getBag('export')->first('ids') }}</p>
            @endif
            <form method="POST" action="{{ route('exports.transactions') }}" class="actions">
                @csrf
                @foreach (RegisterFilter::ADDRESS as $filter => $as)
                    <input type="hidden" name="{{ $as }}" value="{{ $this->{$filter} }}">
                @endforeach
                <input type="hidden" name="ids" :value="$wire.selected.join(',')">
                <span>Exporter les opérations cochées :</span>
                <button type="submit" class="secondary" name="format" value="csv" :disabled="$wire.selected.length === 0">CSV</button>
                <button type="submit" class="secondary" name="format" value="json" :disabled="$wire.selected.length === 0">JSON</button>
            </form>
            <form method="POST" action="{{ route('exports.transactions') }}" class="actions">
                @csrf
                @foreach (RegisterFilter::ADDRESS as $filter => $as)
                    <input type="hidden" name="{{ $as }}" value="{{ $this->{$filter} }}">
                @endforeach
                <span>Exporter toutes les opérations filtrées ({{ $lines->total() }}) :</span>
                <button type="submit" class="secondary" name="format" value="csv">CSV</button>
                <button type="submit" class="secondary" name="format" value="json">JSON</button>
            </form>
            <p class="hint">CSV pour un tableur, JSON pour un autre programme. Le fichier contient ce que cette page vous montre de ces opérations, dans le même ordre.
                <a href="{{ route('exports') }}">Exporter toutes mes données</a></p>
        </section>
    @endif
</div>
