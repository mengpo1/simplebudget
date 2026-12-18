@use('App\Finance\Money')
@use('App\Livewire\Recurrences')

<div>
    <div class="with-info">
        <h1>Charges et abonnements</h1>
        <x-info label="Charges et abonnements">
            Une dépense récurrente revient à une fréquence identifiable. Vous dites ce qu'elle est : une <strong>charge fixe</strong> — ses paiements
            comptent alors dans le reste à vivre —, un <strong>abonnement</strong>, les deux, ou une simple récurrence. Rien n'est jamais prévu ni écrit
            dans le registre : seuls les paiements réellement effectués comptent.
        </x-info>
    </div>

    <x-result :message="$notice" :error="$errors->first('recurrences')" />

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
        <section class="card follow">
            <div class="card-head">
                <h2>À confirmer ({{ $proposals->count() }})</h2>
                <span class="badge warning">proposition{{ $proposals->count() > 1 ? 's' : '' }} : rien n'est compté</span>
            </div>
            <p class="hint">Détectées dans vos opérations, sur plusieurs paiements de suite. Tant que vous n'avez rien décidé, elles ne comptent nulle part.</p>
            <x-table class="plain compact" label="Dépenses récurrentes à confirmer">
                <thead>
                    <tr><th>Libellé</th><th>Compte</th><th>Fréquence</th><th class="amount">Dernier paiement</th><th>Montants</th><th>Décision</th></tr>
                </thead>
                <tbody>
                    @foreach ($proposals as $row)
                        @php($recurrence = $row['recurrence'])
                        <tr wire:key="proposal-{{ $recurrence->id }}">
                            <td class="lead">
                                <a href="{{ route('transactions', ['compte' => $recurrence->account_id, 'libelle' => $recurrence->label_key]) }}">{{ $recurrence->name }}</a>
                                @if ($recurrence->amount_cents !== null) <span class="hint">· paiements de {{ Money::format(-$recurrence->amount_cents) }}</span> @endif
                            </td>
                            <td>{{ $recurrence->account->name }}</td>
                            <td>{{ $recurrence->frequency->label() }} <span class="hint">· {{ $row['count'] }} paiement(s)</span></td>
                            <td class="amount key">{{ $row['last'] === null ? '—' : Money::format($row['last']) }}<br><span class="hint">{{ $row['last_on'] === null ? '' : \Carbon\CarbonImmutable::parse($row['last_on'])->format('d/m/Y') }}</span></td>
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

    @if ($rises->isNotEmpty())
        <section class="card follow">
            <div class="card-head">
                <h2>Hausses de prix récentes ({{ $rises->count() }})</h2>
            </div>
            <p class="hint">Variations constatées aujourd'hui sur les paiements de ce que vous suivez : la dernière hausse qui n'est pas ponctuelle — durable ou encore à suivre —, datant de 90 jours au plus, tant que le dernier paiement reste au-dessus de l'ancien prix. Rien n'est décidé ici : les alertes de hausse se traitent dans les <a href="{{ route('alerts') }}">alertes</a>. Celles-ci datent de la dernière détection (« Relancer les détections ») et, au-delà de 90 jours, restent ouvertes jusqu'à votre réponse : elles peuvent différer un temps de cette carte.</p>
            <x-table class="plain compact" label="Hausses de prix récentes">
                <thead><tr><th>Nom</th><th>Date</th><th class="amount">Ancien montant</th><th class="amount">Nouveau montant</th><th class="amount">Écart</th><th>Nature</th></tr></thead>
                <tbody>
                    @foreach ($rises as $row)
                        <tr wire:key="rise-{{ $row['recurrence']->id }}">
                            <td class="lead">{{ $row['recurrence']->name }}<br><span class="hint">{{ $row['recurrence']->account->name }}</span></td>
                            <td class="nowrap">{{ \Carbon\CarbonImmutable::parse($row['rise']['on'])->format('d/m/Y') }}</td>
                            <td class="amount">{{ Money::format(-$row['rise']['from']) }}</td>
                            <td class="amount">{{ Money::format(-$row['rise']['to']) }}</td>
                            <td class="amount key">+{{ Money::format($row['rise']['from'] - $row['rise']['to']) }} <span class="hint">({{ \App\Finance\Analysis::percent(\App\Finance\Analysis::variation(-$row['rise']['from'], -$row['rise']['to'])) }})</span></td>
                            <td>{{ $row['rise']['lasting'] === true ? 'durable : le paiement suivant a répété ce montant' : 'à suivre : aucun paiement suivant au même montant' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        </section>
    @endif

    <section class="card follow">
        <div class="card-head">
            <h2>Ce qui est suivi</h2>
            <button type="button" class="secondary" wire:click="detect" title="Recalcule les dépenses récurrentes et les alertes de tous vos comptes">Relancer les détections</button>
        </div>
        {{-- Buttons that switch the list, each saying whether it is the one shown: not links, the page stays the same. --}}
        <div class="tabs" role="group" aria-label="Afficher">
            @foreach (Recurrences::VIEWS as $value => $name)
                <button type="button" wire:click="$set('view', '{{ $value }}')" aria-pressed="{{ $this->view === $value ? 'true' : 'false' }}">{{ $name }} <span class="count">{{ $counts[$value] }}</span></button>
            @endforeach
        </div>
        <div class="tiles pair">
            <div class="tile">
                <p class="label">Abonnements, équivalent mensuel</p>
                <p class="value">{{ Money::format($monthly['subscriptions']) }}</p>
            </div>
            <div class="tile">
                <p class="label">Charges fixes, équivalent mensuel</p>
                <p class="value">{{ Money::format($monthly['fixed']) }}</p>
            </div>
        </div>
        <p class="hint">
            Équivalent mensuel de ce qui est suivi : abonnements {{ Money::format($monthly['subscriptions']) }}, charges fixes {{ Money::format($monthly['fixed']) }}.
            Un équivalent est une estimation tirée du dernier montant payé et de la fréquence : ni un paiement, ni une prévision.
        </p>

        @if ($listed->isEmpty())
            <p class="hint">Rien à afficher ici. Une dépense récurrente se confirme ci-dessus quand elle est détectée, ou se crée depuis une opération du registre (« Suivre »).</p>
        @else
            <x-table class="plain compact" label="Charges et abonnements suivis">
                <thead>
                    <tr>
                        <th>Nom, nature et fréquence</th><th>Catégorie et compte</th>
                        <th class="amount">Dernier montant payé</th><th class="amount">Payé sur douze mois</th><th class="amount">Équivalent estimé</th><th>État</th><th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($listed as $row)
                        @php($recurrence = $row['recurrence'])
                        @php($isOpen = $open && $open['recurrence']->id === $recurrence->id)
                        <tr wire:key="recurrence-{{ $recurrence->id }}" @class(['open' => $isOpen])>
                            <td class="lead">
                                {{ $recurrence->name }}
                                <br><span class="hint">{{ collect([$recurrence->fixed_charge ? 'charge fixe' : null, $recurrence->subscription ? 'abonnement' : null])->filter()->implode(' · ') ?: 'simple récurrence' }}{{ $row['steady'] ? '' : ' · montant variable' }} · {{ $recurrence->frequency->label() }}</span>
                            </td>
                            <td class="wider">{{ $row['category']?->path() ?? 'sans catégorie' }}<br><span class="hint">{{ $recurrence->account->name }}</span></td>
                            <td class="amount">{{ $row['last'] === null ? '—' : Money::format($row['last']) }}<br><span class="hint">{{ $row['last_on'] === null ? 'aucun paiement' : \Carbon\CarbonImmutable::parse($row['last_on'])->format('d/m/Y') }}</span></td>
                            <td class="amount">{{ Money::format($row['paid']) }}</td>
                            <td class="amount key">{{ $row['monthly'] === null ? '—' : Money::format($row['monthly']).' par mois' }}@if ($row['yearly'] !== null)<br><span class="hint">soit {{ Money::format($row['yearly']) }} par an</span>@endif</td>
                            <td>
                                @switch($row['standing'])
                                    @case('active') <span class="badge success">actif</span> @break
                                    @case('uncertain') <span class="badge warning" title="Aucun paiement depuis plus longtemps que sa fréquence ne le laisse attendre : rien ne dit pour autant qu'il est résilié">incertain</span> @break
                                    @default <span class="badge">terminé</span>
                                @endswitch
                                @if ($recurrence->state->value === 'rejected') <span class="hint">· refusée</span> @endif
                            </td>
                            <td class="actions">
                                <button type="button" class="link" wire:click="$set('openId', '{{ $isOpen ? '' : $recurrence->id }}')" aria-expanded="{{ $isOpen ? 'true' : 'false' }}">{{ $isOpen ? 'Fermer' : 'Paiements' }}</button>
                                <button type="button" class="link" wire:click="startEditing('{{ $recurrence->id }}')">Corriger</button>
                                {{-- Stopping or resuming the follow-up is rare: behind « Autres actions » (REC-007). --}}
                                @php($menu = 'actions-recurrence-'.$recurrence->id)
                                <x-actions-menu :id="$menu" :name="$recurrence->name">
                                    @if ($recurrence->state->value === 'confirmed')
                                        <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="stop('{{ $recurrence->id }}')" wire:confirm="Arrêter le suivi de « {{ $recurrence->name }} » ? Son historique est conservé."><x-icon name="x" />Arrêter le suivi</button>
                                    @else
                                        <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="resume('{{ $recurrence->id }}')"><x-icon name="repeat" />Reprendre le suivi</button>
                                    @endif
                                </x-actions-menu>
                            </td>
                        </tr>
                        @if ($editingId === $recurrence->id)
                            <tr wire:key="edit-{{ $recurrence->id }}" class="open">
                                <td colspan="7">
                                    <form wire:submit="amend" class="card">
                                        <h3>Corriger « {{ $recurrence->name }} »</h3>
                                        @include('livewire.partials.recurrence-form')
                                        <div class="actions">
                                            <button type="submit">Enregistrer</button>
                                            <button type="button" class="secondary" wire:click="$set('editingId', null)">Annuler</button>
                                            <button type="button" class="link danger" wire:click="reject('{{ $recurrence->id }}')" wire:confirm="Ce n'est pas une dépense récurrente ? Elle ne sera plus suivie ni proposée.">Ce n'est pas une dépense récurrente</button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        @endif
                        @if ($isOpen)
                            <tr wire:key="detail-{{ $recurrence->id }}" class="open">
                                <td colspan="7">@include('livewire.partials.recurrence-detail')</td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </section>

    {{-- Open from elsewhere, what is not in the list shown is detailed under it. --}}
    @if ($open && ! $listed->contains(fn (array $row) => $row['recurrence']->id === $open['recurrence']->id))
        @include('livewire.partials.recurrence-detail')
    @endif
</div>
