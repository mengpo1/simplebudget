@use('App\Finance\Analysis')
@use('App\Finance\Money')
{{--
    Amounts side by side, one row each, largest first: name, bar, amount, share.
    $label: the name of the table. $rows: list of [name, amount in cents, href]. Shares are parts of what is above zero: a row below
    zero — a category that got more back than it spent — has no bar and no share, and the others add up to 100 %.
    Every figure is printed beside its bar, so nothing is read from the bar alone.
--}}
@php($largest = max([1, ...array_map(fn (array $row) => $row['amount'], $rows)]))
@php($whole = array_sum(array_map(fn (array $row) => max(0, $row['amount']), $rows)))
<x-table class="ranked" :label="$label">
    <thead>
        <tr><th>{{ $heading }}</th><th aria-hidden="true"></th><th class="amount">Montant</th><th class="amount">Part</th></tr>
    </thead>
    <tbody>
        @foreach ($rows as $row)
            @php($width = Analysis::length($row['amount'], $largest))
            @php($share = $row['amount'] < 0 ? null : Analysis::share($row['amount'], $whole))
            <tr>
                <td><a href="{{ $row['href'] }}">{{ $row['name'] }}</a></td>
                <td class="bars" aria-hidden="true"><div @class(['bar', 'empty' => $width === 0]) style="width: {{ intdiv($width, 10) }}.{{ $width % 10 }}%"></div></td>
                <td class="amount">{{ Money::format($row['amount']) }}</td>
                <td class="amount">@if ($share === null)—@else{{ intdiv($share, 10) }},{{ $share % 10 }}&nbsp;%@endif</td>
            </tr>
        @endforeach
    </tbody>
</x-table>
