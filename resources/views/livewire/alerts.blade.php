@use('App\Enums\AlertType')
@use('App\Finance\Money')

<div>
    <h1>Alertes</h1>

    @if ($notice)
        <p class="notice" role="status">{{ $notice }}</p>
    @endif
    @error('alerts') <p class="error" role="alert">{{ $message }}</p> @enderror

    <p class="hint">
        Ce que la détection a relevé dans vos opérations et vous propose de vérifier : chaque alerte est une question, jamais une certitude,
        et jamais le signe d'une fraude ou d'une erreur. Elles ne quittent pas l'application : ni courriel, ni message.
    </p>

    <section class="card">
        <div class="row">
            <div>
                <label for="alert-state">Afficher</label>
                <select id="alert-state" wire:model.live="state">
                    <option value="">Les alertes à traiter ({{ $open }})</option>
                    <option value="all">Toutes les alertes, traitées comprises</option>
                </select>
            </div>
        </div>

        @if ($alerts->isEmpty())
            <p class="hint">{{ $this->state === 'all' ? 'Aucune alerte.' : 'Aucune alerte à traiter.' }}</p>
        @else
            <table class="plain">
                <thead>
                    <tr><th>Date</th><th>Nature</th><th>Explication</th><th class="amount">Montant</th><th>État</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    @foreach ($alerts as $alert)
                        @php($about = match (true) {
                            $alert->transaction !== null => ['compte' => $alert->account_id, 'libelle' => $alert->transaction->label_key, 'du' => $alert->occurred_on->toDateString(), 'au' => $alert->occurred_on->toDateString()],
                            $alert->recurrence !== null => ['compte' => $alert->account_id, 'libelle' => $alert->recurrence->label_key],
                            $alert->category_id !== null => ['compte' => $alert->account_id, 'categorie' => $alert->category_id, 'type' => 'expense', 'du' => $alert->occurred_on->startOfMonth()->toDateString(), 'au' => $alert->occurred_on->toDateString()],
                            default => ['compte' => $alert->account_id],
                        })
                        <tr wire:key="alert-{{ $alert->id }}">
                            <td>{{ $alert->occurred_on->format('d/m/Y') }}</td>
                            <td>{{ $alert->type->label() }}<br><span class="hint">{{ $alert->account->name }}</span></td>
                            <td>
                                @if ($alert->type === AlertType::UnusualPayment && $alert->transaction) « {{ $alert->transaction->label }} » : @endif
                                @if ($alert->type === AlertType::CategoryIncrease) « {{ $alert->category?->path() ?? 'Catégorie' }} » : @endif
                                {{ $alert->explanation() }}
                                <br><a href="{{ route('transactions', $about) }}">Voir les opérations concernées</a>
                            </td>
                            <td class="amount">{{ Money::format(abs($alert->amount_cents)) }}</td>
                            <td>
                                {{ $alert->state->label() }}
                                @if ($alert->decided_at) <br><span class="hint">{{ $alert->decider?->name }}, {{ $alert->decided_at->setTimezone(config('app.timezone'))->format('d/m/Y') }}</span> @endif
                            </td>
                            <td class="actions">
                                @if ($alert->state->value === 'open')
                                    @switch($alert->type)
                                        @case(AlertType::Recurrence)
                                        @case(AlertType::Subscription)
                                            <a href="{{ route('recurrences') }}">Décider dans « Charges et abonnements »</a>
                                            <button type="button" class="link danger" wire:click="decide('{{ $alert->id }}', 'rejected')">Refuser</button>
                                            @break
                                        @case(AlertType::PriceIncrease)
                                            <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'confirmed')">C'est une hausse</button>
                                            <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'rejected')">Ce n'en est pas une</button>
                                            @break
                                        @case(AlertType::UnusualPayment)
                                            <button type="button" class="link" wire:click="exceptional('{{ $alert->id }}')">Dépense exceptionnelle</button>
                                            <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'confirmed')">Inhabituelle, en effet</button>
                                            <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'rejected')">Rien d'inhabituel</button>
                                            @break
                                        @default
                                            <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'confirmed')">En effet</button>
                                            <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'rejected')">Rien d'inhabituel</button>
                                    @endswitch
                                    <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'handled')">Vu</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>
</div>
