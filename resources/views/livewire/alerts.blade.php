@use('App\Enums\AlertType')
@use('App\Finance\Money')

<div>
    <h1>Alertes</h1>

    <x-result :message="$notice" :error="$errors->first('alerts')" />

    <p class="hint">
        Ce que la détection a relevé dans vos opérations et vous propose de vérifier : chaque alerte est une question, jamais une certitude,
        et jamais le signe d'une fraude ou d'une erreur. Elles ne quittent pas l'application : ni courriel, ni message.
    </p>

    <nav class="tabs" aria-label="Afficher">
        <a href="{{ route('alerts') }}" wire:click.prevent="$set('state', '')" @if ($this->state !== 'all') aria-current="page" @endif>Les alertes à traiter ({{ $open }})</a>
        <a href="{{ route('alerts', ['etat' => 'all']) }}" wire:click.prevent="$set('state', 'all')" @if ($this->state === 'all') aria-current="page" @endif>Toutes les alertes, traitées comprises</a>
    </nav>

    @php($groups = $alerts->partition(fn ($alert) => $alert->state->value === 'open'))
    <section class="card follow">
        <div class="card-head">
            <h2>À traiter ({{ $open }})</h2>
        </div>
        @if ($groups[0]->isEmpty())
            <p class="hint">Aucune alerte à traiter.</p>
        @else
            @php($group = $groups[0])
                <x-table class="plain compact" label="Alertes à traiter">
                    <thead>
                        <tr><th>Date</th><th>Nature et compte</th><th>Explication</th><th class="amount">Montant</th><th>État</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                    @foreach ($group as $alert)
                        @php($about = match (true) {
                            $alert->transaction !== null => ['compte' => $alert->account_id, 'libelle' => $alert->transaction->label_key, 'du' => $alert->occurred_on->toDateString(), 'au' => $alert->occurred_on->toDateString()],
                            $alert->recurrence !== null => ['compte' => $alert->account_id, 'libelle' => $alert->recurrence->label_key],
                            $alert->category_id !== null => ['compte' => $alert->account_id, 'categorie' => $alert->category_id, 'type' => 'expense', 'du' => $alert->occurred_on->startOfMonth()->toDateString(), 'au' => $alert->occurred_on->toDateString()],
                            default => ['compte' => $alert->account_id],
                        })
                        <tr wire:key="alert-{{ $alert->id }}">
                            <td class="nowrap">{{ $alert->occurred_on->format('d/m/Y') }}</td>
                            <td class="lead">{{ $alert->type->label() }}<br><span class="hint">{{ $alert->account->name }}</span></td>
                            <td class="whole">
                                @if ($alert->type === AlertType::UnusualPayment && $alert->transaction) « {{ $alert->transaction->label }} » : @endif
                                @if ($alert->type === AlertType::CategoryIncrease) « {{ $alert->category?->path() ?? 'Catégorie' }} » : @endif
                                {{ $alert->explanation() }}
                                <br><a href="{{ route('transactions', $about) }}">Voir les opérations concernées</a>
                            </td>
                            <td class="amount key">{{ Money::format(abs($alert->amount_cents)) }}</td>
                            <td>
                                <span @class(['badge', 'warning' => $alert->state->value === 'open'])>{{ $alert->state->label() }}</span>
                                @if ($alert->decided_at) <br><span class="hint">{{ $alert->decider?->name }}, {{ $alert->decided_at->setTimezone(config('app.timezone'))->format('d/m/Y') }}</span> @endif
                            </td>
                            <td class="actions">
                                @if ($alert->state->value === 'open')
                                    @switch($alert->type)
                                        @case(AlertType::Recurrence)
                                        @case(AlertType::Subscription)
                                            <a href="{{ route('recurrences') }}" aria-label="Décider dans « Charges et abonnements »">Décider</a>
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
                </x-table>
        @endif
    </section>

    @if ($this->state === 'all')
        <section class="card follow">
            <h2>Historique</h2>
            @if ($groups[1]->isEmpty())
                <p class="hint">{{ $alerts->isEmpty() ? 'Aucune alerte.' : 'Aucune alerte traitée.' }}</p>
            @else
                @php($group = $groups[1])
                <x-table class="plain compact" label="Alertes traitées">
                    <thead>
                        <tr><th>Date</th><th>Nature et compte</th><th>Explication</th><th class="amount">Montant</th><th>État</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                    @foreach ($group as $alert)
                        @php($about = match (true) {
                            $alert->transaction !== null => ['compte' => $alert->account_id, 'libelle' => $alert->transaction->label_key, 'du' => $alert->occurred_on->toDateString(), 'au' => $alert->occurred_on->toDateString()],
                            $alert->recurrence !== null => ['compte' => $alert->account_id, 'libelle' => $alert->recurrence->label_key],
                            $alert->category_id !== null => ['compte' => $alert->account_id, 'categorie' => $alert->category_id, 'type' => 'expense', 'du' => $alert->occurred_on->startOfMonth()->toDateString(), 'au' => $alert->occurred_on->toDateString()],
                            default => ['compte' => $alert->account_id],
                        })
                        <tr wire:key="alert-{{ $alert->id }}">
                            <td class="nowrap">{{ $alert->occurred_on->format('d/m/Y') }}</td>
                            <td class="lead">{{ $alert->type->label() }}<br><span class="hint">{{ $alert->account->name }}</span></td>
                            <td class="whole">
                                @if ($alert->type === AlertType::UnusualPayment && $alert->transaction) « {{ $alert->transaction->label }} » : @endif
                                @if ($alert->type === AlertType::CategoryIncrease) « {{ $alert->category?->path() ?? 'Catégorie' }} » : @endif
                                {{ $alert->explanation() }}
                                <br><a href="{{ route('transactions', $about) }}">Voir les opérations concernées</a>
                            </td>
                            <td class="amount key">{{ Money::format(abs($alert->amount_cents)) }}</td>
                            <td>
                                <span @class(['badge', 'warning' => $alert->state->value === 'open'])>{{ $alert->state->label() }}</span>
                                @if ($alert->decided_at) <br><span class="hint">{{ $alert->decider?->name }}, {{ $alert->decided_at->setTimezone(config('app.timezone'))->format('d/m/Y') }}</span> @endif
                            </td>
                            <td class="actions">
                                @if ($alert->state->value === 'open')
                                    @switch($alert->type)
                                        @case(AlertType::Recurrence)
                                        @case(AlertType::Subscription)
                                            <a href="{{ route('recurrences') }}" aria-label="Décider dans « Charges et abonnements »">Décider</a>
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
                </x-table>
            @endif
        </section>
    @endif
</div>
