@use('App\Finance\Money')
@use('App\Households\Split')

{{--
    The split a person gives one common expense, in place of the key of its day (AD-024), and the
    history of the splits it had by hand. Included by livewire/transactions with $splitting (the
    line), $members (the members of the household of the reader), $sharesTotal and $splitHistory.
--}}
<section class="card edit">
    <h2>Corriger la répartition</h2>
    <p>
        {{ $splitting->booked_on->format('d/m/Y') }} · {{ $splitting->label }} · {{ $splitting->account->name }} · {{ Money::format($splitting->amount_cents) }}
    </p>

    <form wire:submit="saveSplit">
        <div class="row">
            @foreach ($members as $member)
                <div wire:key="split-share-{{ $member->id }}">
                    <label for="split-share-{{ $member->id }}">Part de {{ $member->name }} (%)</label>
                    <input id="split-share-{{ $member->id }}" type="text" inputmode="decimal" wire:model.live.debounce.400ms="shares.m{{ $member->id }}" placeholder="33,34" required>
                </div>
            @endforeach
            <button type="submit">Enregistrer la répartition</button>
            <button type="button" class="secondary" wire:click="$set('splittingId', null)">Fermer</button>
        </div>
        <p @class(['hint' => $sharesTotal === Split::WHOLE, 'error' => $sharesTotal !== Split::WHOLE])>
            @if ($sharesTotal === null)
                Total : indiquez pour chaque membre un pourcentage de 0 à 100, avec deux décimales au plus.
            @else
                Total : {{ Split::percent($sharesTotal) }}{{ $sharesTotal === Split::WHOLE ? '.' : ' — les parts doivent totaliser exactement 100 %.' }}
            @endif
        </p>
        @error('split') <p class="error" role="alert">{{ $message }}</p> @enderror
        <p class="hint">
            Cette répartition remplace, pour cette opération seulement, la clé en vigueur à sa date. Elle est conservée en pourcentages :
            elle suit l'opération si son montant ou sa date sont corrigés. « Revenir à la clé » la retire.
            L'opération n'est pas modifiée et aucun solde ne change : une répartition n'est ni un virement ni une dette.
        </p>
    </form>

    @if ($splitHistory !== [])
        <h3>Répartitions corrigées de cette opération</h3>
        <ul>
            @foreach ($splitHistory as $past)
                <li wire:key="split-past-{{ $past->id }}">
                    Le {{ $past->created_at->format('d/m/Y') }} par {{ $past->author?->name ?? '—' }} :
                    {{ $past->shares->map(fn ($share) => ($share->member?->name ?? 'Ancien membre').' '.Split::percent($share->share))->implode(', ') }}
                    —
                    @if ($past->removed_at === null)
                        en vigueur
                    @else
                        retirée ou remplacée le {{ $past->removed_at->format('d/m/Y') }} par {{ $past->remover?->name ?? '—' }}
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
