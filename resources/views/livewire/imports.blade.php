<div>
    <h1>Importer</h1>

    <x-result :message="$notice" />

    @if ($accounts->isEmpty())
        <p class="card">Pour importer un relevé, <a href="{{ route('accounts') }}">créez d'abord un compte</a>.</p>
    @else
        <form wire:submit="receive" class="card">
            <h2>Importer des relevés</h2>
            <p class="hint">Étape 1 sur 4. Fichiers CSV ou OFX exportés depuis votre banque, 5 Mo au plus chacun.
                Chaque fichier ne doit contenir que les opérations du compte choisi : exportez un compte à la fois.
                Rien n'est écrit dans le registre avant votre confirmation, après prévisualisation.</p>
            <div class="row">
                <div>
                    <label for="import-account">Compte</label>
                    <select id="import-account" wire:model="account" required>
                        <option value="">Choisir…</option>
                        @foreach ($accounts as $option)
                            <option value="{{ $option->id }}">{{ $option->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="wide">
                    <label for="import-files">Fichiers du relevé</label>
                    <input id="import-files" type="file" wire:model="files" multiple accept=".csv,.txt,.tsv,.ofx,text/csv,text/plain">
                </div>
                <button type="submit" wire:loading.attr="disabled" wire:target="files, receive">Continuer</button>
            </div>
            <p class="hint" wire:loading wire:target="files">Envoi du fichier…</p>
            @foreach (['account', 'files', 'files.*'] as $field)
                @error($field) <p class="error" role="alert">{{ $message }}</p> @enderror
            @endforeach
        </form>
    @endif

    @if ($drafts->isNotEmpty())
        <h2>Imports à terminer</h2>
        @error('drafts') <p class="error" role="alert">{{ $message }}</p> @enderror
        <x-table label="Imports à terminer">
            <thead>
                <tr><th>Reçu le</th><th>Compte</th><th>Fichier</th><th>État</th><th><span class="sr">Actions</span></th></tr>
            </thead>
            <tbody>
                @foreach ($drafts as $draft)
                    <tr wire:key="draft-{{ $draft->id }}">
                        <td>{{ $draft->created_at->format('d/m/Y H:i') }}</td>
                        <td>{{ $draft->account->name }}</td>
                        <td>{{ $draft->filename }}</td>
                        <td>{{ $draft->previewed_at === null ? 'Colonnes à indiquer' : 'Prévisualisation à confirmer' }}</td>
                        <td class="actions">
                            <a href="{{ route('imports.show', ['id' => $draft->id]) }}">Continuer</a>
                            <button type="button" class="link danger" wire:click="abandon('{{ $draft->id }}')" wire:confirm="Abandonner cet import ? Son fichier sera effacé.">Abandonner</button>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <p class="hint">Un import laissé en attente est effacé au bout de {{ \App\Models\Import::DRAFT_DAYS }} jours.</p>
    @endif

    <h2>Historique</h2>
    @if ($history->isEmpty())
        <p class="card">Aucun import pour l'instant.</p>
    @else
        <x-table label="Historique des imports">
            <thead>
                <tr><th>Date</th><th>Compte</th><th>Fichier</th><th>Par</th><th>Résultat</th><th>État</th><th><span class="sr">Actions</span></th></tr>
            </thead>
            <tbody>
                @foreach ($history as $import)
                    <tr wire:key="import-{{ $import->id }}">
                        <td>{{ $import->confirmed_at?->format('d/m/Y H:i') }}</td>
                        <td>{{ $import->account->name }}</td>
                        <td>{{ $import->filename }} <span class="hint">({{ strtoupper($import->format) }}{{ $import->profile_name ? ', profil « '.$import->profile_name.' »' : '' }})</span></td>
                        <td>{{ $import->user->name }}</td>
                        <td>{{ $import->created_count }} créée(s), {{ $import->matched_count }} rapprochée(s), {{ $import->duplicate_count }} doublon(s) certain(s), {{ $import->skipped_count }} ignorée(s), {{ $import->invalid_count }} invalide(s)</td>
                        <td>{{ $import->isConfirmed() ? 'Confirmé' : 'Annulé le '.$import->cancelled_at?->format('d/m/Y') }}</td>
                        <td><a href="{{ route('imports.show', ['id' => $import->id]) }}">Détail</a></td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        @include('livewire.partials.pages', ['pages' => $history, 'what' => 'import(s)'])
    @endif
</div>
