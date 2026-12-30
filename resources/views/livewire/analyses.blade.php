@use('App\Finance\Analysis')
@use('App\Finance\Money')

<div>
    <h1>Analyses</h1>

    @if ($visible->isEmpty())
        <p class="card">Aucun compte à analyser. <a href="{{ route('accounts') }}">Créer un compte</a></p>
    @else
        {{-- What is studied: the period between its arrows, month or year, and any other period and the accounts behind
             « Autres périodes et comptes ». Then what it is compared to, grouped in one panel: the reference and — while
             the period lasts — whole periods or equal dates (R-21). One gesture each, by links (AD-036; UX-08 reception,
             REC-001). Side by side on a wide screen, one under the other on a phone. --}}
        <div class="dash-head study-head">
            @if ($arrows['previous'])
                <a class="icon-btn" href="{{ $arrows['previous'] }}" aria-label="{{ $this->unit === 'year' ? 'Année précédente' : 'Mois précédent' }}"><x-icon name="chevron-left" /></a>
            @endif
            <h2>{{ Str::ucfirst($studiedWhole->label()) }}</h2>
            @if ($arrows['next'])
                <a class="icon-btn" href="{{ $arrows['next'] }}" aria-label="{{ $this->unit === 'year' ? 'Année suivante' : 'Mois suivant' }}"><x-icon name="chevron-right" /></a>
            @endif
            <nav class="seg" aria-label="Comparer des mois ou des années">
                {{-- The tab of the unit shown leads to this very page, so that « page actuelle » is true. --}}
                <a href="{{ $this->unit !== 'year' ? $here([]) : $here(['par' => null, 'periode' => null, 'reference' => null]) }}" @if ($this->unit !== 'year') aria-current="page" @endif>Mois</a>
                <a href="{{ $this->unit === 'year' ? $here([]) : $here(['par' => 'year', 'periode' => null, 'reference' => null]) }}" @if ($this->unit === 'year') aria-current="page" @endif>Année</a>
            </nav>
            <details class="dash-choose" wire:ignore.self @if ($chosen !== null || count($references) > ($this->unit === 'year' ? 1 : 2)) open @endif>
                <summary>Autres périodes et comptes</summary>
                <div class="row">
                    <div>
                        <label for="analysis-studied">{{ $this->unit === 'year' ? 'Année étudiée' : 'Mois étudié' }}</label>
                        <select id="analysis-studied" wire:model.live="studied">
                            <option value="">{{ $this->unit === 'year' ? 'Année en cours' : 'Mois en cours' }}</option>
                            @foreach ($choices as $value => $name)
                                <option value="{{ $value }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="analysis-reference">Comparé à</label>
                        <select id="analysis-reference" wire:model.live="reference">
                            <option value="">{{ $this->unit === 'year' ? 'L’année précédente' : 'Le mois précédent' }}</option>
                            @if ($this->unit !== 'year')
                                <option value="year-before">Le même mois, un an avant</option>
                            @endif
                            @foreach ($choices as $value => $name)
                                <option value="{{ $value }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                @include('livewire.partials.perimeter', ['listed' => $visible])
            </details>
        </div>

        <div class="compare-panel">
            <div class="compare-group">
                <span id="compare-to">Comparer {{ Str::lower($studiedWhole->label()) }} à</span>
                <nav class="seg" aria-labelledby="compare-to">
                    @foreach ($references as $reference)
                        <a href="{{ $reference['href'] }}" @if ($reference['current']) aria-current="page" @endif>{{ $reference['label'] }}</a>
                    @endforeach
                </nav>
            </div>
            @if ($equalDates)
                {{-- Whole periods by default; equal dates on request, the dates compared written in the link (R-21). --}}
                <div class="compare-group">
                    <span id="compare-days">Période en cours</span>
                    <nav class="seg" aria-labelledby="compare-days">
                        <a href="{{ $equalDates['whole'] }}" @if ($this->equal !== '1') aria-current="page" @endif>Périodes entières</a>
                        <a href="{{ $equalDates['equal'] }}" @if ($this->equal === '1') aria-current="page" @endif>À date égale{{ $equalDates['elapsed'] ? ', jusqu’au '.$equalDates['elapsed']->to->format('d/m') : '' }}</a>
                    </nav>
                </div>
            @endif
        </div>

        <h2>{{ Str::ucfirst($second->label()) }} comparé à {{ str_starts_with($first->label(), 'du ') ? 'la période ' : '' }}{{ $first->label() }}</h2>

        @if ($atEqualDates)
            <p class="notice" role="status">
                <strong>Comparaison à date égale.</strong>
                {{ $second->days() }} jour(s) terminé(s) de la période en cours, {{ $second->label() }}, comparé(s) à la même partie de la période de référence, {{ $first->label() }}.
                La journée en cours n'est pas comptée : ses opérations ne sont pas toutes connues.
                @if ($atEqualDates['shorter']) La période de référence est plus courte ({{ $first->days() }} jours) : elle est prise en entier. @endif
            </p>
        @elseif ($this->equal === '1' && $inProgress)
            <p class="notice" role="status">Aucun jour de la période en cours n'est encore terminé : la comparaison porte sur les périodes entières.</p>
        @endif

        @foreach ([[$first, $gapsFirst], [$second, $gapsSecond]] as [$period, $gaps])
            @if ($gaps !== [])
                <div class="notice" role="status">
                    <strong>{{ Str::ucfirst($period->label()) }} : période incomplète.</strong>
                    La comparaison ne porte pas sur deux périodes complètes :
                    <ul>
                        @foreach ($gaps as $gap)
                            <li>{{ $gap }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @endforeach

        @php
            // The gap, signed, as on the home page; none when it leaves the integers — no figure rather than a wrong one (R-21).
            $gap = function (int $before, int $after): string {
                $gap = Analysis::gap($before, $after);

                return $gap === null ? '<span class="unknown">non calculable</span>' : e(($gap > 0 ? '+' : '').Money::format($gap));
            };
            // Said once under a table that holds such a gap.
            $beyond = fn (array $pairs): bool => collect($pairs)->contains(fn (array $pair) => Analysis::gap($pair[0], $pair[1]) === null);
            $unknownGap = 'Écart non calculable : il dépasse ce que l\'application calcule exactement en nombres entiers ; les deux montants restent exacts.';
        @endphp
        @php($heads = [Str::ucfirst($first->label()).($gapsFirst === [] ? '' : ' (incomplète)'), Str::ucfirst($second->label()).($gapsSecond === [] ? '' : ' (incomplète)')])

        <section class="card">
            <div class="with-info">
                <h2>Totaux</h2>
                <x-info label="Totaux">Dépenses et sorties de fonds en montants dépensés, remboursements déduits. Écart : période étudiée moins référence ; variation non calculée (—) si la référence vaut zéro ou l'écart trop grand. Virements internes au périmètre exclus, ajustements à part.</x-info>
            </div>
            <x-table class="plain" label="Totaux des deux périodes">
                <thead>
                    <tr><th><span class="sr">Total</span></th><th class="amount">{{ $heads[0] }}</th><th class="amount">{{ $heads[1] }}</th><th class="amount">Écart</th><th class="amount">Variation</th></tr>
                </thead>
                <tbody>
                    @foreach ($totals as [$name, $before, $after, $listing])
                        <tr @class(['sub' => str_starts_with($name, 'dont ')])>
                            <td>{{ $name }}</td>
                            <td class="amount">@if ($listing)<a href="{{ route('transactions', $filtersFirst + $listing) }}">{{ Money::format($before) }}</a>@else{{ Money::format($before) }}@endif</td>
                            <td class="amount">@if ($listing)<a href="{{ route('transactions', $filtersSecond + $listing) }}">{{ Money::format($after) }}</a>@else{{ Money::format($after) }}@endif</td>
                            <td class="amount">{!! $gap($before, $after) !!}</td>
                            <td class="amount">{{ Analysis::percent(Analysis::variation($before, $after)) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            @if ($beyond(array_map(fn (array $row) => [$row[1], $row[2]], $totals)))
                <p class="hint">{{ $unknownGap }}</p>
            @endif
        </section>

        @foreach ([['Dépenses par catégorie', $expenses, 'expense'], ['Revenus par catégorie', $income, 'income']] as [$title, $rows, $type])
            <section class="card">
                <h2>{{ $title }}</h2>
                @if ($rows === [])
                    <p class="hint">Rien sur ces deux périodes.</p>
                @else
                    <p class="hint">Triées par écart, de la plus forte hausse à la plus forte baisse ; le nom ouvre les opérations de la période étudiée, chaque montant celles de sa période.</p>
                    <p class="legend"><span><span class="swatch soft"></span>{{ $heads[0] }}</span><span><span class="swatch"></span>{{ $heads[1] }}</span></p>
                    @php($largest = max([1, ...array_column($rows, 'first'), ...array_column($rows, 'second')]))
                    <x-table class="plain" :label="$title">
                        <thead>
                            <tr><th>Catégorie</th><th aria-hidden="true"></th><th class="amount">{{ $heads[0] }}</th><th class="amount">{{ $heads[1] }}</th><th class="amount">Écart</th><th class="amount">Variation</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php($widths = [Analysis::length($row['first'], $largest), Analysis::length($row['second'], $largest)])
                                <tr>
                                    <td><a href="{{ route('transactions', $filtersSecond + ['type' => $type, 'categorie' => $row['id']]) }}">{{ $row['name'] }}</a></td>
                                    <td class="bars" aria-hidden="true">
                                        <div @class(['bar', 'soft', 'empty' => $widths[0] === 0]) style="width: {{ intdiv($widths[0], 10) }}.{{ $widths[0] % 10 }}%"></div>
                                        <div @class(['bar', 'empty' => $widths[1] === 0]) style="width: {{ intdiv($widths[1], 10) }}.{{ $widths[1] % 10 }}%"></div>
                                    </td>
                                    <td class="amount"><a href="{{ route('transactions', $filtersFirst + ['type' => $type, 'categorie' => $row['id']]) }}">{{ Money::format($row['first']) }}</a></td>
                                    <td class="amount"><a href="{{ route('transactions', $filtersSecond + ['type' => $type, 'categorie' => $row['id']]) }}">{{ Money::format($row['second']) }}</a></td>
                                    <td class="amount">{!! $gap($row['first'], $row['second']) !!}</td>
                                    <td class="amount">{{ Analysis::percent(Analysis::variation($row['first'], $row['second'])) }}</td>
                                </tr>
                                @foreach ($row['subs'] as $sub)
                                    <tr class="sub">
                                        <td>@if ($sub['id'])<a href="{{ route('transactions', $filtersSecond + ['type' => $type, 'categorie' => $sub['id']]) }}">{{ $sub['name'] }}</a>@else{{ $sub['name'] }}@endif</td>
                                        <td aria-hidden="true"></td>
                                        <td class="amount">@if ($sub['id'])<a href="{{ route('transactions', $filtersFirst + ['type' => $type, 'categorie' => $sub['id']]) }}">{{ Money::format($sub['first']) }}</a>@else{{ Money::format($sub['first']) }}@endif</td>
                                        <td class="amount">@if ($sub['id'])<a href="{{ route('transactions', $filtersSecond + ['type' => $type, 'categorie' => $sub['id']]) }}">{{ Money::format($sub['second']) }}</a>@else{{ Money::format($sub['second']) }}@endif</td>
                                        <td class="amount">{!! $gap($sub['first'], $sub['second']) !!}</td>
                                        <td class="amount">{{ Analysis::percent(Analysis::variation($sub['first'], $sub['second'])) }}</td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </x-table>
                    @if ($beyond(collect($rows)->flatMap(fn (array $row) => [[$row['first'], $row['second']], ...array_map(fn (array $sub) => [$sub['first'], $sub['second']], $row['subs'])])->all()))
                        <p class="hint">{{ $unknownGap }}</p>
                    @endif
                @endif
            </section>
        @endforeach

        <section class="card">
            <h2>Répartition des dépenses — {{ $second->label() }}</h2>
            @if ($split === [])
                <p class="hint">Aucune dépense sur cette période.</p>
            @else
                @include('livewire.partials.ranked-bars', ['heading' => 'Catégorie', 'label' => 'Répartition des dépenses par catégorie', 'rows' => $split])
            @endif
        </section>

        <section class="card">
            <h2>Dépenses mois par mois</h2>
            @include('livewire.partials.columns', ['columns' => $columns('expense', 'expense'), 'name' => 'Dépenses effectuées, mois par mois'])
            <h2>Revenus mois par mois</h2>
            @include('livewire.partials.columns', ['columns' => $columns('income', 'income'), 'name' => 'Revenus encaissés, mois par mois'])
            @if (collect($months)->contains(fn (array $month) => $month['partial'] !== null && $month['expense'] !== null))
                <p class="legend"><span><span class="swatch soft"></span>Montant partiel : mois non terminé, ou antérieur aux premières données d'un compte</span></p>
            @endif
            @if (collect($months)->contains(fn (array $month) => $month['expense'] === null))
                {{-- The same states as on the home page (R-21): no column is not zero. --}}
                <p class="hint">Sans colonne : mois sans aucune donnée, ou à venir — ce n'est pas un montant nul.</p>
            @endif
            <details>
                <summary>Voir les chiffres</summary>
                <x-table class="plain" label="Dépenses et revenus de chaque mois">
                    <thead>
                        <tr><th>Mois</th><th class="amount">Dépenses effectuées</th><th class="amount">Revenus encaissés</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($months as $month)
                            <tr>
                                <td>{{ Str::ucfirst($month['period']->label()) }}@if ($month['partial'] && $month['expense'] !== null) ({{ $month['partial'] }})@endif</td>
                                @foreach (['expense', 'income'] as $what)
                                    <td class="amount">
                                        @if ($month[$what] === null)
                                            <span class="unknown">{{ $month['partial'] }}</span>
                                        @else
                                            <a href="{{ route('transactions', $month['filters'] + ['type' => $what]) }}">{{ Money::format($month[$what]) }}</a>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            </details>
        </section>
    @endif
</div>
