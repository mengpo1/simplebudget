@use('App\Finance\Money')
{{--
    One amount per month, as thin columns on one axis. $columns: list of [label, year, amount in
    cents, soft, href, title], and optionally an earlier amount drawn lighter beside each column —
    earlier: [amount, soft, title]. An amount may be null: no data at all, and nothing is drawn,
    which is not a zero (R-21). $name: what is plotted, for those who do not see it.
    Whole numbers only. Each column leads to its lines in the register and tells its amount on
    hover or focus; the table under the charts gives every figure.
    Drawn only when every amount lies within an eighth of the largest integer (11 529 215 046 068 469,75 €):
    then the range, the steps, the ticks and every product below stay whole numbers. Beyond, no chart rather
    than a wrong one — the table still gives every figure.
--}}
@php
    $paired = isset($columns[0]['earlier']);
    $amounts = array_filter([...array_column($columns, 'amount'), ...($paired ? array_column(array_column($columns, 'earlier'), 'amount') : [])], fn ($amount) => $amount !== null);
    $bound = intdiv(PHP_INT_MAX, 8);
    $drawable = collect($amounts)->every(fn (int $amount) => $amount <= $bound && $amount >= -$bound);
@endphp
@if (! $drawable)
    <p class="hint">Graphique indisponible : un montant est trop grand pour être dessiné exactement. Les chiffres sont dans le tableau.</p>
@else
@php
    [$left, $top, $width, $height] = [72, 10, 640, 170];
    [$highest, $lowest] = [max([0, ...$amounts]), min([0, ...$amounts])];
    // The smallest step among 1, 2 and 5 times a power of ten, in euros, that needs four intervals at most.
    [$step, $rank] = [100, 0];
    while (intdiv($highest - $lowest + $step - 1, $step) > 4) {
        $rank++;
        $step = 100 * [1, 2, 5][$rank % 3] * 10 ** intdiv($rank, 3);
    }
    $ceiling = max($step, intdiv($highest + $step - 1, $step) * $step);
    $floor = -intdiv(-$lowest + $step - 1, $step) * $step;
    // Amounts are brought down to a million steps at most before the product, so that no amount leaves the range of integers.
    $grain = max(1, intdiv($ceiling - $floor, 1000000));
    $y = fn (int $cents): int => $top + intdiv(intdiv($ceiling - $cents, $grain) * $height, intdiv($ceiling - $floor, $grain));
    $band = intdiv($width, max(1, count($columns)));
    $thick = $paired ? min(16, intdiv($band - 6, 2)) : min(24, $band - 2);
    // Rounded at the end that carries the amount, square on the baseline; the corner turns towards the baseline.
    $bar = function (int $x, int $cents) use ($y, $thick): ?string {
        [$base, $end] = [$y(0), $y($cents)];
        if ($end === $base) {
            return null;
        }
        $round = min(4, abs($base - $end), intdiv($thick, 2));
        $turn = $end < $base ? $round : -$round;

        return "M{$x},{$base} V".($end + $turn)." Q{$x},{$end} ".($x + $round).",{$end} H".($x + $thick - $round).' Q'.($x + $thick).",{$end} ".($x + $thick).','.($end + $turn)." V{$base} Z";
    };
@endphp
<svg @class(['chart', 'paired' => $paired]) viewBox="0 0 {{ $left + $width + 8 }} {{ $top + $height + 40 }}" role="group" aria-label="{{ $name }}">
    @for ($tick = $floor; $tick <= $ceiling; $tick += $step)
        <line class="{{ $tick === 0 ? 'axis' : 'grid' }}" x1="{{ $left }}" x2="{{ $left + $width }}" y1="{{ $y($tick) }}" y2="{{ $y($tick) }}"/>
        <text x="{{ $left - 8 }}" y="{{ $y($tick) + 4 }}" text-anchor="end">{{ str_replace(',00', '', Money::format($tick)) }}</text>
    @endfor
    @foreach ($columns as $at => $column)
        @php($x = $left + $at * $band + intdiv($band - ($paired ? 2 * $thick + 2 : $thick), 2))
        {{-- One target per month, the whole band: wide enough to touch. Paired, it tells both amounts and leads to the
             month studied — the table gives the way to the other one. A month without data leads nowhere. --}}
        @php($title = $paired ? $column['title'].' ; '.$column['earlier']['title'] : $column['title'])
        @if ($column['amount'] === null)<g>@else<a href="{{ $column['href'] }}" aria-label="{{ $title }}">@endif
            <title>{{ $title }}</title>
            <rect class="hit" x="{{ $left + $at * $band }}" y="{{ $top }}" width="{{ $band }}" height="{{ $height }}"/>
            @if ($paired)
                {{-- The same month a year earlier, lighter, on the left. --}}
                @if ($column['earlier']['amount'] !== null && ($path = $bar($x, $column['earlier']['amount'])) !== null)
                    <path class="col earlier{{ $column['earlier']['soft'] ? ' soft' : '' }}" d="{{ $path }}"/>
                @endif
                @php($x += $thick + 2)
            @endif
            @if ($column['amount'] !== null && ($path = $bar($x, $column['amount'])) !== null)
                <path class="col{{ $column['soft'] ? ' soft' : '' }}" d="{{ $path }}"/>
            @endif
        @if ($column['amount'] === null)</g>@else</a>@endif
        <text x="{{ $left + $at * $band + intdiv($band, 2) }}" y="{{ $top + $height + 16 }}" text-anchor="middle">{{ $column['label'] }}</text>
        @if ($at === 0 || $column['label'] === 'janv.')
            <text x="{{ $left + $at * $band + intdiv($band, 2) }}" y="{{ $top + $height + 31 }}" text-anchor="middle">{{ $column['year'] }}</text>
        @endif
    @endforeach
</svg>
@endif
