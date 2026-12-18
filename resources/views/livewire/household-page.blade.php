@use('App\Finance\Money')
@use('App\Households\Split')
@use('App\Livewire\Dashboard')

@php
    $date = fn ($day): string => $day->format('d/m/Y');
    // Expenses are negative in the register: they are shown as what was spent, refunds deducted.
    $spent = fn (int $cents): string => Money::format(-$cents);
@endphp

<div>
    <div class="with-info">
        <h1>Foyer</h1>
        @if ($household !== null)
            <x-info label="Foyer">
                Les dépenses des comptes joints du foyer se répartissent entre ses membres selon une clé datée : la clé en vigueur à la date de chaque opération.
                Aucune opération n'est créée, aucun solde ne change, et personne ne doit rien à personne du fait de ce calcul.
                Les parts sont recalculées à chaque lecture ; les analyses bancaires — solde des flux, liquidités disponibles, reste à vivre — n'en tiennent aucun compte.
            </x-info>
        @endif
    </div>

    <x-result :message="$notice" />

    @if ($household === null)
        <p class="card">Vous n'appartenez à aucun foyer : il n'y a ni membres, ni dépenses communes à répartir.</p>
    @else
        <p class="hint">Une répartition n'est ni un virement ni une dette.</p>

        <section class="card">
            <h2>{{ $household->name }}</h2>
            <p>Membres : {{ $members->pluck('name')->implode(', ') }}.</p>

            <h3>Clé en vigueur aujourd'hui</h3>
            @if ($inForce === null)
                <p><strong>Aucune clé : les dépenses communes ne sont pas réparties.</strong></p>
            @elseif ($inForce->isClosing())
                <p>
                    <strong>Aucune clé : les dépenses communes ne sont pas réparties.</strong>
                    La clé précédente est close depuis le {{ $date($inForce->starts_on) }} ({{ Str::lower($inForce->reason->label()) }}) :
                    les dépenses communes datées de ce jour ou après restent non réparties tant qu'un membre n'a pas défini une nouvelle clé.
                </p>
            @else
                <p>
                    Depuis le {{ $date($inForce->starts_on) }} :
                    {{ $inForce->shares->map(fn ($share) => ($share->member?->name ?? 'Ancien membre').' '.Split::percent($share->share))->implode(', ') }}.
                    <span class="hint">Décidée par {{ $inForce->author?->name ?? '—' }} le {{ $date($inForce->created_at) }}.</span>
                </p>
            @endif

            @if (! $defining)
                <p><button type="button" wire:click="startDefining">Définir une clé de répartition</button></p>
            @else
                <form wire:submit="propose">
                    <h3>Définir une clé de répartition</h3>
                    <div class="row">
                        <div>
                            <label for="key-starts-on">Date d'effet</label>
                            <input id="key-starts-on" type="date" wire:model.live="key.starts_on" max="{{ $today->toDateString() }}" required>
                        </div>
                        @foreach ($members as $member)
                            <div wire:key="key-share-{{ $member->id }}">
                                <label for="key-share-{{ $member->id }}">Part de {{ $member->name }} (%)</label>
                                <input id="key-share-{{ $member->id }}" type="text" inputmode="decimal" wire:model.live.debounce.400ms="key.shares.m{{ $member->id }}" placeholder="33,34" required>
                            </div>
                        @endforeach
                    </div>
                    <p @class(['hint' => $typedTotal === Split::WHOLE, 'error' => $typedTotal !== Split::WHOLE])>
                        @if ($typedTotal === null)
                            Total : indiquez pour chaque membre un pourcentage de 0 à 100, avec deux décimales au plus.
                        @else
                            Total : {{ Split::percent($typedTotal) }}{{ $typedTotal === Split::WHOLE ? '.' : ' — les parts doivent totaliser exactement 100 %.' }}
                        @endif
                    </p>
                    <p class="hint">
                        Les parts proposées sont égales : rien n'est appliqué tant que vous n'avez pas enregistré. Un membre peut avoir 0 %.
                        La clé s'applique aux dépenses communes datées de sa date d'effet jusqu'à la veille de la clé suivante ; la date d'effet est aujourd'hui au plus tard.
                        Définir une clé à une date d'effet qui en a déjà une la remplace : l'ancienne reste consultable dans l'historique.
                    </p>
                    @foreach (['key', 'key.starts_on', 'key.shares'] as $field)
                        @error($field) <p class="error" role="alert">{{ $message }}</p> @enderror
                    @endforeach

                    @if ($told === null)
                        <button type="submit">Enregistrer la clé</button>
                        <button type="button" class="secondary" wire:click="cancel">Annuler</button>
                    @else
                        <div class="notice" role="status">
                            <p>
                                <strong>Cette clé modifie la répartition d'opérations existantes : rien n'est encore enregistré.</strong>
                                Elle s'appliquerait à {{ $told['lines'] }} dépense(s) commune(s) datée(s)
                                {{ $told['until'] === null ? 'à partir du '.$date($told['from']) : 'du '.$date($told['from']).' au '.$date($told['until']) }},
                                pour {{ $spent($told['cents']) }} au total{{ $told['unassigned']['lines'] > 0 ? ', dont '.$told['unassigned']['lines'].' non répartie(s) aujourd\'hui ('.$spent($told['unassigned']['cents']).')' : '' }}.
                                Les opérations dont la répartition a été corrigée à la main ne changent pas.
                            </p>
                            <x-table class="plain" label="Part de chaque membre avec cette clé">
                                <thead>
                                    <tr><th>Membre</th><th class="amount">Part actuelle</th><th class="amount">Part avec cette clé</th><th class="amount">Écart</th></tr>
                                </thead>
                                <tbody>
                                    @foreach ($told['members'] as $member)
                                        <tr wire:key="told-{{ $member['id'] }}">
                                            <td>{{ $member['name'] }}@if (! $member['current']) <span class="hint">(ancien membre)</span>@endif</td>
                                            <td class="amount">{{ $spent($member['before']) }}</td>
                                            <td class="amount">{{ $spent($member['after']) }}</td>
                                            <td class="amount">{{ ($member['before'] - $member['after'] > 0 ? '+' : '').$spent($member['after'] - $member['before']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </x-table>
                            @if (collect($told['members'])->contains('current', false))
                                <p>Une clé liste les membres actuels du foyer : sur ces opérations, la part qu'avaient les anciens membres serait répartie entre les membres actuels.</p>
                            @endif
                            <button type="button" wire:click="confirm('{{ $told['token'] }}')">Confirmer et enregistrer la clé</button>
                            <button type="button" class="secondary" wire:click="cancel">Annuler</button>
                        </div>
                    @endif
                </form>
            @endif
        </section>

        <section class="card">
            <div class="dash-head">
                <h2>Dépenses communes sur une période</h2>
                <details class="dash-choose" wire:ignore.self @if ($span === null || $this->period !== 'this-month') open @endif>
                    <summary>Période</summary>
                    <div class="row">
                        <div>
                            <label for="household-period">Période</label>
                            <select id="household-period" wire:model.live="period">
                                @foreach (Dashboard::PERIODS as $value => $name)
                                    <option value="{{ $value }}">{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if ($this->period === 'custom')
                            <div>
                                <label for="household-from">Du</label>
                                <input id="household-from" type="date" wire:model.live="from">
                            </div>
                            <div>
                                <label for="household-to">Au</label>
                                <input id="household-to" type="date" wire:model.live="to">
                            </div>
                        @endif
                    </div>
                </details>
            </div>
            @error('period') <p class="error" role="alert">{{ $message }}</p> @enderror

            @if ($span === null || $reading === null)
                <p>Choisissez le premier et le dernier jour de la période.</p>
            @else
                @php($days = ['du' => $span->from->toDateString(), 'au' => $span->to->toDateString()])
                <h3>{{ Str::ucfirst($span->label()) }}</h3>
                <div class="tiles five">
                    <div class="tile">
                        <p class="label">Mes dépenses privées</p>
                        <p class="value">{{ $spent($reading['private']) }}</p>
                        <p class="hint">Dépenses de vos comptes privés, remboursements déduits. Vous seul lisez ce chiffre : aucun autre membre ne le voit.</p>
                    </div>
                    <div class="tile">
                        <p class="label">Dépenses communes entières</p>
                        <p class="value">{{ $spent($reading['common']) }}</p>
                        <p class="hint">Dépenses des comptes joints du foyer, remboursements déduits, avant toute répartition.</p>
                    </div>
                    <div class="tile">
                        <p class="label">Ma quote-part des dépenses communes</p>
                        <p class="value">{{ $spent($reading['own']) }}</p>
                        <p class="hint">Votre part des dépenses communes réparties, opération par opération, selon la clé de sa date ou sa répartition corrigée.</p>
                    </div>
                    <div class="tile">
                        <p class="label">Total individuel des dépenses réparties</p>
                        <p class="value">{{ $spent($reading['total']) }}</p>
                        <p class="hint">
                            Mes dépenses privées + ma quote-part des dépenses communes : {{ $spent($reading['private']) }} + {{ $spent($reading['own']) }}.
                            Ce n'est ni le solde des flux, ni les liquidités disponibles, ni le reste à vivre.
                        </p>
                    </div>
                    <div @class(['tile', 'warn' => $reading['unassigned']['lines'] > 0])>
                        <p class="label">Dépenses communes non réparties</p>
                        <p class="value">{{ $spent($reading['unassigned']['cents']) }}</p>
                        <p class="hint">
                            @if ($reading['unassigned']['lines'] > 0)
                                <a href="{{ route('transactions', ['repartition' => 'none'] + $days) }}">{{ $reading['unassigned']['lines'] }} opération(s) non répartie(s)</a> :
                                aucune clé ne les couvre. Elles ne sont dans la part de personne — et ne sont pas comptées pour une part de zéro.
                            @else
                                Toutes les dépenses communes de la période sont réparties.
                            @endif
                        </p>
                    </div>
                </div>

                <h3>Part de chaque membre</h3>
                <x-table class="plain compact" label="Part de chaque membre">
                    <thead>
                        <tr><th>Membre</th><th class="amount">Part des dépenses communes réparties</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($reading['members'] as $member)
                            <tr wire:key="part-{{ $member['id'] }}">
                                <td>{{ $member['name'] }}@if (! $member['current']) <span class="hint">(ancien membre)</span>@endif</td>
                                <td class="amount">{{ $spent($member['cents']) }}</td>
                            </tr>
                        @endforeach
                        <tr>
                            <td>Non réparties</td>
                            <td class="amount">{{ $spent($reading['unassigned']['cents']) }}</td>
                        </tr>
                        <tr>
                            <th>Dépenses communes entières</th>
                            <th class="amount">{{ $spent($reading['common']) }}</th>
                        </tr>
                    </tbody>
                </x-table>
                <p class="hint">Les parts de tous les membres, anciens membres compris, et les dépenses non réparties totalisent les dépenses communes entières.</p>

                <h3>Opérations dont la répartition est corrigée</h3>
                @if ($reading['corrected'] === [])
                    <p class="hint">Aucune dépense commune de la période n'a de répartition corrigée à la main.</p>
                @else
                    <x-table class="plain compact" label="Opérations dont la répartition est corrigée">
                        <thead>
                            <tr><th>Date</th><th>Libellé</th><th>Compte</th><th class="amount">Montant</th><th>Répartition</th><th>Corrigée par</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($reading['corrected'] as $byHand)
                                <tr wire:key="by-hand-{{ $byHand['line']->id }}">
                                    <td>{{ $date($byHand['line']->booked_on) }}</td>
                                    <td>{{ $byHand['line']->label }}</td>
                                    <td>{{ $byHand['line']->account->name }}</td>
                                    <td class="amount">{{ Money::format($byHand['line']->amount_cents) }}</td>
                                    <td>{{ $byHand['correction']->shares->map(fn ($share) => ($share->member?->name ?? 'Ancien membre').' '.Split::percent($share->share))->implode(', ') }}</td>
                                    <td>{{ $byHand['correction']->author?->name ?? '—' }} le {{ $date($byHand['correction']->created_at) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-table>
                    <p class="hint"><a href="{{ route('transactions', ['repartition' => 'corrected'] + $days) }}">Voir ces opérations dans le registre</a>, où une répartition se corrige ou revient à la clé.</p>
                @endif
            @endif
        </section>

        <section class="card">
            <h2>Historique des clés</h2>
            @if ($history === [])
                <p class="hint">Aucune clé n'a encore été définie pour ce foyer.</p>
            @else
                <x-table class="plain compact" label="Historique des clés">
                    <thead>
                        <tr><th>Date d'effet</th><th>Répartition</th><th>Décidée par</th><th>Décidée le</th><th>État</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($history as $entry)
                            @php($past = $entry['key'])
                            <tr wire:key="key-{{ $past->id }}">
                                <td>{{ $date($past->starts_on) }}</td>
                                <td>
                                    @if ($past->isClosing())
                                        Clé close — {{ Str::lower($past->reason->label()) }} : dépenses non réparties à partir de ce jour
                                    @else
                                        {{ $past->shares->map(fn ($share) => ($share->member?->name ?? 'Ancien membre').' '.Split::percent($share->share))->implode(', ') }}
                                    @endif
                                </td>
                                <td>{{ $past->author?->name ?? '—' }}</td>
                                <td>{{ $date($past->created_at) }}</td>
                                <td>
                                    @if ($past->replaced_at !== null)
                                        Remplacée le {{ $date($past->replaced_at) }}{{ $past->replacer === null ? ' (changement de composition du foyer)' : ' par '.$past->replacer->name }}
                                    @elseif ($entry['in_force'])
                                        {{ $past->isClosing() ? 'Aucune clé en vigueur depuis ce jour' : 'En vigueur' }}
                                    @else
                                        Appliquée jusqu'au {{ $entry['until'] === null ? '—' : $date($entry['until']) }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
                <p class="hint">Une clé n'est jamais modifiée ni effacée : elle est remplacée, et reste consultable ici avec ses membres et ses parts de l'époque.</p>
            @endif
        </section>
    @endif
</div>
