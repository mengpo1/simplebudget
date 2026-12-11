@use('App\Finance\Money')

{{-- Correction of one line of the register, and its history. Included by livewire/transactions. --}}
<section class="card edit">
    <h2>
        @if ($editMode === 'transfer')
            Modifier le virement
        @elseif ($editMode === 'fixed')
            Ajustement
        @else
            Modifier l'opération
        @endif
    </h2>

    @if ($editMode === 'transfer')
        <p class="hint">Vous avez saisi ce virement : son montant et son libellé se modifient sur ses deux lignes à la fois. Sa date aussi, si vous la changez ici ; sinon chaque ligne garde la sienne.</p>
    @elseif ($editMode === 'fixed')
        <p class="hint">Un ajustement ne se modifie pas : supprimez-le et refaites le rapprochement du compte.</p>
        @error('edit.label') <p class="error" role="alert">{{ $message }}</p> @enderror
        <button type="button" class="secondary" wire:click="$set('editingId', null)">Fermer</button>
    @elseif ($editMode === 'locked')
        <p class="hint">Cette ligne fait partie d'un virement confirmé : ni son montant ni son compte ne se modifient, et elle ne se supprime pas.</p>
    @endif

    @if ($editing->isFutureDated())
        <p class="hint">Cette opération est datée dans le futur : elle ne compte dans aucun solde, total ni analyse avant le {{ $editing->booked_on->format('d/m/Y') }}.
            @if ($editMode !== 'fixed') Sa date peut rester telle quelle ou être ramenée à aujourd'hui ou avant, pas déplacée vers un autre jour à venir. @endif</p>
    @endif

    @if ($editMode !== 'fixed')
    <form wire:submit="save">
        <div class="row">
            @if ($editMode === 'line')
                <div>
                    <label for="edit-type">Type</label>
                    <select id="edit-type" wire:model="edit.type">
                        <option value="expense">Dépense</option>
                        <option value="income">Revenu</option>
                    </select>
                </div>
            @endif
            <div>
                <label for="edit-on">Date</label>
                <input id="edit-on" type="date" wire:model="edit.on" required>
            </div>
            @if ($editMode === 'line')
                <div>
                    <label for="edit-account">Compte</label>
                    <select id="edit-account" wire:model="edit.account">
                        {{-- A line only moves between accounts seen by the same people (R-13). --}}
                        @foreach ($inService->filter->sharesAudienceWith($editing->account)->concat([$editing->account])->unique('id') as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            @if ($editMode !== 'locked')
                <div>
                    <label for="edit-amount">Montant</label>
                    <input id="edit-amount" type="text" inputmode="decimal" wire:model="edit.amount" required>
                </div>
            @endif
            <div class="wide">
                <label for="edit-label">Libellé</label>
                <input id="edit-label" type="text" wire:model="edit.label" maxlength="255" required>
            </div>
        </div>
        @foreach (['edit.type', 'edit.on', 'edit.account', 'edit.amount', 'edit.label'] as $field)
            @error($field) <p class="error" role="alert">{{ $message }}</p> @enderror
        @endforeach

        <button type="submit">Enregistrer</button>
        <button type="button" class="secondary" wire:click="$set('editingId', null)">Annuler</button>
        @if ($editMode === 'transfer')
            <button type="button" class="secondary" wire:click="dissolve" wire:confirm="Dissocier ce virement ? Ses deux lignes restent, et redeviennent une dépense et un revenu ordinaires.">Dissocier les deux lignes</button>
            <button type="button" class="danger" wire:click="remove('{{ $editing->id }}')" wire:confirm="Supprimer ce virement ? Ses deux lignes seront supprimées ensemble. Restaurer l'une d'elles restaurera le virement entier.">Supprimer le virement</button>
        @endif
    </form>
    @if ($editMode === 'line' && $editing->amount_cents !== 0)
        <p class="hint">Cette opération est la moitié d'un virement entre deux comptes ? <a href="{{ route('transfers', ['ligne' => $editing->id]) }}">La rattacher à un virement</a>.</p>
    @endif
    @endif

    <h3>Historique</h3>
    <x-table label="Historique de l’opération">
        <thead>
            <tr>
                <th>Quand</th>
                <th>Action</th>
                <th>Par</th>
                <th>Date</th>
                <th>Compte</th>
                <th>Libellé</th>
                <th>Catégorie</th>
                <th class="amount">Montant</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($editing->versions as $version)
                <tr>
                    <td>{{ $version->created_at->format('d/m/Y H:i') }}</td>
                    <td>{{ $version->action->label() }}</td>
                    <td>{{ $version->user?->name ?? '—' }}</td>
                    <td>{{ $version->booked_on->format('d/m/Y') }}</td>
                    <td>{{ $version->account->name }}</td>
                    <td>{{ $version->label }}</td>
                    <td>
                        {{ $version->category?->path() ?? ($version->category_id ? 'Catégorie non visible' : '—') }}
                        @if ($version->category_source) <span class="hint">({{ $version->category_source->label() }})</span> @endif
                        @if ($version->fixed_charge) <span class="hint">· charge fixe</span> @endif
                        @if ($version->fixed_charge === false) <span class="hint">· dite non fixe</span> @endif
                        @if ($version->exceptional) <span class="hint">· exceptionnelle</span> @endif
                    </td>
                    <td class="amount">{{ Money::format($version->amount_cents) }}</td>
                </tr>
            @endforeach
        </tbody>
    </x-table>
</section>
