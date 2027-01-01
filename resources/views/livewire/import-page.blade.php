@use('App\Finance\Money')
@use('App\Enums\RowMatch')
@use('App\Enums\RowOutcome')
@use('App\Imports\CsvProfile')

<div>
    <x-offline />
    <h1>Import de « {{ $import->filename }} »</h1>
    <p class="hint">
        Compte « {{ $import->account->name }} » · fichier {{ strtoupper($import->format) }} reçu le {{ $import->created_at->format('d/m/Y à H:i') }}
        de {{ $import->user->name }}{{ $import->profile_name ? ' · profil « '.$import->profile_name.' »' : '' }}
        · <a href="{{ route('imports') }}">Tous les imports</a>
    </p>

    @include('livewire.partials.import-steps', ['step' => $import->isDraft() ? ($mapping ? 2 : 3) : 4, 'format' => $import->format])

    <x-result :message="$notice" :error="$errors->first('import')" />

    @if ($import->isDraft() && $mapping)
        {{-- Step 2: how to read the CSV file --}}
        <form wire:submit="preview" class="card">
            <h2>Étape 2 sur 4 — Colonnes et réglages</h2>
            @if ($asBefore)
                <x-message type="info" role="status">Réglages repris de votre import confirmé le {{ $previous->confirmed_at->format('d/m/Y') }}
                    sur ce compte (« {{ $previous->filename }} »). Vérifiez-les : tous restent modifiables.</x-message>
            @endif
            <p class="hint">Indiquez comment lire ce fichier.@unless ($asBefore || $profileId !== '') Les valeurs proposées viennent de son contenu : vérifiez-les.@endunless
                Une date ou un montant qui ne se lit pas exactement ainsi sera signalé, jamais deviné.</p>

            <div class="row">
                <div>
                    <label for="profile">Profil enregistré</label>
                    <select id="profile" wire:model.live="profileId">
                        <option value="">Aucun (réglages ci-dessous)</option>
                        @foreach ($profiles as $profile)
                            <option value="{{ $profile->id }}">{{ $profile->name }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($profileId !== '')
                    <button type="button" class="secondary" wire:click="deleteProfile" wire:confirm="Supprimer ce profil ?">Supprimer ce profil</button>
                @endif
            </div>

            <h3>Format</h3>
            <div class="row">
                <div>
                    <label for="delimiter">Séparateur de colonnes</label>
                    <select id="delimiter" wire:model.live="settings.delimiter">
                        <option value=";">Point-virgule</option>
                        <option value=",">Virgule</option>
                        <option value="{{ "\t" }}">Tabulation</option>
                    </select>
                </div>
                <div>
                    <label for="encoding">Encodage</label>
                    <select id="encoding" wire:model.live="settings.encoding">
                        @foreach (CsvProfile::ENCODINGS as $encoding)
                            <option value="{{ $encoding }}">{{ $encoding }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="skip-lines">Lignes à ignorer au début</label>
                    <input id="skip-lines" type="text" inputmode="numeric" wire:model.live.debounce.400ms="settings.skip_lines">
                </div>
                <div>
                    <label for="has-header">Première ligne</label>
                    <select id="has-header" wire:model.live="settings.has_header">
                        <option value="1">Noms des colonnes</option>
                        <option value="0">Déjà une opération</option>
                    </select>
                </div>
            </div>
            @error('sample') <p class="error" role="alert">{{ $message }}</p> @enderror

            @if ($sample)
                <h3>Début du fichier, lu ainsi</h3>
                <x-table label="Début du fichier, lu ainsi">
                    <thead>
                        <tr>@foreach ($sample['columns'] as $column)<th>{{ $column }}</th>@endforeach</tr>
                    </thead>
                    <tbody>
                        @foreach ($sample['rows'] as $cells)
                            <tr>@foreach ($cells as $cell)<td>{{ $cell }}</td>@endforeach</tr>
                        @endforeach
                    </tbody>
                </x-table>

                @php($columnOptions = $sample['columns'])
                <h3>Colonnes</h3>
                <div class="row">
                    <div>
                        <label for="date-column">Date de l'opération</label>
                        <select id="date-column" wire:model="settings.date_column" required>
                            <option value="">Choisir…</option>
                            @foreach ($columnOptions as $column)<option value="{{ $column }}">{{ $column }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label for="date-format">Format des dates</label>
                        <select id="date-format" wire:model="settings.date_format" required>
                            <option value="">Choisir…</option>
                            @foreach (['d/m/Y' => 'JJ/MM/AAAA', 'd/m/y' => 'JJ/MM/AA', 'd-m-Y' => 'JJ-MM-AAAA', 'd.m.Y' => 'JJ.MM.AAAA', 'Y-m-d' => 'AAAA-MM-JJ', 'Ymd' => 'AAAAMMJJ', 'm/d/Y' => 'MM/JJ/AAAA'] as $format => $shown)
                                <option value="{{ $format }}">{{ $shown }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="label-column">Libellé</label>
                        <select id="label-column" wire:model="settings.label_column" required>
                            <option value="">Choisir…</option>
                            @foreach ($columnOptions as $column)<option value="{{ $column }}">{{ $column }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label for="label-column-2">Suite du libellé (facultatif)</label>
                        <select id="label-column-2" wire:model="settings.label_column_2">
                            <option value="">Aucune</option>
                            @foreach ($columnOptions as $column)<option value="{{ $column }}">{{ $column }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label for="reference-column">Référence bancaire (facultatif)</label>
                        <select id="reference-column" wire:model.live="settings.reference_column">
                            <option value="">Aucune</option>
                            @foreach ($columnOptions as $column)<option value="{{ $column }}">{{ $column }}</option>@endforeach
                        </select>
                    </div>
                </div>
                <div class="row">
                    <div>
                        <label for="reference-nature">Nature de cette référence</label>
                        <select id="reference-nature" wire:model="settings.reference_is_unique">
                            <option value="0">Une référence quelconque (mandat, numéro de carte, libellé court…)</option>
                            <option value="1">Un identifiant unique par opération, jamais répété</option>
                        </select>
                    </div>
                </div>
                <p class="hint">Une référence est conservée avec chaque ligne. Elle ne fait reconnaître un doublon avec certitude que si vous
                    indiquez ici qu'elle identifie chaque opération de façon unique (et qu'elle est retrouvée avec le même jour et le même
                    montant). Dans le doute, laissez « une référence quelconque » : les lignes déjà présentes vous seront proposées, jamais écartées d'office.
                    Si vous choisissez une autre colonne, ou une autre façon de découper le fichier, ce choix revient à « une référence quelconque » : il se confirme colonne par colonne.</p>

                <h3>Montants</h3>
                <div class="row">
                    <div>
                        <label for="amounts">Présentation</label>
                        <select id="amounts" wire:model.live="settings.amounts">
                            <option value="one">Une colonne, avec un signe</option>
                            <option value="two">Deux colonnes : débit et crédit</option>
                        </select>
                    </div>
                    @if (($settings['amounts'] ?? 'one') === 'two')
                        <div>
                            <label for="debit-column">Débit (sorties)</label>
                            <select id="debit-column" wire:model="settings.debit_column" required>
                                <option value="">Choisir…</option>
                                @foreach ($columnOptions as $column)<option value="{{ $column }}">{{ $column }}</option>@endforeach
                            </select>
                        </div>
                        <div>
                            <label for="credit-column">Crédit (entrées)</label>
                            <select id="credit-column" wire:model="settings.credit_column" required>
                                <option value="">Choisir…</option>
                                @foreach ($columnOptions as $column)<option value="{{ $column }}">{{ $column }}</option>@endforeach
                            </select>
                        </div>
                        <div>
                            <label for="debit-sign">Écriture des débits</label>
                            <select id="debit-sign" wire:model="settings.debit_sign" required>
                                <option value="">Choisir…</option>
                                <option value="positive">Positifs : 12,00 est une sortie</option>
                                <option value="negative">Négatifs : -12,00 est une sortie</option>
                            </select>
                        </div>
                    @else
                        <div>
                            <label for="amount-column">Montant</label>
                            <select id="amount-column" wire:model="settings.amount_column" required>
                                <option value="">Choisir…</option>
                                @foreach ($columnOptions as $column)<option value="{{ $column }}">{{ $column }}</option>@endforeach
                            </select>
                        </div>
                        <div>
                            <label for="invert-sign">Signe</label>
                            <select id="invert-sign" wire:model="settings.invert_sign">
                                <option value="0">Les sorties sont négatives</option>
                                <option value="1">Les sorties sont positives</option>
                            </select>
                        </div>
                    @endif
                    <div>
                        <label for="decimal-separator">Séparateur décimal</label>
                        <select id="decimal-separator" wire:model.live="settings.decimal_separator" required>
                            <option value="">Choisir…</option>
                            <option value=",">Virgule (12,50)</option>
                            <option value=".">Point (12.50)</option>
                        </select>
                    </div>
                    {{-- As for the thousands below: the separator the file shows without doubt is told, never put in place of the setting. --}}
                    @if ($fileDecimal !== '' && ($settings['decimal_separator'] ?? '') !== '' && $fileDecimal !== $settings['decimal_separator'])
                        <x-message type="info" role="status">D'après les montants de ce fichier, le séparateur décimal est
                            « {{ $fileDecimal === ',' ? 'Virgule (12,50)' : 'Point (12.50)' }} », et non celui indiqué ci-dessus. Vérifiez ce réglage : il n'est pas modifié à votre place.</x-message>
                    @endif
                    @php($thousandsOptions = [\App\Livewire\ImportPage::NO_THOUSANDS => 'Aucun (1234)', ' ' => 'Espace (1 234)', '.' => 'Point (1.234)', ',' => 'Virgule (1,234)', "'" => "Apostrophe (1'234)"])
                    <div>
                        <label for="thousands-separator">Séparateur de milliers</label>
                        <select id="thousands-separator" wire:model.live="settings.thousands_separator" required>
                            <option value="">Choisir…</option>
                            @foreach ($thousandsOptions as $value => $shown)<option value="{{ $value }}">{{ $shown }}</option>@endforeach
                        </select>
                    </div>
                </div>
                {{-- Never chosen in the user's place: proposed when the amounts of the file leave no doubt, asked otherwise.
                     A separator the file is written with is told when the setting is another one; a file that writes none
                     says nothing against a setting. --}}
                @php($chosenThousands = $settings['thousands_separator'] ?? '')
                @if (isset($thousandsOptions[$fileThousands]) && $fileThousands !== $chosenThousands)
                    <x-message type="info" role="status">D'après les montants de ce fichier, le séparateur de milliers est
                        « {{ $thousandsOptions[$fileThousands] }} »@if ($chosenThousands !== ''), et non celui indiqué ci-dessus. Vérifiez ce réglage : il n'est pas modifié à votre place.@else. Indiquez-le ci-dessus : il n'est pas choisi à votre place.@endif</x-message>
                @elseif ($chosenThousands === '')
                    <p class="hint">Les montants de ce fichier ne suffisent pas à proposer le séparateur de milliers : indiquez-le
                        (« Aucun » si cette banque écrit 1234,56 sans rien entre les milliers).</p>
                @endif

                <h3>Profil</h3>
                <label class="inline"><input type="checkbox" wire:model.live="saveProfile"> Enregistrer ces réglages comme profil, pour les prochains relevés de cette banque</label>
                @if ($saveProfile)
                    <label for="profile-name">Nom du profil</label>
                    <input id="profile-name" type="text" wire:model="profileName" maxlength="80" placeholder="Ma banque — compte courant">
                    <p class="hint">Un profil du même nom est remplacé.</p>
                @endif
                @error('profileName') <p class="error" role="alert">{{ $message }}</p> @enderror
            @endif

            @error('settings') <p class="error" role="alert">{{ $message }}</p> @enderror
            <div class="actions">
                <button type="submit">Prévisualiser</button>
                <button type="button" class="secondary" wire:click="abandon" wire:confirm="Abandonner cet import ? Son fichier sera effacé.">Abandonner</button>
            </div>
        </form>
    @else
        @php($classes = $summary['classes'])
        @php($outcomes = $summary['outcomes'])
        @php($invalid = $classes[RowMatch::Invalid->value] ?? 0)
        @php($draft = $import->isDraft())
        @php($undecided = $outcomes['undecided'] ?? 0)
        <div class="card">
            @if ($draft)
                <h2>Étape 3 sur 4 — Vérification</h2>
                <p class="hint">Rien n'est encore écrit dans le registre : les nombres ci-dessous disent ce que fera la confirmation.
                    @if ($import->format === 'csv')
                        @if ($asBefore)
                            Fichier lu avec les réglages de votre import confirmé le {{ $previous->confirmed_at->format('d/m/Y') }} sur ce compte (« {{ $previous->filename }} »).
                        @elseif ($import->profile_name)
                            Fichier lu avec le profil « {{ $import->profile_name }} ».
                        @else
                            Fichier lu avec les réglages indiqués à l'étape 2.
                        @endif
                        <button type="button" class="link" wire:click="remap">Modifier la lecture du fichier</button>
                    @endif
                </p>
                @if ($import->format === 'csv' && ($import->settings['reference_is_unique'] ?? false))
                    {{-- A declaration that makes certain duplicates (R-15): shown wherever it comes from, the settings of an earlier import included. --}}
                    <p class="hint">La colonne « {{ $import->settings['reference_column'] }} » est lue comme l'identifiant unique de chaque opération, comme vous l'avez déclaré :
                        une ligne de même identifiant, même jour et même montant qu'une ligne déjà importée sur ce compte est un doublon certain, écartée sans choix.</p>
                @endif
                @if ($import->repeatsAnEarlierFile())
                    <p class="notice">Ce fichier a déjà été importé dans ce compte. Ses lignes sont comparées au registre comme celles de tout relevé.</p>
                @endif
            @else
                <h2>Étape 4 sur 4 — Rapport</h2>
                <p>
                    Import confirmé le {{ $import->confirmed_at?->format('d/m/Y à H:i') }} par {{ $import->user->name }}.
                    @if (! $import->isConfirmed())
                        <strong>Annulé le {{ $import->cancelled_at?->format('d/m/Y à H:i') }} par {{ $import->canceller?->name }}.</strong>
                    @endif
                </p>
            @endif

            @if ($invalid > 0)
                {{-- Never mixed with the lines left out by choice or with the duplicates: these could not be read, or not imported yet. --}}
                <x-message type="warning">
                    <p @if ($draft) role="alert" @endif><strong>{{ $invalid }} ligne(s) sur {{ $summary['lines'] }} {{ $draft ? 'ne peuvent pas être importées' : 'n\'ont pas été importées' }} :
                        {{ $draft ? 'elles ne seront pas écrites dans le registre.' : 'elles ne sont pas dans le registre.' }}</strong>
                        Ce ne sont ni des lignes ignorées par choix, ni des doublons. Les totaux et la période ci-dessous ne les comptent pas.</p>
                    <ul>
                        @foreach ($summary['reasons'] as $reason => $count)
                            <li>{{ $count }} ligne(s) — {{ $reason }}</li>
                        @endforeach
                    </ul>
                    @if ($draft && $import->format === 'csv')
                        <p>Une date ou un montant illisible vient souvent d'un réglage de lecture : format des dates, séparateur décimal, séparateur de milliers.</p>
                    @endif
                    <div class="actions">
                        <a class="btn secondary" href="#lignes" wire:click="$set('show', '{{ RowMatch::Invalid->value }}')">Voir ces lignes</a>
                        @if ($draft && $import->format === 'csv')
                            <button type="button" wire:click="remap">Modifier la lecture du fichier</button>
                        @endif
                    </div>
                </x-message>
            @endif

            {{-- The five results (AD-031), and the lines still to decide: what confirming will do, or what it did. --}}
            <h3>{{ $draft ? 'En confirmant' : 'Résultat' }}</h3>
            <div class="tiles import-tiles">
                @foreach ([
                    [RowOutcome::Created, $draft ? 'À créer' : 'Créées', Money::format($summary['created_in']).' en entrées · '.Money::format($summary['created_out']).' en sorties'],
                    [RowOutcome::Matched, $draft ? 'Déjà dans le registre, à rapprocher' : 'Rapprochées', $draft ? 'rien n’est créé pour elles' : 'opérations du registre laissées telles quelles'],
                    [RowOutcome::Duplicate, 'Doublons certains', 'même identifiant d’opération'],
                    [RowOutcome::Skipped, $draft ? 'À ignorer' : 'Ignorées', $summary['skipped_deleted'] > 0 ? 'dont '.$summary['skipped_deleted'].' supprimée(s) précédemment' : 'par choix'],
                    [RowOutcome::Invalid, 'Invalides', 'jamais importées'],
                ] as [$outcome, $name, $hint])
                    <div @class(['tile', 'warn' => $outcome === RowOutcome::Invalid && $invalid > 0])>
                        <p class="label">{{ $name }}</p>
                        <p class="value">{{ $outcomes[$outcome->value] ?? 0 }}</p>
                        <p class="hint">{{ $hint }}</p>
                    </div>
                @endforeach
                @if ($draft)
                    <div @class(['tile', 'warn' => $undecided > 0])>
                        <p class="label">À trancher</p>
                        <p class="value">{{ $undecided }}</p>
                        <p class="hint">@if ($undecided > 0)<a href="#a-trancher">une décision par ligne</a>@else aucune ligne @endif</p>
                    </div>
                @endif
            </div>
            <p class="hint">{{ $summary['lines'] }} ligne(s) lue(s){{ $summary['from'] ? ', du '.$summary['from']->format('d/m/Y').' au '.$summary['to']->format('d/m/Y') : '' }}
                · total des entrées du fichier{{ $invalid > 0 ? ', hors lignes invalides' : '' }} : {{ Money::format($summary['in']) }}
                · total des sorties du fichier{{ $invalid > 0 ? ', hors lignes invalides' : '' }} : {{ Money::format($summary['out']) }}</p>

            @if ($draft && $proposals !== [])
                @php($sources = collect($proposals)->countBy(fn (array $proposal) => $proposal[1]?->value ?? 'none'))
                <p>Catégories prévues des {{ count($proposals) }} opération(s) à créer : {{ $sources->get('learned', 0) }} d'après vos choix,
                    {{ $sources->get('dictionary', 0) }} d'après le dictionnaire, {{ $sources->get('none', 0) }} à catégoriser.
                    <span class="hint">Une prévision, refaite à chaque affichage : la confirmation applique les règles de catégorisation de son moment.</span></p>
            @endif

            <details class="import-detail" wire:ignore.self>
                <summary>Comparaison avec le registre, ligne par ligne</summary>
                <x-table class="summary" label="Comparaison avec le registre">
                    <tbody>
                        <tr><th>Nouvelles transactions</th><td class="amount">{{ $classes[RowMatch::New->value] ?? 0 }}</td>
                            <th>Correspondances probables</th><td class="amount">{{ $classes[RowMatch::Probable->value] ?? 0 }}</td></tr>
                        <tr><th>Doublons certains (identifiant d'opération)</th><td class="amount">{{ $classes[RowMatch::Certain->value] ?? 0 }}</td>
                            <th>Correspondances ambiguës, à trancher</th><td class="amount">{{ $classes[RowMatch::Ambiguous->value] ?? 0 }}</td></tr>
                        <tr><th>Supprimées précédemment</th><td class="amount">{{ $classes[RowMatch::Deleted->value] ?? 0 }}</td>
                            <th>Lignes invalides</th><td class="amount">{{ $classes[RowMatch::Invalid->value] ?? 0 }}</td></tr>
                    </tbody>
                </x-table>
            </details>

            @if ($import->statement_balance_on !== null)
                <p>
                    Solde indiqué par le relevé au {{ $import->statement_balance_on->format('d/m/Y') }} : <strong>{{ Money::format($import->statement_balance_cents) }}</strong>.
                    @if ($draft)
                        Il sera comparé au solde calculé une fois l'import confirmé.
                    @elseif ($computed === null)
                        Le solde calculé de ce compte est inconnu à cette date (solde initial absent ou postérieur) : aucune comparaison.
                    @elseif ($computed === $import->statement_balance_cents)
                        Le solde calculé aujourd'hui à cette date est identique.
                    @else
                        Solde calculé aujourd'hui à cette date : {{ Money::format($computed) }}, soit un écart de <strong>{{ Money::format($import->statement_balance_cents - $computed) }}</strong>.
                        Rien n'est ajusté automatiquement : le <a href="{{ route('accounts') }}">rapprochement du compte</a> permet d'enregistrer un ajustement motivé.
                    @endif
                </p>
            @endif

            @if (($summary['sign_mismatches'] ?? 0) > 0)
                <p class="notice"><strong>{{ $summary['sign_mismatches'] }} ligne(s) portent un débit de signe contraire à la convention du profil</strong>
                    (débits {{ ($import->settings['debit_sign'] ?? '') === 'negative' ? 'négatifs' : 'positifs' }}). Elles ne sont pas importées, ni comme dépenses ni comme revenus.
                    Si ce sont des contre-passations, saisissez-les à la main après vérification ; si la convention déclarée est fausse, {{ $draft ? 'modifiez la lecture du fichier.' : 'annulez cet import et reprenez-le avec la bonne convention.' }}</p>
            @endif

            @if ($suspected > 0)
                <p class="notice">{{ $suspected }} opération(s) créée(s) par cet import ressemble(nt) à la moitié d'un virement entre vos comptes.
                    Elles restent des opérations ordinaires tant que vous ne l'avez pas confirmé : <a href="{{ route('transfers') }}">voir les virements supposés</a>.</p>
            @endif

            @if ($pending->isNotEmpty())
                <section id="a-trancher">
                    <h3>Lignes à trancher ({{ $pending->count() }})</h3>
                    <p class="hint">Plusieurs opérations du registre peuvent correspondre à chacune de ces lignes : choisissez pour chacune.
                        Aucune n'est rapprochée à votre place.</p>
                    @include('livewire.partials.import-rows', ['label' => 'Lignes à trancher', 'list' => $pending, 'keyPrefix' => 'pending'])
                </section>
            @endif

            @if ($draft)
                @if ($invalid > 0 && $invalid < $summary['lines'])
                    {{-- Asked for the preview shown, never ticked beforehand: the component forgets it as soon as the draft changes. --}}
                    <label class="inline"><input type="checkbox" wire:model.live="withoutInvalid">
                        J'importe ce relevé sans ses {{ $invalid }} ligne(s) invalide(s) : je sais qu'elles ne seront pas dans le registre.</label>
                @elseif ($invalid > 0)
                    <x-message type="error" role="alert">Aucune ligne de ce relevé ne peut être importée : il n'y a rien à confirmer.
                        {{ $import->format === 'csv' ? 'Modifiez la lecture du fichier, ou abandonnez cet import.' : 'Abandonnez cet import.' }}</x-message>
                @endif
                <div class="actions">
                    <button type="button" wire:click="confirm" wire:loading.attr="disabled" wire:target="confirm" @disabled($undecided > 0 || ($invalid > 0 && ! $withoutInvalid))>Confirmer l'import</button>
                    @if ($import->format === 'csv')
                        <button type="button" class="secondary" wire:click="remap">Modifier la lecture du fichier</button>
                    @endif
                    <button type="button" class="secondary" wire:click="abandon" wire:confirm="Abandonner cet import ? Son fichier sera effacé.">Abandonner</button>
                </div>
                @if ($invalid > 0 && $invalid < $summary['lines'] && ! $withoutInvalid)
                    <p class="hint">Pour confirmer, cochez d'abord la case ci-dessus, ou corrigez la lecture des lignes invalides.</p>
                @endif
                @if ($undecided > 0)
                    <p class="hint">Tranchez d'abord les lignes « à trancher » : aucune n'est rapprochée à votre place.</p>
                @endif
            @elseif ($import->isConfirmed())
                @if ($fate === null)
                    <div class="actions">
                        <button type="button" class="secondary" wire:click="$set('confirmingCancellation', true)">Annuler cet import…</button>
                    </div>
                @else
                    <div class="card">
                        <h3>Annuler cet import : conséquences</h3>
                        <ul>
                            <li><strong>{{ count($fate['remove']) }}</strong> opération(s) créée(s) par cet import iront dans les opérations supprimées, d'où chacune peut être restaurée.</li>
                            <li>{{ $fate['untouched'] }} opération(s) qui existaient avant l'import ne changent pas.</li>
                            <li>{{ count($fate['corrected']) }} opération(s) corrigée(s) à la main depuis l'import sont conservées.</li>
                            <li>{{ count($fate['transfer']) }} opération(s) faisant partie d'un virement confirmé sont conservées.</li>
                            <li>{{ count($fate['shared']) }} opération(s) retrouvée(s) par un autre import sont conservées.</li>
                            <li>{{ $fate['already_removed'] }} opération(s) déjà supprimée(s) le restent.</li>
                        </ul>
                        <div class="actions">
                            <button type="button" class="danger" wire:click="cancel">Confirmer l'annulation</button>
                            <button type="button" class="secondary" wire:click="$set('confirmingCancellation', false)">Ne pas annuler</button>
                        </div>
                    </div>
                @endif
            @endif
        </div>

        <section id="lignes">
            <h2>Lignes du relevé</h2>
            <div class="row">
                <div>
                    <label for="show">Lignes affichées</label>
                    <select id="show" wire:model.live="show">
                        <option value="">Toutes ({{ $summary['lines'] }})</option>
                        @foreach (RowMatch::cases() as $class)
                            @if (($classes[$class->value] ?? 0) > 0)
                                <option value="{{ $class->value }}">{{ $class->label() }} ({{ $classes[$class->value] }})</option>
                            @endif
                        @endforeach
                    </select>
                </div>
            </div>
            @if ($rows === null)
                <button type="button" class="secondary" wire:click="showAllLines">Afficher les {{ $summary['lines'] }} ligne(s)</button>
            @else
                @include('livewire.partials.import-rows', ['label' => 'Lignes du relevé', 'list' => $rows, 'keyPrefix' => 'row'])
                @include('livewire.partials.pages', ['pages' => $rows, 'what' => 'ligne(s)'])
            @endif
        </section>
    @endif
</div>
