{{-- What is known of one recurring expense: its payments, the changes of their amount, and what was decided of it. --}}
@use('App\Finance\Money')
@php($recurrence = $open['recurrence'])
    <section class="card" wire:key="open-{{ $recurrence->id }}">
        <h2>{{ $recurrence->name }} — paiements et historique</h2>
        <p>
            {{ $open['count'] }} paiement(s) sur « {{ $recurrence->account->name }} » ·
            réellement payé sur les douze derniers mois : <strong>{{ Money::format($open['paid']) }}</strong> ·
            <a href="{{ route('transactions', ['compte' => $recurrence->account_id, 'libelle' => $recurrence->label_key]) }}">Voir les opérations de ce libellé</a>
        </p>

        <h3>Variations de montant</h3>
        @if ($open['changes'] === [])
            <p class="hint">{{ $open['steady'] ? 'Aucun changement de prix constaté.' : 'Le montant varie d’un paiement à l’autre : il n’y a pas de prix établi dont suivre les changements.' }}</p>
        @else
            <x-table class="plain" label="Variations de montant">
                <thead><tr><th>Date</th><th class="amount">Ancien montant</th><th class="amount">Nouveau montant</th><th class="amount">Écart</th><th class="amount">Variation</th><th>Nature</th></tr></thead>
                <tbody>
                    @foreach (array_reverse($open['changes']) as $change)
                        <tr>
                            <td>{{ \Carbon\CarbonImmutable::parse($change['on'])->format('d/m/Y') }}</td>
                            <td class="amount">{{ Money::format(-$change['from']) }}</td>
                            <td class="amount">{{ Money::format(-$change['to']) }}</td>
                            <td class="amount">{{ Money::format($change['from'] - $change['to']) }}</td>
                            <td class="amount">{{ \App\Finance\Analysis::percent(\App\Finance\Analysis::variation(-$change['from'], -$change['to'])) }}</td>
                            <td>{{ match ($change['lasting']) { true => 'changement durable', false => 'ponctuel : le montant est revenu', default => 'à suivre : un seul paiement à ce montant' } }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif

        <h3>Derniers paiements</h3>
        <x-table class="plain" label="Derniers paiements">
            <thead><tr><th>Date</th><th>Libellé</th><th class="amount">Montant</th></tr></thead>
            <tbody>
                @foreach ($payments as $payment)
                    <tr>
                        <td>{{ $payment->booked_on->format('d/m/Y') }}</td>
                        <td>{{ $payment->label }}</td>
                        <td class="amount">{{ Money::format(-$payment->amount_cents) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>

        <h3>Décisions</h3>
        <ul class="hint">
            @forelse ($recurrence->history as $entry)
                <li>{{ \Carbon\CarbonImmutable::parse($entry['at'])->setTimezone(config('app.timezone'))->format('d/m/Y H:i') }} — {{ $entry['action'] }}{{ ($entry['name'] ?? null) ? ', par '.$entry['name'] : '' }}</li>
            @empty
                <li>Détectée automatiquement ; aucune décision pour l'instant.</li>
            @endforelse
        </ul>
        <button type="button" class="secondary" wire:click="$set('openId', '')">Fermer</button>
    </section>
