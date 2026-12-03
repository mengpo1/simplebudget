@use('App\Finance\Money')
{{--
    One sum of the wealth of a day ($state, App\Wealth\NetWorth::on()): $what is gross, debts or net.
    A sum nothing is known of is never printed as zero: nothing is followed, or nothing is known;
    and a sum of what is known alone says that it is incomplete.
--}}
@if ($state['elements'] === [])
    <span class="unknown">aucun élément</span>
@elseif (count($state['missing']) === count($state['elements']))
    <span class="unknown">inconnu</span>
@else
    {{ Money::format($state[$what]) }}@if (! $state['complete']) <span class="hint">incomplet</span>@endif
@endif
