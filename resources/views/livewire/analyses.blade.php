@use('App\Finance\Analysis')
@use('App\Finance\Money')

<div>
    <h1>Analyses</h1>

    @if ($visible->isEmpty())
        <p class="card">Aucun compte à analyser. <a href="{{ route('accounts') }}">Créer un compte</a></p>
    @else
        <section class="card">
            <div class="row">
                <div>
                    <label for="analysis-unit">Comparer</label>
                    <select id="analysis-unit" wire:model.live="unit">
                        <option value="month">deux mois</option>
                        <option value="year">deux années</option>
                    </select>
                </div>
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
                @if ($inProgress)
                    <div>
                        <label for="analysis-equal">Période en cours</label>
                        <select id="analysis-equal" wire:model.live="equal">
                            <option value="">comparer les périodes entières</option>
                            <option value="1">comparer à date égale</option>
                        </select>
                    </div>
                @endif
            </div>
            @include('livewire.partials.perimeter', ['listed' => $visible])
        </section>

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

        @php($heads = [Str::ucfirst($first->label()).($gapsFirst === [] ? '' : ' (incomplète)'), Str::ucfirst($second->label()).($gapsSecond === [] ? '' : ' (incomplète)')])

        <section class="card">
            <h2>Totaux</h2>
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
                            <td class="amount">{{ Money::format($after - $before) }}</td>
                            <td class="amount">{{ Analysis::percent(Analysis::variation($before, $after)) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <p class="hint">Les dépenses et les sorties de fonds sont données en montants dépensés, remboursements déduits. Écart : seconde période moins la première. La variation n'est pas calculée quand la première vaut zéro. Les virements entre vos comptes ne sont ni revenus ni dépenses ; les ajustements restent à part.</p>
        </section>

        @foreach ([['Dépenses par catégorie', $expenses, 'expense'], ['Revenus par catégorie', $income, 'income']] as [$title, $rows, $type])
            <section class="card">
                <h2>{{ $title }}</h2>
                @if ($rows === [])
                    <p class="hint">Rien sur ces deux périodes.</p>
                @else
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
                                    <td>{{ $row['name'] }}</td>
                                    <td class="bars" aria-hidden="true">
                                        <div @class(['bar', 'soft', 'empty' => $widths[0] === 0]) style="width: {{ intdiv($widths[0], 10) }}.{{ $widths[0] % 10 }}%"></div>
                                        <div @class(['bar', 'empty' => $widths[1] === 0]) style="width: {{ intdiv($widths[1], 10) }}.{{ $widths[1] % 10 }}%"></div>
                                    </td>
                                    <td class="amount"><a href="{{ route('transactions', $filtersFirst + ['type' => $type, 'categorie' => $row['id']]) }}">{{ Money::format($row['first']) }}</a></td>
                                    <td class="amount"><a href="{{ route('transactions', $filtersSecond + ['type' => $type, 'categorie' => $row['id']]) }}">{{ Money::format($row['second']) }}</a></td>
                                    <td class="amount">{{ Money::format($row['second'] - $row['first']) }}</td>
                                    <td class="amount">{{ Analysis::percent(Analysis::variation($row['first'], $row['second'])) }}</td>
                                </tr>
                                @foreach ($row['subs'] as $sub)
                                    <tr class="sub">
                                        <td>{{ $sub['name'] }}</td>
                                        <td aria-hidden="true"></td>
                                        <td class="amount">@if ($sub['id'])<a href="{{ route('transactions', $filtersFirst + ['type' => $type, 'categorie' => $sub['id']]) }}">{{ Money::format($sub['first']) }}</a>@else{{ Money::format($sub['first']) }}@endif</td>
                                        <td class="amount">@if ($sub['id'])<a href="{{ route('transactions', $filtersSecond + ['type' => $type, 'categorie' => $sub['id']]) }}">{{ Money::format($sub['second']) }}</a>@else{{ Money::format($sub['second']) }}@endif</td>
                                        <td class="amount">{{ Money::format($sub['second'] - $sub['first']) }}</td>
                                        <td class="amount">{{ Analysis::percent(Analysis::variation($sub['first'], $sub['second'])) }}</td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </x-table>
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
            @if (collect($months)->contains(fn (array $month) => $month['partial'] !== null))
                <p class="legend"><span><span class="swatch soft"></span>Montant partiel : mois non terminé, ou antérieur aux premières données d'un compte</span></p>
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
                                <td>{{ Str::ucfirst($month['period']->label()) }}@if ($month['partial']) ({{ $month['partial'] }})@endif</td>
                                <td class="amount"><a href="{{ route('transactions', $month['filters'] + ['type' => 'expense']) }}">{{ Money::format($month['expense']) }}</a></td>
                                <td class="amount"><a href="{{ route('transactions', $month['filters'] + ['type' => 'income']) }}">{{ Money::format($month['income']) }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            </details>
        </section>
    @endif
</div>
