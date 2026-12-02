@use('App\Finance\Money')
{{--
    One amount per month, as thin columns on one axis. $columns: list of [label, year, amount in
    cents, soft, href, title]; $name: what is plotted, for those who do not see it.
    Whole numbers only. Each column leads to its lines in the register and tells its amount on
    hover or focus; the table under the charts gives every figure.
--}}
@php
    [$left, $top, $width, $height] = [72, 10, 640, 170];
    $amounts = array_column($columns, 'amount');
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
    $thick = min(24, $band - 2);
@endphp
<svg class="chart" viewBox="0 0 {{ $left + $width + 8 }} {{ $top + $height + 40 }}" role="group" aria-label="{{ $name }}">
    @for ($tick = $floor; $tick <= $ceiling; $tick += $step)
        <line class="{{ $tick === 0 ? 'axis' : 'grid' }}" x1="{{ $left }}" x2="{{ $left + $width }}" y1="{{ $y($tick) }}" y2="{{ $y($tick) }}"/>
        <text x="{{ $left - 8 }}" y="{{ $y($tick) + 4 }}" text-anchor="end">{{ str_replace(',00', '', Money::format($tick)) }}</text>
    @endfor
    @foreach ($columns as $at => $column)
        @php
            $x = $left + $at * $band + intdiv($band - $thick, 2);
            [$base, $end] = [$y(0), $y($column['amount'])];
            // Rounded at the end that carries the amount, square on the baseline; the corner turns towards the baseline.
            $round = min(4, abs($base - $end), intdiv($thick, 2));
            $turn = $end < $base ? $round : -$round;
        @endphp
        <a href="{{ $column['href'] }}" aria-label="{{ $column['title'] }}">
            <title>{{ $column['title'] }}</title>
            <rect class="hit" x="{{ $left + $at * $band }}" y="{{ $top }}" width="{{ $band }}" height="{{ $height }}"/>
            @if ($end !== $base)
                <path class="col{{ $column['soft'] ? ' soft' : '' }}" d="M{{ $x }},{{ $base }} V{{ $end + $turn }} Q{{ $x }},{{ $end }} {{ $x + $round }},{{ $end }} H{{ $x + $thick - $round }} Q{{ $x + $thick }},{{ $end }} {{ $x + $thick }},{{ $end + $turn }} V{{ $base }} Z"/>
            @endif
        </a>
        <text x="{{ $left + $at * $band + intdiv($band, 2) }}" y="{{ $top + $height + 16 }}" text-anchor="middle">{{ $column['label'] }}</text>
        @if ($at === 0 || $column['label'] === 'janv.')
            <text x="{{ $left + $at * $band + intdiv($band, 2) }}" y="{{ $top + $height + 31 }}" text-anchor="middle">{{ $column['year'] }}</text>
        @endif
    @endforeach
</svg>
