@use('App\Finance\Money')
@use('App\Imports\CsvProfile')
@use('App\Loans\ScheduleImport')
{{--
    The schedule of the lender, imported from a CSV file for the loan that is open (DF-031): the
    file, how to read it, what was read — with what blocks and what does not add up —, then the
    confirmation. $import comes from App\Livewire\Loans; nothing is written before the confirmation,
    no instalment becomes a line of the register, and the file is not kept.
--}}
<h3>Échéancier du prêteur</h3>
@error('file') <p class="error" role="alert">{{ $message }}</p> @enderror
@error('settings') <p class="error" role="alert">{{ $message }}</p> @enderror
@if ($import === null)
    <div class="row">
        <div>
            <label for="schedule-file">Importer un fichier CSV</label>
            <input id="schedule-file" type="file" wire:model="file" accept=".csv,.txt,text/csv,text/plain">
        </div>
    </div>
    <p class="hint">
        CSV seulement (ni PDF, ni image), 5 Mo et {{ ScheduleImport::MAX_ROWS }} lignes au plus. Colonnes attendues : date, capital amorti, intérêts ; facultatives : assurance, frais,
        capital restant dû, total. L'échéancier importé remplace celui du crédit après prévisualisation et confirmation ; les paiements déjà rapprochés sont conservés sur l'échéance
        de date la plus proche (à 15 jours près). Aucune échéance ne devient une opération, et le fichier n'est pas conservé.
    </p>
@elseif ($step === 'columns')
    <form wire:submit="preview" class="card">
        <h3>Lecture du fichier</h3>
        <p class="hint">Indiquez comment lire ce fichier. Une date ou un montant qui ne se lit pas exactement ainsi bloque l'import : rien n'est deviné.</p>
        <div class="row">
            <div>
                <label for="schedule-delimiter">Séparateur de colonnes</label>
                <select id="schedule-delimiter" wire:model.live="settings.delimiter">
                    <option value=";">Point-virgule</option>
                    <option value=",">Virgule</option>
                    <option value="{{ "\t" }}">Tabulation</option>
                </select>
            </div>
            <div>
                <label for="schedule-encoding">Encodage</label>
                <select id="schedule-encoding" wire:model.live="settings.encoding">
                    @foreach (CsvProfile::ENCODINGS as $encoding)
                        <option value="{{ $encoding }}">{{ $encoding }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="schedule-skip">Lignes à ignorer au début</label>
                <input id="schedule-skip" type="text" inputmode="numeric" wire:model.live.debounce.400ms="settings.skip_lines">
            </div>
            <div>
                <label for="schedule-header">Première ligne</label>
                <select id="schedule-header" wire:model.live="settings.has_header">
                    <option value="1">Noms des colonnes</option>
                    <option value="0">Déjà une échéance</option>
                </select>
            </div>
        </div>
        <div class="row">
            <div>
                <label for="schedule-date-format">Format des dates</label>
                <select id="schedule-date-format" wire:model="settings.date_format">
                    @foreach (['d/m/Y' => 'JJ/MM/AAAA', 'd/m/y' => 'JJ/MM/AA', 'd-m-Y' => 'JJ-MM-AAAA', 'd.m.Y' => 'JJ.MM.AAAA', 'Y-m-d' => 'AAAA-MM-JJ', 'Ymd' => 'AAAAMMJJ', 'm/d/Y' => 'MM/JJ/AAAA'] as $format => $shown)
                        <option value="{{ $format }}">{{ $shown }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="schedule-decimal">Séparateur décimal</label>
                <select id="schedule-decimal" wire:model="settings.decimal_separator">
                    <option value=",">Virgule (1234,56)</option>
                    <option value=".">Point (1234.56)</option>
                </select>
            </div>
            <div>
                <label for="schedule-thousands">Séparateur de milliers</label>
                <select id="schedule-thousands" wire:model="settings.thousands_separator">
                    <option value="">Aucun</option>
                    <option value=" ">Espace</option>
                    <option value=".">Point</option>
                    <option value=",">Virgule</option>
                    <option value="'">Apostrophe</option>
                </select>
            </div>
        </div>
        <h3>Colonnes</h3>
        <div class="row">
            @foreach (ScheduleImport::ROLES as $role => $name)
                <div>
                    <label for="schedule-{{ $role }}">{{ $name }}{{ in_array($role, ['date', 'principal', 'interest'], true) ? '' : ' (facultatif)' }}</label>
                    <select id="schedule-{{ $role }}" wire:model="settings.{{ $role }}">
                        <option value="">{{ in_array($role, ['date', 'principal', 'interest'], true) ? 'Choisir…' : 'Aucune' }}</option>
                        @foreach ($import['columns'] as $column)
                            <option value="{{ $column }}">{{ $column }}</option>
                        @endforeach
                    </select>
                </div>
            @endforeach
        </div>
        <button type="submit">Prévisualiser</button>
        <button type="button" class="secondary" wire:click="cancelImport">Abandonner l'import</button>
    </form>
@elseif ($import['read'] !== null)
    @php($read = $import['read'])
    <div class="card">
        <h3>Prévisualisation — {{ count($read['rows']) }} ligne(s) lue(s)</h3>
        @if ($read['blocking'] > 0)
            <p class="error" role="alert">{{ $read['blocking'] }} ligne(s) bloquante(s) : rien ne peut être importé tant qu'elles ne se lisent pas. Corrigez le fichier ou la façon de le lire.</p>
        @else
            <p class="hint">Toutes les lignes se lisent. Rien n'est encore écrit : l'échéancier du crédit sera remplacé à la confirmation.</p>
        @endif
        @foreach ($read['warnings'] as $warning)
            <p class="notice" role="status">Incohérence signalée : {{ $warning }}</p>
        @endforeach
        <x-table class="plain" label="Prévisualisation de l’échéancier lu">
            <thead>
                <tr>
                    <th>Ligne</th><th>Date</th><th class="amount">Capital</th><th class="amount">Intérêts</th><th class="amount">Assurance</th><th class="amount">Frais</th>
                    <th class="amount">Total lu</th><th class="amount">Restant dû après</th><th>À vérifier</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($read['rows'] as $line)
                    <tr wire:key="read-{{ $line['position'] }}">
                        <td>{{ $line['position'] }}</td>
                        <td>{{ $line['due_on'] === null ? '—' : \Carbon\CarbonImmutable::parse($line['due_on'])->format('d/m/Y') }}</td>
                        @foreach (['principal', 'interest', 'insurance', 'fees', 'total', 'balance'] as $part)
                            <td class="amount">{{ $line[$part] === null ? '—' : Money::format($line[$part]) }}</td>
                        @endforeach
                        <td>
                            @foreach ($line['errors'] as $problem)
                                <span class="error">Bloquant : {{ $problem }}</span>
                            @endforeach
                            @foreach ($line['warnings'] as $problem)
                                <span class="hint">Incohérence : {{ $problem }}</span>
                            @endforeach
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <button type="button" wire:click="confirmImport" @disabled($read['blocking'] > 0)
            wire:confirm="Remplacer l'échéancier de ce crédit par celui du fichier ? Aucune opération n'est créée.">Confirmer : remplacer l'échéancier</button>
        <button type="button" class="secondary" wire:click="remap">Modifier la lecture</button>
        <button type="button" class="secondary" wire:click="cancelImport">Abandonner l'import</button>
    </div>
@else
    <p><button type="button" class="secondary" wire:click="remap">Revoir la lecture du fichier</button> <button type="button" class="secondary" wire:click="cancelImport">Abandonner l'import</button></p>
@endif
