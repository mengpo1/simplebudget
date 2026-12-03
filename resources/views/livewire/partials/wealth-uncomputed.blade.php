@use('App\Wealth\NetWorth')
{{--
    Why the net wealth of a day ($state) has no figure while something of that day is known: nothing
    is known of one whole side, so the difference cannot be worked out — and the side that is known
    keeps its own sum, under its own name.
--}}
@if (NetWorth::known($state, 'net') === NetWorth::UNKNOWN && count($state['missing']) < count($state['elements']))
    @if (NetWorth::known($state, 'assets') === NetWorth::UNKNOWN)
        Non calculé : rien de ce qui est possédé n'a de valeur connue. Seules les dettes connues sont chiffrées.
    @else
        Non calculé : aucune des dettes recensées n'a de valeur connue. Seul ce qui est possédé et connu est chiffré, dans le patrimoine brut.
    @endif
@endif
