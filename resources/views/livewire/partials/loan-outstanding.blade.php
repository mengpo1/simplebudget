@use('App\Finance\Money')
{{--
    The name of what is kept as left to repay of a loan — where the value comes from — and what is
    to be known of it: an estimate, payments that are missing, figures that do not hold together.
    $kept comes from App\Loans\Overview::outstandingOn(); whoever includes this prints the value
    itself, and never prints a value that is not known as zero.
--}}
@php($since = $kept['observed_on']?->format('d/m/Y'))
@php($fromObservation = in_array($kept['origin'], ['observed', 'updated'], true))
<span class="hint">
    @if ($kept['origin'] === 'observed')
        constaté le {{ $since }}
    @elseif ($kept['origin'] === 'updated')
        actualisé depuis le constat du {{ $since }}@if (! $kept['incoherent']) : {{ Money::format($kept['base']) }} constatés, moins {{ Money::format($kept['repaid']) }} de capital remboursé par les paiements datés après ce jour @endif
    @elseif ($kept['origin'] === 'payments')
        d'après les paiements
    @elseif ($kept['origin'] === 'ended')
        crédit terminé : plus rien n'est dû
    @else
        crédit pas encore commencé : rien n'est dû
    @endif
</span>
@if ($kept['incoherent'])
    <br><span class="error">
        Incohérence : {{ Money::format($kept['repaid']) }} de capital remboursé
        @if ($fromObservation) depuis le constat du {{ $since }}, pour {{ Money::format($kept['base']) }} constatés. @else pour {{ Money::format($kept['base']) }} empruntés. @endif
        Aucune valeur n'est retenue, et rien n'est compté pour zéro : corrigez {{ $fromObservation ? 'le constat, ' : '' }}l'échéancier ou les rapprochements.
    </span>
@endif
@if ($kept['estimated'])
    <br><span class="hint">Estimation : une ventilation calculée ou une échéance réputée payée entre dans ce calcul.</span>
@endif
@if ($kept['missing'] > 0)
    <br><span class="hint">Historique incomplet : {{ $kept['missing'] }} échéance(s) échue(s){{ $fromObservation ? ' depuis ce constat' : '' }} sans paiement qui compte — la dette est peut-être surestimée.</span>
@endif
