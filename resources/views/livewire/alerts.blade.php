@use('App\Enums\AlertType')
@use('App\Finance\Money')

<div>
    <div class="with-info">
        <h1>Alertes</h1>
        <x-info label="Alertes">
            Ce que la détection a relevé dans vos opérations et vous propose de vérifier. Une alerte n'est jamais le signe d'une fraude
            ou d'une erreur. Elles ne quittent pas l'application : ni courriel, ni message.
        </x-info>
    </div>
    <p class="hint">Chaque alerte est une question, jamais une certitude.</p>

    <x-result :message="$notice" :error="$errors->first('alerts')" />

    <div class="tabs" role="group" aria-label="Afficher">
        <button type="button" wire:click="$set('state', '')" aria-pressed="{{ $this->state !== 'all' ? 'true' : 'false' }}">Les alertes à traiter ({{ $open }})</button>
        <button type="button" wire:click="$set('state', 'all')" aria-pressed="{{ $this->state === 'all' ? 'true' : 'false' }}">Toutes les alertes, traitées comprises</button>
    </div>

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
                        @include('livewire.partials.alert-row')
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
                        @include('livewire.partials.alert-row')
                    @endforeach
                    </tbody>
                </x-table>
            @endif
        </section>
    @endif
</div>
