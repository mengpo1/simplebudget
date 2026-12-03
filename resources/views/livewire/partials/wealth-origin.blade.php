{{--
    Where the value of one element of the wealth comes from ($item, App\Wealth\NetWorth::on()), with
    its day when it has one, and what is to be known of it.
--}}
<span class="hint">
    @switch($item['origin'])
        @case('balance') solde calculé @break
        @case('valuation') valorisation du {{ $item['on']->format('d/m/Y') }} @break
        @case('observed') constaté le {{ $item['on']->format('d/m/Y') }} @break
        @case('updated') actualisé depuis le constat du {{ $item['on']->format('d/m/Y') }} @break
        @default d'après les paiements
    @endswitch
    @if ($item['estimated']) — estimation @endif
    @if ($item['unpaid'] > 0) — {{ $item['unpaid'] }} échéance(s) échue(s) sans paiement qui compte : dette peut-être surestimée @endif
</span>
