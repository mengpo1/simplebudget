@use('App\Finance\RegisterFilter')
@use('App\Models\Transfer')
@props(['current'])
{{-- The views of the register, as links: each is an address of its own (DESIGN.md §4.1). « À catégoriser » is the
     page that groups the lines without a category by label (§4.2), « Virements à confirmer » the page of the
     transfers: both show these tabs too. The two counters are read like the pages they lead to: the lines the reader
     sees that have no category — the figure of the menu —, and the suspected transfers the reader declared that still
     have a line the reader sees — the ones the page of the transfers asks about. --}}
@php
    $toCategorise = (new RegisterFilter(category: 'none'))->query()->reorder()->count();
    $toConfirm = Transfer::query()->whereNull('removed_at')->whereNull('confirmed_at')->whereHas('transactions')->count();
    $tabs = [
        'all' => ['Toutes', route('transactions'), null],
        'uncategorised' => ['À catégoriser', route('uncategorised'), $toCategorise],
        'transfers' => ['Virements à confirmer', route('transfers'), $toConfirm],
        'fixed' => ['Charges fixes', route('transactions', ['fixe' => '1']), null],
        'future' => ['Datées dans le futur', route('transactions', ['futur' => '1']), null],
    ];
@endphp
<nav class="tabs" aria-label="Vues du registre">
    @foreach ($tabs as $name => [$title, $address, $count])
        <a href="{{ $address }}"@if ($current === $name) aria-current="page"@endif>{{ $title }}@if ($count > 0) <span @class(['count', 'hot' => $name === 'uncategorised'])>{{ $count }}</span>@endif</a>
    @endforeach
</nav>
