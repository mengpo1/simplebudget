{{--
    The accounts of a synthesis: those ticked among the accounts listed ($listed), or every account
    the reader sees when none is ticked ($chosen is null) — $unlisted of them not being listed here.
--}}
<fieldset class="perimeter">
    <legend>Comptes</legend>
    @foreach ($listed as $account)
        <label class="inline" wire:key="perimeter-{{ $account->id }}">
            <input type="checkbox" wire:change="toggleAccount('{{ $account->id }}')" @checked($chosen?->contains('id', $account->id))>
            {{ $account->name }}@if ($account->isJoint()) (joint)@endif @if ($account->isArchived()) (archivé)@endif
        </label>
    @endforeach
    <span class="hint">
        @if ($chosen !== null)
            {{ $chosen->count() }} compte(s) pris en compte.
        @else
            Aucun compte coché : tous vos comptes sont pris en compte{{ ($unlisted ?? 0) > 0 ? ', comptes archivés compris' : '' }}.
        @endif
    </span>
</fieldset>
