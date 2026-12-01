@use('App\Finance\Money')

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
                    <option value="adjustment">Ajustements</option>
                    <option value="deleted">Opérations supprimées</option>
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
            <button type="button" class="secondary" wire:click="clearFilters">Effacer les filtres</button>
        </div>
        @error('min') <p class="error" role="alert">Montant minimal : {{ $message }}</p> @enderror
        @error('max') <p class="error" role="alert">Montant maximal : {{ $message }}</p> @enderror
    </section>

    @php($editingIsListed = $editing && $lines->contains('id', $editing->id))
    @if ($editing && ! $editingIsListed)
        @include('livewire.partials.transaction-edit')
    @endif

    @if ($lines->isEmpty())
        <p class="card">Aucune opération ne correspond.</p>
    @else
        <table class="register">
            <thead>
                <tr>
                    @foreach (['date' => 'Date', 'label' => 'Libellé'] as $column => $title)
                        <th><button type="button" class="link" wire:click="sortBy('{{ $column }}')">{{ $title }}{{ $sort === $column ? ($direction === 'asc' ? ' ▲' : ' ▼') : '' }}</button></th>
                    @endforeach
                    <th>Compte</th>
                    <th>Nature</th>
                    <th class="amount"><button type="button" class="link" wire:click="sortBy('amount')">Montant{{ $sort === 'amount' ? ($direction === 'asc' ? ' ▲' : ' ▼') : '' }}</button></th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr wire:key="line-{{ $line->id }}">
                        <td>{{ $line->booked_on->format('d/m/Y') }}</td>
                        <td>{{ $line->label }}</td>
                        <td>{{ $line->account->name }}</td>
                        <td>{{ $line->nature()->label() }}</td>
                        <td class="amount">{{ Money::format($line->amount_cents) }}</td>
                        <td class="actions">
                            @if ($line->trashed())
                                <button type="button" class="link" wire:click="restore('{{ $line->id }}')">Restaurer</button>
                            @else
                                <button type="button" class="link" wire:click="startEditing('{{ $line->id }}')">{{ $line->nature()->value === 'adjustment' ? 'Historique' : 'Modifier' }}</button>
                                @if (in_array($line->nature()->value, ['income', 'expense', 'adjustment', 'nil'], true))
                                    <button type="button" class="link danger" wire:click="remove('{{ $line->id }}')" wire:confirm="Supprimer cette opération ? Elle pourra être restaurée.">Supprimer</button>
                                @endif
                            @endif
                        </td>
                    </tr>
                    @if ($editing && $editing->id === $line->id)
                        <tr wire:key="edit-{{ $line->id }}">
                            <td colspan="6">@include('livewire.partials.transaction-edit')</td>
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
    @endif
</div>
