@use('App\Finance\Analysis')
@use('App\Finance\Money')
@use('App\Livewire\Dashboard')

{{-- The home page (DESIGN.md §3): the period, the five priority indicators, what waits, twelve months of expenses,
     the categories, the accounts and what is followed. Each definition sits behind a « ? » that opens by HTML alone;
     the mentions R-20 asks for stay visible under each figure. --}}
<div>
    @if ($visible->isNotEmpty())
        <div class="dash-head">
            @if ($months !== null && $months['previous'] !== null)
                <a class="icon-btn" href="{{ route('home', array_filter(['periode' => $months['previous'], 'comptes' => $this->accounts])) }}" aria-label="Mois précédent"><x-icon name="chevron-left" /></a>
            @endif
            <h2>{{ $span === null ? 'Période personnalisée' : Str::ucfirst($span->label()) }}</h2>
            @if ($months !== null && $months['next'] !== null)
                <a class="icon-btn" href="{{ route('home', array_filter(['periode' => $months['next'], 'comptes' => $this->accounts])) }}" aria-label="Mois suivant"><x-icon name="chevron-right" /></a>
            @endif
            <details class="dash-choose" wire:ignore.self @if ($span === null || $chosen !== null) open @endif>
                <summary>Période et comptes</summary>
                <div class="row">
                    <div>
                        <label for="dash-period">Période</label>
                        <select id="dash-period" wire:model.live="period">
                            @foreach (Dashboard::PERIODS as $value => $name)
                                <option value="{{ $value }}">{{ $name }}</option>
                            @endforeach
                            @if (! array_key_exists($this->period, Dashboard::PERIODS) && $span !== null)
                                <option value="{{ $this->period }}">{{ Str::ucfirst($span->label()) }}</option>
                            @endif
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
                @include('livewire.partials.perimeter', ['unlisted' => $visible->count() - $listed->count()])
            </details>
        </div>
        @error('period') <p class="error" role="alert">{{ $message }}</p> @enderror

        @if ($span === null)
            <p class="card">Choisissez le premier et le dernier jour de la période.</p>
        @else
            @if (count($gaps) === 1)
                {{-- One reason, on one line: most often the month in progress. --}}
                <p class="notice dash-gaps" role="status"><strong>Période incomplète.</strong> Les montants ci-dessous ne couvrent que les données connues : {{ $gaps[0] }}</p>
            @elseif ($gaps !== [])
                <div class="notice dash-gaps" role="status">
                    <strong>Période incomplète.</strong> Les montants ci-dessous ne couvrent que les données connues :
                    <ul>
                        @foreach ($gaps as $gap)
                            <li>{{ $gap }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @php
                // A definition behind a « ? »: a summary that opens by HTML alone, named for those who do not see it.
                $help = fn (string $name, string $text): string => '<details class="help"><summary aria-label="Définition : '.e($name).'">?</summary><p>'.e($text).'</p></details>';
                // What a month that is over says beside another one (R-21), as the analyses do: the signed gap in euros, the
                // variation when the other one is not zero — never a made-up percentage, nor a gap too large to be exact —, the other month and its amount.
                $versus = fn (array $other, string $what): string => e($other[$what.'Gap'] === null ? '—' : ($other[$what.'Gap'] > 0 ? '+' : '').Money::format($other[$what.'Gap']))
                    .($other[$what.'Change'] === null ? '' : ' ('.e(Analysis::percent($other[$what.'Change'])).')').' par rapport à '.e($other['period']->from->locale('fr')->translatedFormat('M Y')).' ('.e(Money::format($other[$what])).')'.($other['incomplete'] ? ' — période incomplète' : '');
            @endphp

            <div class="tiles five">
                <div class="tile">
                    <div class="label">Revenus encaissés {!! $help('Revenus encaissés', 'Les sommes reçues, classées en revenus, sur les comptes et la période choisis. Un remboursement n\'en est pas un : il diminue les dépenses. Un virement entre vos comptes n\'en est pas un non plus.') !!}</div>
                    <p class="value">{{ Money::format($totals['income']) }}</p>
                    @foreach ($compared as $other)
                        <p class="hint">{!! $versus($other, 'income') !!}</p>
                    @endforeach
                    <p class="hint"><a href="{{ route('transactions', $filters + ['type' => 'income']) }}">Voir les opérations</a></p>
                </div>
                <div class="tile">
                    <div class="label">Dépenses effectuées {!! $help('Dépenses effectuées', 'Les sommes payées, classées en dépenses, sur les comptes et la période choisis, remboursements déduits. Un virement vers un autre de vos comptes n\'en est pas une.') !!}</div>
                    <p class="value">{{ Money::format(-$totals['expense']) }}</p>
                    @foreach ($compared as $other)
                        <p class="hint">{!! $versus($other, 'expense') !!}</p>
                    @endforeach
                    <p class="hint">Remboursements déduits. <a href="{{ route('transactions', $filters + ['type' => 'expense']) }}">Voir les opérations</a></p>
                </div>
                <div class="tile">
                    <div class="label">Solde des flux {!! $help('Solde des flux', 'Ce qui est entré moins ce qui est sorti sur la période : revenus − dépenses + entrées − sorties de fonds. Ce n\'est ni un solde de compte, ni un reste à dépenser. Les virements entre les comptes choisis n\'y sont pas ; les ajustements non plus.') !!}</div>
                    <p class="value">{{ Money::format($totals['flow_balance']) }}</p>
                    <p class="hint">
                        <a href="{{ route('transactions', $filters + ['type' => 'funds_in']) }}">Entrées de fonds</a> {{ Money::format($totals['funds_in']) }} ·
                        <a href="{{ route('transactions', $filters + ['type' => 'funds_out']) }}">Sorties de fonds</a> {{ Money::format(-$totals['funds_out']) }}
                    </p>
                    <p class="hint"><a href="{{ route('transactions', $filters + ['type' => 'adjustment']) }}">Ajustements</a>, comptés à part : {{ Money::format($totals['adjustments']) }}</p>
                </div>
                <div class="tile">
                    <div class="label">Reste à vivre après charges fixes {!! $help('Reste à vivre après charges fixes', 'Revenus encaissés moins les charges fixes payées sur la période. Seules les charges confirmées ou marquées comptent, chacune le mois où elle est payée : un paiement annuel n\'est pas réparti sur douze mois.') !!}</div>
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
                        <p class="hint"><a href="{{ route('recurrences') }}">{{ $pending }} dépense(s) récurrente(s) détectée(s)</a>{{ $chosen !== null ? ' sur les comptes cochés' : '' }} attendent votre décision : elles ne comptent pas tant qu'elles ne sont pas confirmées.</p>
                    @endif
                </div>
                <div class="tile">
                    <div class="label">Liquidités disponibles au {{ $cashOn->format('d/m/Y') }} {!! $help('Liquidités disponibles', 'La somme des soldes, à cette date, des comptes retenus comme disponibles — un choix fait compte par compte, par défaut les comptes courants et non l\'épargne. Un solde inconnu n\'est pas compté pour zéro.') !!}</div>
                    @if ($cash['accounts'] === [])
                        <p class="value unknown">aucun compte</p>
                        <p class="hint">Aucun compte de ce périmètre n'est retenu comme disponible : ce choix se fait compte par compte, dans <a href="{{ route('accounts') }}">Gestion des comptes</a>.</p>
                    @else
                        @if ($cash['unknown'] === count($cash['accounts']))
                            <p class="value unknown">inconnu</p>
                        @else
                            <p class="value">{{ Money::format($cash['total']) }}@if ($cash['unknown'] > 0) <span class="hint">partiel</span>@endif</p>
                        @endif
                        @php
                            [$archived, $named] = collect($cash['accounts'])->partition(fn (array $entry) => $entry['account']->isArchived());
                        @endphp
                        <p class="hint">
                            Solde des comptes retenus comme disponibles, épargne à part :
                            {{ $named->map(fn (array $entry) => $entry['account']->name.' ('.($entry['balance'] === null ? 'solde inconnu' : Money::format($entry['balance'])).')')
                                ->when($archived->isNotEmpty(), fn ($names) => $names->push($archived->count().' compte(s) archivé(s)'))->implode(', ') }}.
                            @if ($cash['unknown'] > 0) Un solde inconnu n'est pas compté pour zéro : le total est partiel. @endif
                        </p>
                    @endif
                </div>
            </div>
            @if ($compared === [])
                <p class="hint dash-compare">
                    @if ($span->isMonth())
                        Mois en cours : les écarts avec le mois précédent et avec le même mois un an plus tôt s'affichent une fois le mois terminé.
                    @else
                        Écarts avec d'autres périodes :
                    @endif
                    <a href="{{ route('analyses', array_filter(['comptes' => $this->accounts])) }}">comparer dans les analyses</a>.
                </p>
            @endif

            <div class="dash-pair">
                <section class="card">
                    <h2>À traiter</h2>
                    <ul class="todo-list">
                        @foreach ($todo as [$name, $count, $address])
                            <li><a href="{{ $address }}"><span @class(['count', 'hot' => $count > 0])>{{ $count }}</span>{{ $name }}</a></li>
                        @endforeach
                    </ul>
                    <p class="hint">Sur tous les comptes que vous voyez, comme les pages où mènent ces liens{{ $chosen !== null ? ', quels que soient les comptes cochés : ceux-ci ne valent que pour les montants' : '' }}.</p>
                </section>

                <section class="card">
                    <h2>Dépenses sur douze mois</h2>
                    @php
                        $span12 = fn (array $ends): string => Str::ucfirst($ends[0]->from->locale('fr')->translatedFormat('M Y')).' – '.$ends[1]->from->locale('fr')->translatedFormat('M Y');
                        $columns = array_map(fn (array $month) => [
                            'label' => $month['period']->from->locale('fr')->translatedFormat('M'),
                            'year' => $month['period']->from->format('Y'),
                            'amount' => $month['expense'],
                            'soft' => $month['partial'] !== null,
                            'href' => route('transactions', array_filter(['compte' => $filters['compte'] ?? null, 'du' => $month['period']->from->toDateString(), 'au' => $month['period']->to->toDateString(), 'type' => 'expense'])),
                            'title' => Str::ucfirst($month['period']->label()).' : '.($month['expense'] === null ? $month['partial'] : Money::format($month['expense']).($month['partial'] === null ? '' : " ({$month['partial']})")),
                            'earlier' => [
                                'amount' => $month['earlier']['expense'],
                                'soft' => $month['earlier']['partial'] !== null,
                                'title' => Str::ucfirst($month['earlier']['period']->label()).' : '.($month['earlier']['expense'] === null ? $month['earlier']['partial'] : Money::format($month['earlier']['expense']).($month['earlier']['partial'] === null ? '' : " ({$month['earlier']['partial']})")),
                            ],
                        ], $chart['months']);
                    @endphp
                    <p class="legend">
                        <span><span class="swatch"></span>{{ $span12($chart['studied']) }}</span>
                        <span><span class="swatch earlier"></span>Un an plus tôt : {{ $span12($chart['earlier']) }}</span>
                        @if (collect($columns)->contains(fn (array $column) => $column['soft'] || $column['earlier']['soft']))
                            <span><span class="swatch partial"></span>Partiel : mois non terminé, antérieur aux premières données d'un compte, ou sans aucune donnée ; un mois à venir n'est pas dessiné</span>
                        @endif
                    </p>
                    @include('livewire.partials.columns', ['columns' => $columns, 'name' => 'Dépenses effectuées, mois par mois, '.$span12($chart['studied']).', comparées à '.$span12($chart['earlier']).'. Les chiffres sont dans le tableau.'])
                    <details>
                        <summary>Voir les chiffres</summary>
                        <x-table class="plain" label="Dépenses effectuées de chaque mois et du même mois un an plus tôt">
                            <thead>
                                <tr><th>Mois</th><th class="amount">Dépenses effectuées</th><th class="amount">Un an plus tôt</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($chart['months'] as $at => $month)
                                    <tr>
                                        <td>{{ Str::ucfirst($month['period']->label()) }}</td>
                                        @foreach ([$month, $month['earlier']] as $cell)
                                            @php($href = route('transactions', array_filter(['compte' => $filters['compte'] ?? null, 'du' => $cell['period']->from->toDateString(), 'au' => $cell['period']->to->toDateString(), 'type' => 'expense'])))
                                            <td class="amount">
                                                @if ($cell['expense'] === null)
                                                    <span class="unknown">{{ $cell['partial'] }}</span>
                                                @else
                                                    <a href="{{ $href }}">{{ Money::format($cell['expense']) }}</a>@if ($cell['partial']) <span class="hint">({{ $cell['partial'] }})</span>@endif
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </x-table>
                    </details>
                </section>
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

    <h2>Soldes de mes comptes</h2>
    @if ($listed->isEmpty())
        <p class="card">Aucun compte en service. <a href="{{ route('accounts') }}">Créer un compte</a></p>
    @else
        <p><a href="{{ route('transactions') }}">Saisir ou consulter des opérations</a> · <a href="{{ route('accounts') }}">Gérer les comptes</a></p>
        <x-table label="Soldes de mes comptes">
            <thead>
                <tr>
                    <th>Compte</th>
                    <th>Type</th>
                    <th>Partage</th>
                    <th class="amount">Solde aujourd'hui</th>
                </tr>
            </thead>
            <tbody>
                {{-- The accounts in service (archived ones leave the lists), with their balance today, whatever the period. --}}
                @foreach ($listed->load('owner') as $account)
                    @php($balance = $balances[$account->id])
                    <tr>
                        <td><a href="{{ route('transactions', ['compte' => $account->id]) }}">{{ $account->name }}</a></td>
                        <td>{{ $account->type->label() }}</td>
                        <td>{{ $account->isJoint() ? 'Joint (titulaire : '.$account->owner->name.')' : 'Privé' }}</td>
                        <td class="amount">
                            @if ($balance === null)
                                <span class="unknown" title="Aucun solde initial n'a été renseigné">inconnu</span>
                            @else
                                {{ Money::format($balance) }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    @if ($span !== null && $visible->isNotEmpty())
        <h2>Suivis</h2>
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
    @endif
</div>
