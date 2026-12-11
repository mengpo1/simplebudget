@use('App\Finance\Money')
@use('App\Livewire\Dashboard')

<div>
    @if ($visible->isNotEmpty())
        <section class="card">
            <div class="row">
                <div>
                    <label for="dash-period">Période</label>
                    <select id="dash-period" wire:model.live="period">
                        @foreach (Dashboard::PERIODS as $value => $name)
                            <option value="{{ $value }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($this->period === 'custom')
                    <div>
                        <label for="dash-from">Du</label>
                        <input id="dash-from" type="date" wire:model.live="from">
                    </div>
                    <div>
                        <label for="dash-to">Au</label>
                        <input id="dash-to" type="date" wire:model.live="to">
                    </div>
                @endif
            </div>
            @error('period') <p class="error" role="alert">{{ $message }}</p> @enderror
            @include('livewire.partials.perimeter', ['unlisted' => $visible->count() - $listed->count()])
        </section>

        @if ($span === null)
            <p class="card">Choisissez le premier et le dernier jour de la période.</p>
        @else
            <h2>{{ Str::ucfirst($span->label()) }}</h2>

            @if ($gaps !== [])
                <div class="notice" role="status">
                    <strong>Période incomplète.</strong> Les montants ci-dessous ne couvrent que les données connues :
                    <ul>
                        @foreach ($gaps as $gap)
                            <li>{{ $gap }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="tiles">
                <div class="tile">
                    <p class="label">Revenus encaissés</p>
                    <p class="value">{{ Money::format($totals['income']) }}</p>
                    <p class="hint"><a href="{{ route('transactions', $filters + ['type' => 'income']) }}">Voir les opérations</a></p>
                </div>
                <div class="tile">
                    <p class="label">Dépenses effectuées</p>
                    <p class="value">{{ Money::format(-$totals['expense']) }}</p>
                    <p class="hint">Remboursements déduits. <a href="{{ route('transactions', $filters + ['type' => 'expense']) }}">Voir les opérations</a></p>
                </div>
                <div class="tile">
                    <p class="label">Entrées de fonds</p>
                    <p class="value">{{ Money::format($totals['funds_in']) }}</p>
                    <p class="hint">Virements reçus d'ailleurs : ni revenu, ni dépense. <a href="{{ route('transactions', $filters + ['type' => 'funds_in']) }}">Voir</a></p>
                </div>
                <div class="tile">
                    <p class="label">Sorties de fonds</p>
                    <p class="value">{{ Money::format(-$totals['funds_out']) }}</p>
                    <p class="hint">Virements partis ailleurs. <a href="{{ route('transactions', $filters + ['type' => 'funds_out']) }}">Voir</a></p>
                </div>
                <div class="tile">
                    <p class="label">Ajustements</p>
                    <p class="value">{{ Money::format($totals['adjustments']) }}</p>
                    <p class="hint">Écarts de rapprochement, comptés à part. <a href="{{ route('transactions', $filters + ['type' => 'adjustment']) }}">Voir</a></p>
                </div>
            </div>

            <h2>Trois indicateurs, trois questions</h2>
            <div class="tiles wide">
                <div class="tile">
                    <p class="label">Solde des flux</p>
                    <p class="value">{{ Money::format($totals['flow_balance']) }}</p>
                    <p class="hint">Ce qui est entré moins ce qui est sorti sur la période : revenus − dépenses + entrées − sorties de fonds. Ce n'est ni un solde de compte, ni un reste à dépenser.</p>
                </div>
                <div class="tile">
                    <p class="label">Liquidités disponibles au {{ $cashOn->format('d/m/Y') }}</p>
                    @if ($cash['accounts'] === [])
                        <p class="value unknown">aucun compte</p>
                        <p class="hint">Aucun compte de ce périmètre n'est retenu comme disponible : ce choix se fait compte par compte, dans <a href="{{ route('accounts') }}">Comptes</a>.</p>
                    @else
                        @if ($cash['unknown'] === count($cash['accounts']))
                            <p class="value unknown">inconnu</p>
                        @else
                            <p class="value">{{ Money::format($cash['total']) }}@if ($cash['unknown'] > 0) <span class="hint">partiel</span>@endif</p>
                        @endif
                        @php([$archived, $named] = collect($cash['accounts'])->partition(fn (array $entry) => $entry['account']->isArchived()))
                        <p class="hint">
                            Solde des comptes retenus comme disponibles, épargne à part :
                            {{ $named->map(fn (array $entry) => $entry['account']->name.' ('.($entry['balance'] === null ? 'solde inconnu' : Money::format($entry['balance'])).')')
                                ->when($archived->isNotEmpty(), fn ($names) => $names->push($archived->count().' compte(s) archivé(s)'))->implode(', ') }}.
                            @if ($cash['unknown'] > 0) Un solde inconnu n'est pas compté pour zéro : le total est partiel. @endif
                        </p>
                    @endif
                </div>
                <div class="tile">
                    <p class="label">Reste à vivre après charges fixes</p>
                    @if ($totals['left_after_fixed_charges'] === null)
                        <p class="value unknown">incomplet</p>
                        <p class="hint">
                            Aucune charge fixe payée sur la période n'est confirmée ni marquée : le reste à vivre ne peut pas être calculé.
                            <a href="{{ route('recurrences') }}">Confirmer des charges fixes</a> ou <a href="{{ route('transactions', $filters + ['type' => 'expense']) }}">en marquer dans les opérations</a>.
                        </p>
                    @else
                        <p class="value">{{ Money::format($totals['left_after_fixed_charges']) }}</p>
                        <p class="hint">
                            Revenus encaissés − <a href="{{ route('transactions', $filters + ['fixe' => '1']) }}">{{ $totals['fixed_count'] }} charge(s) fixe(s) payée(s)</a> ({{ Money::format(-$totals['fixed_charges']) }}).
                            Seules les charges confirmées ou marquées comptent : s'il en manque, ce reste est surestimé.
                        </p>
                    @endif
                    @if ($pending > 0)
                        <p class="hint"><a href="{{ route('recurrences') }}">{{ $pending }} dépense(s) récurrente(s) détectée(s)</a> attendent votre décision : elles ne comptent pas tant qu'elles ne sont pas confirmées.</p>
                    @endif
                </div>
            </div>

            <div class="tiles wide">
                <div class="tile">
                    <p class="label">Abonnements payés sur la période</p>
                    <p class="value">{{ Money::format(-$totals['subscriptions']) }}</p>
                    <p class="hint">
                        {{ $totals['subscription_count'] }} paiement(s).
                        <a href="{{ route('recurrences', ['vue' => 'subscriptions']) }}">Abonnements suivis</a> : {{ Money::format($subscriptionsMonthly) }} par mois en équivalent — une estimation, pas un paiement.
                    </p>
                </div>
                <div class="tile">
                    <p class="label">Dépenses exceptionnelles</p>
                    <p class="value">{{ Money::format(-$totals['exceptional']) }}</p>
                    <p class="hint">
                        @if ($totals['exceptional_count'] > 0)
                            <a href="{{ route('transactions', $filters + ['exceptionnelle' => '1']) }}">{{ $totals['exceptional_count'] }} opération(s)</a>, comptées dans les dépenses effectuées et montrées à part.
                        @else
                            Aucune dépense de la période n'est marquée exceptionnelle.
                        @endif
                    </p>
                </div>
                <div class="tile">
                    <p class="label">Alertes à traiter</p>
                    <p class="value">{{ $alerts }}</p>
                    <p class="hint">
                        @if ($alerts > 0)
                            <a href="{{ route('alerts') }}">Voir les alertes</a> : des propositions à vérifier, jamais des certitudes.
                        @else
                            Rien à vérifier pour l'instant.
                        @endif
                    </p>
                </div>
                <div class="tile">
                    <p class="label">Reste à charge santé</p>
                    <p class="value">{{ Money::format($healthRemaining) }}</p>
                    <p class="hint">
                        Dépenses de santé payées sur la période, remboursements reçus déduits.
                        <a href="{{ route('health', array_filter(['periode' => 'custom', 'du' => $span->from->toDateString(), 'au' => $span->to->toDateString(), 'comptes' => $this->accounts])) }}">Santé et remboursements</a>
                    </p>
                </div>
                <div class="tile">
                    <p class="label">Capital restant dû</p>
                    @if ($loans['count'] > 0 && $loans['incoherent'] === $loans['count'])
                        <p class="value unknown">inconnu</p>
                    @else
                        <p class="value">{{ Money::format($loans['cents']) }}@if ($loans['incoherent'] > 0) <span class="hint">partiel</span>@endif</p>
                    @endif
                    <p class="hint">
                        Valeur retenue, sur {{ $loans['count'] }} crédit(s) en cours de ces comptes{{ $loans['count'] === 0 ? '.' : ' :' }}
                        @if ($loans['count'] > 0)
                            {{ $loans['origins']['observed'] }} constatée(s), {{ $loans['origins']['updated'] }} actualisée(s) depuis un constat,
                            {{ $loans['origins']['payments'] }} d'après les paiements.
                        @endif
                        @if ($loans['estimated'] > 0) Estimation pour {{ $loans['estimated'] }} d'entre eux : une ventilation calculée ou une échéance réputée payée entre dans le calcul. @endif
                        @if ($loans['incomplete'] > 0) Historique de paiements incomplet pour {{ $loans['incomplete'] }} d'entre eux : la dette est peut-être surestimée. @endif
                        @if ($loans['incoherent'] > 0) Incohérence pour {{ $loans['incoherent'] }} d'entre eux : aucune valeur n'est retenue pour eux, et le total est incomplet. @endif
                        <a href="{{ route('loans') }}">Crédits</a>
                    </p>
                </div>
                <div class="tile">
                    <p class="label">Patrimoine net au {{ $wealth['day']->format('d/m/Y') }}</p>
                    <p class="value">@include('livewire.partials.wealth-figure', ['state' => $wealth, 'what' => 'net'])</p>
                    <p class="hint">
                        Ce qui est possédé moins ce qui est dû aujourd'hui, sur tout ce que vous voyez — quels que soient la période et les comptes cochés.
                        @if (! $wealth['complete']) Incomplet : {{ count($wealth['missing']) }} élément(s) sans valeur connue, qui ne sont pas comptés pour zéro. @endif
                        @include('livewire.partials.wealth-uncomputed', ['state' => $wealth])
                        <a href="{{ route('wealth') }}">Patrimoine</a>
                    </p>
                </div>
                @if ($household !== null)
                    @php($days = ['du' => $span->from->toDateString(), 'au' => $span->to->toDateString()])
                    <div class="tile">
                        <p class="label">Ma quote-part des dépenses communes</p>
                        <p class="value">{{ Money::format(-$household['own']) }}</p>
                        <p class="hint">
                            Votre part des dépenses des comptes joints du foyer sur la période, quels que soient les comptes cochés : une répartition, ni un virement ni une dette.
                            @if ($household['unassigned']['lines'] > 0)
                                <a href="{{ route('transactions', ['repartition' => 'none'] + $days) }}">{{ $household['unassigned']['lines'] }} dépense(s) commune(s) non répartie(s)</a>
                                ({{ Money::format(-$household['unassigned']['cents']) }}) : elles ne sont dans la part de personne.
                            @endif
                            <a href="{{ route('household', ['periode' => 'custom'] + $days) }}">Foyer</a>
                        </p>
                    </div>
                @endif
            </div>

            <section class="card">
                <h2>Où va l'argent</h2>
                @if ($expenses === [])
                    <p class="hint">Aucune dépense sur cette période.</p>
                @else
                    @include('livewire.partials.ranked-bars', [
                        'heading' => 'Dépenses par catégorie',
                        'label' => 'Où va l’argent : dépenses par catégorie',
                        'rows' => array_map(fn (array $row) => [
                            'name' => $row['category']?->name ?? 'Non catégorisé',
                            'amount' => -$row['total'],
                            'href' => route('transactions', $filters + ['type' => 'expense', 'categorie' => $row['category']?->id ?? 'none']),
                        ], $expenses),
                    ])
                @endif
                @if ($totals['uncategorised'] > 0)
                    <p><a href="{{ route('transactions', $filters + ['categorie' => 'none']) }}">{{ $totals['uncategorised'] }} opération(s) sans catégorie</a> sur la période : les classer rend ces chiffres plus parlants.</p>
                @endif
                <p class="hint"><a href="{{ route('analyses', array_filter(['comptes' => $this->accounts])) }}">Sous-catégories, comparaisons et évolution mensuelle dans les analyses</a></p>
            </section>
        @endif
    @endif
</div>
