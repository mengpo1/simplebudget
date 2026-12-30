<div>
    <h1>Importer</h1>

    <x-result :message="$notice" />

    @if ($drafts->isNotEmpty())
        {{-- First on the page: the home page leads here to finish them. The author's own drafts only. --}}
        <section id="a-terminer">
            <h2>Imports à terminer</h2>
            @error('drafts') <p class="error" role="alert">{{ $message }}</p> @enderror
            <x-table label="Imports à terminer">
                <thead>
                    <tr><th>Reçu le</th><th>Compte</th><th>Fichier</th><th>Où il en est</th><th>Effacé le</th><th><span class="sr">Actions</span></th></tr>
                </thead>
                <tbody>
                    @foreach ($drafts as $draft)
                        <tr wire:key="draft-{{ $draft->id }}">
                            <td>{{ $draft->created_at->format('d/m/Y H:i') }}</td>
                            <td>{{ $draft->account->name }}</td>
                            <td>{{ $draft->filename }}</td>
                            <td>
                                @if ($draft->previewed_at === null)
                                    Colonnes à indiquer
                                @else
                                    Prévisualisation à confirmer{{ $draft->format === 'csv' ? ($draft->profile_name ? ' · profil « '.$draft->profile_name.' »' : ' · réglages enregistrés') : '' }}
                                    @if ($draft->decided_count > 0) · {{ $draft->decided_count }} décision(s) conservée(s)@endif
                                @endif
                            </td>
                            <td>{{ $draft->created_at->addDays(\App\Models\Import::DRAFT_DAYS)->format('d/m/Y') }}</td>
                            <td class="actions">
                                <a href="{{ route('imports.show', ['id' => $draft->id]) }}">Reprendre</a>
                                <button type="button" class="link danger" wire:click="abandon('{{ $draft->id }}')" wire:confirm="Abandonner cet import ? Son fichier sera effacé.">Abandonner</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <p class="hint">Un import laissé en attente est effacé au bout de {{ \App\Models\Import::DRAFT_DAYS }} jours. Rien n'est écrit dans le registre tant qu'il n'est pas confirmé.</p>
        </section>
    @endif

    {{-- The steps of a new import, next to its first step: the imports to finish above are at steps of their own. --}}
    @include('livewire.partials.import-steps', ['step' => 1])

    @if ($accounts->isEmpty())
        <p class="card">Pour importer un relevé, <a href="{{ route('accounts') }}">créez d'abord un compte</a>.</p>
    @elseif ($sections !== [])
        <form wire:submit="mapAccounts" class="card">
            <h2>Associer les relevés aux comptes</h2>
            <p class="hint">Choisissez le compte correspondant à chaque relevé, ou ignorez-le. Vous vérifierez ensuite chaque prévisualisation séparément.</p>
            @foreach ($sections as $index => $section)
                <div class="row" wire:key="statement-{{ $index }}">
                    <div class="wide">
                        <label for="destination-{{ $index }}">Relevé {{ $index + 1 }} : {{ $section['label'] }} · {{ $section['count'] }} opération(s)</label>
                        <select id="destination-{{ $index }}" wire:model="destinations.{{ $index }}" required>
                            <option value="">Choisir…</option>
                            <option value="ignore">Ignorer ce relevé</option>
                            @foreach ($accounts as $option)
                                <option value="{{ $option->id }}">{{ $option->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            @endforeach
            @foreach (['destinations', 'files', 'files.*'] as $field)
                @error($field) <p class="error" role="alert">{{ $message }}</p> @enderror
            @endforeach
            <button type="submit" wire:loading.attr="disabled">Prévisualiser les relevés</button>
            <button type="button" class="secondary" wire:click="cancelMapping">Annuler</button>
        </form>
    @else
        <form wire:submit="receive" class="card">
            <h2>Importer des relevés</h2>
            <p class="hint">Étape 1 sur 4. Fichiers CSV ou OFX de votre banque, 5 Mo au plus, Choisissez le compte pour des fichiers ordinaires. Un fichier OFX multicomptes se transmet seul, sans compte présélectionné.
                Rien n'est écrit dans le registre avant votre confirmation.</p>
            <div class="row">
                <div>
                    <label for="import-account">Compte</label>
                    <select id="import-account" wire:model="account">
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
