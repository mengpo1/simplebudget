@use('App\Finance\Money')
@use('App\Livewire\Recurrences')

<div>
    <h1>Charges et abonnements</h1>

    <x-result :message="$notice" :error="$errors->first('recurrences')" />

    <p class="hint">
        Une dépense récurrente revient à une fréquence identifiable. Vous dites ce qu'elle est : une <strong>charge fixe</strong> — ses paiements
        comptent alors dans le reste à vivre —, un <strong>abonnement</strong>, les deux, ou une simple récurrence. Rien n'est jamais prévu ni écrit
        dans le registre : seuls les paiements réellement effectués comptent.
    </p>

    @if ($toFollow)
        <section class="card" wire:key="follow-{{ $toFollow->id }}">
            <h2>Suivre « {{ $toFollow->label }} »</h2>
            <p class="hint">Tous les paiements de ce libellé sur « {{ $toFollow->account->name }} » seront rattachés à cette dépense récurrente, passés et à venir.</p>
            <form wire:submit="follow">
                @include('livewire.partials.recurrence-form')
                <label class="inline"><input type="checkbox" wire:model="form.only_amount"> Seulement les paiements de {{ Money::format(-$toFollow->amount_cents) }} exactement (ce libellé sert aussi à autre chose)</label>
                <button type="submit">Suivre</button>
                <button type="button" class="secondary" wire:click="$set('from', '')">Annuler</button>
            </form>
        </section>
    @endif

    @if ($proposals->isNotEmpty())
        <section class="card">
            <h2>À confirmer ({{ $proposals->count() }})</h2>
            <p class="hint">Détectées dans vos opérations, sur plusieurs paiements de suite. Tant que vous n'avez rien décidé, elles ne comptent nulle part.</p>
            <x-table class="plain" label="Dépenses récurrentes à confirmer">
                <thead>
                    <tr><th>Libellé</th><th>Compte</th><th>Fréquence</th><th class="amount">Dernier paiement</th><th>Montants</th><th>Décision</th></tr>
                </thead>
                <tbody>
                    @foreach ($proposals as $row)
                        @php($recurrence = $row['recurrence'])
                        <tr wire:key="proposal-{{ $recurrence->id }}">
                            <td>
                                <a href="{{ route('transactions', ['compte' => $recurrence->account_id, 'libelle' => $recurrence->label_key]) }}">{{ $recurrence->name }}</a>
                                @if ($recurrence->amount_cents !== null) <span class="hint">· paiements de {{ Money::format(-$recurrence->amount_cents) }}</span> @endif
                            </td>
                            <td>{{ $recurrence->account->name }}</td>
                            <td>{{ $recurrence->frequency->label() }} <span class="hint">· {{ $row['count'] }} paiement(s)</span></td>
                            <td class="amount">{{ $row['last'] === null ? '—' : Money::format($row['last']) }}<br><span class="hint">{{ $row['last_on'] === null ? '' : \Carbon\CarbonImmutable::parse($row['last_on'])->format('d/m/Y') }}</span></td>
                            <td>{{ $row['steady'] ? 'à peu près constants' : 'variables' }}</td>
                            <td class="actions">
                                <button type="button" class="link" wire:click="confirm('{{ $recurrence->id }}', 'fixed')">Charge fixe</button>
                                <button type="button" class="link" wire:click="confirm('{{ $recurrence->id }}', 'subscription')">Abonnement</button>
                                <button type="button" class="link" wire:click="confirm('{{ $recurrence->id }}', 'both')">Les deux</button>
                                <button type="button" class="link" wire:click="confirm('{{ $recurrence->id }}', 'plain')">Simple récurrence</button>
                                <button type="button" class="link danger" wire:click="reject('{{ $recurrence->id }}')">Refuser</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        </section>
    @endif

    <section class="card">
        <div class="row">
            <div>
                <label for="recurrence-view">Afficher</label>
                <select id="recurrence-view" wire:model.live="view">
                    @foreach (Recurrences::VIEWS as $value => $name)
                        <option value="{{ $value }}">{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <button type="button" class="secondary" wire:click="detect" title="Recalcule les dépenses récurrentes et les alertes de tous vos comptes">Relancer les détections</button>
        </div>
        <p class="hint">
            Équivalent mensuel de ce qui est suivi : abonnements {{ Money::format($monthly['subscriptions']) }}, charges fixes {{ Money::format($monthly['fixed']) }}.
            Un équivalent est une estimation tirée du dernier montant payé et de la fréquence : ni un paiement, ni une prévision.
        </p>

        @if ($listed->isEmpty())
            <p class="hint">Rien à afficher ici. Une dépense récurrente se confirme ci-dessus quand elle est détectée, ou se crée depuis une opération du registre (« Suivre »).</p>
        @else
            <x-table class="plain" label="Charges et abonnements suivis">
                <thead>
                    <tr>
                        <th>Nom</th><th>Catégorie et compte</th><th>Fréquence</th>
                        <th class="amount">Dernier montant</th><th class="amount">Équivalent mensuel</th><th class="amount">Équivalent annuel</th><th>État</th><th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($listed as $row)
                        @php($recurrence = $row['recurrence'])
                        <tr wire:key="recurrence-{{ $recurrence->id }}">
                            <td>
                                {{ $recurrence->name }}
                                <br><span class="hint">{{ collect([$recurrence->fixed_charge ? 'charge fixe' : null, $recurrence->subscription ? 'abonnement' : null])->filter()->implode(' · ') ?: 'simple récurrence' }}{{ $row['steady'] ? '' : ' · montant variable' }}</span>
                            </td>
                            <td>{{ $row['category']?->path() ?? 'sans catégorie' }}<br><span class="hint">{{ $recurrence->account->name }}</span></td>
                            <td>{{ $recurrence->frequency->label() }}</td>
                            <td class="amount">{{ $row['last'] === null ? '—' : Money::format($row['last']) }}<br><span class="hint">{{ $row['last_on'] === null ? 'aucun paiement' : \Carbon\CarbonImmutable::parse($row['last_on'])->format('d/m/Y') }}</span></td>
                            <td class="amount">{{ $row['monthly'] === null ? '—' : Money::format($row['monthly']) }}</td>
                            <td class="amount">{{ $row['yearly'] === null ? '—' : Money::format($row['yearly']) }}</td>
                            <td>
                                @switch($row['standing'])
                                    @case('active') actif @break
                                    @case('uncertain') <span title="Aucun paiement depuis plus longtemps que sa fréquence ne le laisse attendre : rien ne dit pour autant qu'il est résilié">incertain</span> @break
                                    @default terminé
                                @endswitch
                                @if ($recurrence->state->value === 'rejected') <span class="hint">· refusée</span> @endif
                            </td>
                            <td class="actions">
                                <button type="button" class="link" wire:click="$set('openId', '{{ $recurrence->id }}')">Paiements</button>
                                <button type="button" class="link" wire:click="startEditing('{{ $recurrence->id }}')">Corriger</button>
                                @if ($recurrence->state->value === 'confirmed')
                                    <button type="button" class="link" wire:click="stop('{{ $recurrence->id }}')" wire:confirm="Arrêter le suivi de « {{ $recurrence->name }} » ? Son historique est conservé.">Arrêter le suivi</button>
                                @else
                                    <button type="button" class="link" wire:click="resume('{{ $recurrence->id }}')">Reprendre le suivi</button>
                                @endif
                            </td>
                        </tr>
                        @if ($editingId === $recurrence->id)
                            <tr wire:key="edit-{{ $recurrence->id }}">
                                <td colspan="8">
                                    <form wire:submit="amend" class="card">
                                        <h3>Corriger « {{ $recurrence->name }} »</h3>
                                        @include('livewire.partials.recurrence-form')
                                        <button type="submit">Enregistrer</button>
                                        <button type="button" class="secondary" wire:click="$set('editingId', null)">Annuler</button>
                                        <button type="button" class="link danger" wire:click="reject('{{ $recurrence->id }}')" wire:confirm="Ce n'est pas une dépense récurrente ? Elle ne sera plus suivie ni proposée.">Ce n'est pas une dépense récurrente</button>
                                    </form>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </section>

    @if ($open)
        @php($recurrence = $open['recurrence'])
        <section class="card" wire:key="open-{{ $recurrence->id }}">
            <h2>{{ $recurrence->name }} — paiements et historique</h2>
            <p>
                {{ $open['count'] }} paiement(s) sur « {{ $recurrence->account->name }} » ·
                réellement payé sur les douze derniers mois : <strong>{{ Money::format($open['paid']) }}</strong> ·
                <a href="{{ route('transactions', ['compte' => $recurrence->account_id, 'libelle' => $recurrence->label_key]) }}">Voir les opérations de ce libellé</a>
            </p>

            <h3>Variations de montant</h3>
            @if ($open['changes'] === [])
                <p class="hint">{{ $open['steady'] ? 'Aucun changement de prix constaté.' : 'Le montant varie d’un paiement à l’autre : il n’y a pas de prix établi dont suivre les changements.' }}</p>
            @else
                <x-table class="plain" label="Variations de montant">
                    <thead><tr><th>Date</th><th class="amount">Ancien montant</th><th class="amount">Nouveau montant</th><th class="amount">Écart</th><th class="amount">Variation</th><th>Nature</th></tr></thead>
                    <tbody>
                        @foreach (array_reverse($open['changes']) as $change)
                            <tr>
                                <td>{{ \Carbon\CarbonImmutable::parse($change['on'])->format('d/m/Y') }}</td>
                                <td class="amount">{{ Money::format(-$change['from']) }}</td>
                                <td class="amount">{{ Money::format(-$change['to']) }}</td>
                                <td class="amount">{{ Money::format($change['from'] - $change['to']) }}</td>
                                <td class="amount">{{ \App\Finance\Analysis::percent(\App\Finance\Analysis::variation(-$change['from'], -$change['to'])) }}</td>
                                <td>{{ match ($change['lasting']) { true => 'changement durable', false => 'ponctuel : le montant est revenu', default => 'à suivre : un seul paiement à ce montant' } }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            @endif

            <h3>Derniers paiements</h3>
            <x-table class="plain" label="Derniers paiements">
                <thead><tr><th>Date</th><th>Libellé</th><th class="amount">Montant</th></tr></thead>
                <tbody>
                    @foreach ($payments as $payment)
                        <tr>
                            <td>{{ $payment->booked_on->format('d/m/Y') }}</td>
                            <td>{{ $payment->label }}</td>
                            <td class="amount">{{ Money::format(-$payment->amount_cents) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>

            <h3>Décisions</h3>
            <ul class="hint">
                @forelse ($recurrence->history as $entry)
                    <li>{{ \Carbon\CarbonImmutable::parse($entry['at'])->setTimezone(config('app.timezone'))->format('d/m/Y H:i') }} — {{ $entry['action'] }}{{ ($entry['name'] ?? null) ? ', par '.$entry['name'] : '' }}</li>
                @empty
                    <li>Détectée automatiquement ; aucune décision pour l'instant.</li>
                @endforelse
            </ul>
            <button type="button" class="secondary" wire:click="$set('openId', '')">Fermer</button>
        </section>
    @endif
</div>
