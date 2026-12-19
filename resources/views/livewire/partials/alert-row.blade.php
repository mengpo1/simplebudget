@use('App\Enums\AlertType')
@use('App\Finance\Money')
{{-- One alert: when, what, why, how much, where it stands, and what can be done with it while it is open. --}}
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
            {{-- The answers to the question the alert asks stay at hand; the rarer actions, when there are two or more,
                 are behind « Autres actions » (REC-007); a single one stays on the row. --}}
            @php($menu = 'actions-alert-'.$alert->id)
            @php($grouped = in_array($alert->type, [AlertType::Recurrence, AlertType::Subscription, AlertType::UnusualPayment], true))
            @switch($alert->type)
                @case(AlertType::Recurrence)
                @case(AlertType::Subscription)
                    <a href="{{ route('recurrences') }}" aria-label="Décider dans « Charges et abonnements »">Décider</a>
                    @break
                @case(AlertType::PriceIncrease)
                    <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'confirmed')">C'est une hausse</button>
                    <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'rejected')">Ce n'en est pas une</button>
                    @break
                @default
                    <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'confirmed')">{{ $alert->type === AlertType::UnusualPayment ? 'Inhabituelle, en effet' : 'En effet' }}</button>
                    <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'rejected')">Rien d'inhabituel</button>
            @endswitch
            @if ($grouped)
                <x-actions-menu :id="$menu" :name="$alert->type->label().' du '.$alert->occurred_on->format('d/m/Y')">
                    @if ($alert->type === AlertType::UnusualPayment)
                        <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="exceptional('{{ $alert->id }}')"><x-icon name="tag" />Dépense exceptionnelle</button>
                    @else
                        <button type="button" class="danger" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="decide('{{ $alert->id }}', 'rejected')"><x-icon name="x" />Refuser</button>
                    @endif
                    <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="decide('{{ $alert->id }}', 'handled')"><x-icon name="check" />Vu</button>
                </x-actions-menu>
            @else
                <button type="button" class="link" wire:click="decide('{{ $alert->id }}', 'handled')">Vu</button>
            @endif
        @endif
    </td>
</tr>
