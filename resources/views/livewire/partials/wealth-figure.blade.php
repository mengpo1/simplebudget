@use('App\Finance\Money')
@use('App\Wealth\NetWorth')
{{--
    One sum of the wealth of a day ($state, App\Wealth\NetWorth::on()). $what names one of the sums
    a state is read by (NetWorth::SUMS: gross, debts, net, bank, other, overdraft, loan); $of, when
    given, names instead a side and the classes to add up, for the sum of one class.

    How much is known of the sum decides what is printed (NetWorth::known()): a sum nothing is known
    of is never printed as zero — nothing is followed, or nothing of it is known, or no debt is known
    while a balance is missing —, and a sum of what is known alone says that it is incomplete.
--}}
@php
    [$side, $classes] = $of ?? NetWorth::SUMS[$what];
    $known = NetWorth::known($state, $side, $classes);
@endphp
@if ($state['elements'] === [])
    <span class="unknown">aucun élément</span>
@elseif ($known === NetWorth::UNKNOWN)
    <span class="unknown">inconnu</span>
@elseif ($known === NetWorth::OPEN)
    <span class="unknown">{{ $classes === ['overdraft'] ? 'aucun découvert connu' : 'aucune dette connue' }}</span>
@else
    {{ Money::format(NetWorth::sum($state, $side, $classes)) }}@if ($known === NetWorth::PARTIAL) <span class="hint">incomplet</span>@endif
@endif
