@use('App\Finance\Money')

<div>
    <div class="with-info">
        <h1>Virements</h1>
        <x-info label="Virements">Un virement entre deux comptes n'est ni un revenu ni une dépense. Il relie deux lignes du registre : une sortie d'un compte, une entrée sur l'autre.</x-info>
    </div>
    <x-register-tabs current="transfers" />
    <p class="hint">Pour en saisir un nouveau, utilisez le type « Virement » des <a href="{{ route('transactions') }}">opérations</a>.</p>

    <x-result :message="$notice" :error="$errors->first('transfers')" />

    @if ($chosen)
        <section class="card">
            <h2>Rattacher une opération à un virement</h2>
            <p>{{ $chosen->booked_on->format('d/m/Y') }} · {{ $chosen->label }} · {{ $chosen->account->name }} · <strong>{{ Money::format($chosen->amount_cents) }}</strong></p>

            @if ($candidates->isEmpty())
                <p class="hint">Aucune opération de montant opposé, à une date proche, sur un autre de vos comptes.</p>
            @else
                <h3>Son autre moitié est peut-être</h3>
                <x-table label="Opérations qui peuvent être l’autre moitié">
                    <thead>
                        <tr><th>Date</th><th>Libellé</th><th>Compte</th><th class="amount">Montant</th><th><span class="sr">Actions</span></th></tr>
                    </thead>
                    <tbody>
                        @foreach ($candidates as $candidate)
                            <tr wire:key="candidate-{{ $candidate->id }}">
                                <td>{{ $candidate->booked_on->format('d/m/Y') }}</td>
                                <td>{{ $candidate->label }}</td>
                                <td>{{ $candidate->account->name }}</td>
                                <td class="amount">{{ Money::format($candidate->amount_cents) }}</td>
                                <td><button type="button" class="link" wire:click="link('{{ $candidate->id }}')">C'est le même virement</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            @endif
            <div class="actions">
                <button type="button" class="secondary" wire:click="single" wire:confirm="Enregistrer cette opération comme un virement vers ou depuis un compte qui n'est pas suivi ici ?">L'autre compte n'est pas suivi ici</button>
                <button type="button" class="secondary" wire:click="$set('line', '')">Fermer</button>
            </div>
        </section>
    @endif

    <h2>Virements supposés</h2>
    @if ($suspected->isEmpty())
        <p class="card">Aucun virement supposé. Après un import, les opérations qui ressemblent aux deux moitiés d'un virement entre vos comptes sont proposées ici.</p>
    @else
        <p class="hint">Ces opérations ont des montants opposés à des dates proches, sur deux de vos comptes. Tant que vous n'avez pas confirmé, elles comptent comme une dépense et un revenu ordinaires.</p>
        <x-table label="Virements supposés">
            <thead>
                <tr><th>Date</th><th>Libellé</th><th>Compte</th><th class="amount">Montant</th><th><span class="sr">Actions</span></th></tr>
            </thead>
            <tbody>
                @foreach ($suspected as $transfer)
                    @foreach ($transfer->transactions->sortBy('amount_cents')->values() as $index => $leg)
                        <tr wire:key="suspected-{{ $leg->id }}">
                            <td>{{ $leg->booked_on->format('d/m/Y') }}</td>
                            <td>{{ $leg->label }}</td>
                            <td>{{ $leg->account->name }}</td>
                            <td class="amount">{{ Money::format($leg->amount_cents) }}</td>
                            @if ($index === 0)
                                <td class="actions" rowspan="{{ $transfer->transactions->count() }}">
                                    <button type="button" class="link" wire:click="confirm('{{ $transfer->id }}')">C'est un virement</button>
                                    <button type="button" class="link danger" wire:click="dissolve('{{ $transfer->id }}')">Ce n'est pas un virement</button>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </x-table>
    @endif

    @if ($single->isNotEmpty())
        <h2>Virements à une seule ligne</h2>
        <p class="hint">L'autre compte n'était pas suivi, ou sa ligne n'était pas encore dans le registre. Si elle y est maintenant, complétez le virement.</p>
        @foreach ($single as $transfer)
            @php($leg = $transfer->transactions[0])
            <div class="card" wire:key="single-{{ $transfer->id }}">
                <p>{{ $leg->booked_on->format('d/m/Y') }} · {{ $leg->label }} · {{ $leg->account->name }} · <strong>{{ Money::format($leg->amount_cents) }}</strong></p>
                @foreach ($halves[$transfer->id] as $candidate)
                    <p wire:key="half-{{ $transfer->id }}-{{ $candidate->id }}">
                        ↔ {{ $candidate->booked_on->format('d/m/Y') }} · {{ $candidate->label }} · {{ $candidate->account->name }} · {{ Money::format($candidate->amount_cents) }}
                        <button type="button" class="link" wire:click="complete('{{ $transfer->id }}', '{{ $candidate->id }}')">Compléter avec cette ligne</button>
                    </p>
                @endforeach
                <button type="button" class="link danger" wire:click="dissolve('{{ $transfer->id }}')" wire:confirm="Dissocier ? Cette ligne redeviendra un revenu ou une dépense ordinaire.">Ce n'est plus un virement</button>
            </div>
        @endforeach
    @endif
</div>
