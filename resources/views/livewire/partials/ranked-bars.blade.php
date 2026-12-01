@use('App\Finance\Money')
{{--
    Amounts side by side, one row each, largest first: name, bar, amount, share of the whole.
    $rows: list of [name, amount in cents, href]; $whole: the total they are parts of, in cents.
    A bar only shows what is above zero; every figure is printed beside it, so nothing is read from the bar alone.
--}}
@php($largest = max([1, ...array_map(fn (array $row) => $row['amount'], $rows)]))
<table class="ranked">
    <thead>
        <tr><th>{{ $heading }}</th><th aria-hidden="true"></th><th class="amount">Montant</th><th class="amount">Part</th></tr>
    </thead>
    <tbody>
        @foreach ($rows as $row)
            @php($width = $row['amount'] > 0 ? intdiv($row['amount'] * 1000, $largest) : 0)
            {{-- A share only means something for a part of a positive whole; tenths of a percent, rounded half up. --}}
            @php($share = $whole > 0 && $row['amount'] >= 0 ? intdiv($row['amount'] * 2000 + $whole, 2 * $whole) : null)
            <tr>
                <td><a href="{{ $row['href'] }}">{{ $row['name'] }}</a></td>
                <td class="bars" aria-hidden="true"><div @class(['bar', 'empty' => $width === 0]) style="width: {{ intdiv($width, 10) }}.{{ $width % 10 }}%"></div></td>
                <td class="amount">{{ Money::format($row['amount']) }}</td>
                <td class="amount">@if ($share === null)—@else{{ intdiv($share, 10) }},{{ $share % 10 }}&nbsp;%@endif</td>
            </tr>
        @endforeach
    </tbody>
</table>
