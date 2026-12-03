@use('App\Finance\Money')
@use('App\Livewire\Health')

<div>
    <h1>Santé et remboursements</h1>

    @if ($notice)
        <p class="notice" role="status">{{ $notice }}</p>
    @endif
    @error('health') <p class="error" role="alert">{{ $message }}</p> @enderror

    <p class="hint">
        Rapprocher un remboursement d'une dépense de santé relie deux opérations déjà présentes : aucune opération n'est créée,
        et les dates ne sont pas modifiées, pas plus que les montants.
        Le remboursement reste compté le mois où il est encaissé ; le reste à charge se lit ici, dépense par dépense.
    </p>

    @if ($visible->isEmpty())
        <p class="card">Aucun compte à suivre. <a href="{{ route('accounts') }}">Créer un compte</a></p>
    @else
        <section class="card">
            <div class="row">
                <div>
                    <label for="health-period">Dépenses payées sur</label>
                    <select id="health-period" wire:model.live="period">
                        @foreach (Health::PERIODS as $value => $name)
                            <option value="{{ $value }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($this->period === 'custom')
                    <div>
                        <label for="health-from">Du</label>
                        <input id="health-from" type="date" wire:model.live="from">
                    </div>
                    <div>
                        <label for="health-to">Au</label>
                        <input id="health-to" type="date" wire:model.live="to">
                    </div>
                @endif
            </div>
            @error('period') <p class="error" role="alert">{{ $message }}</p> @enderror
            @include('livewire.partials.perimeter', ['listed' => $visible])
        </section>

        @if ($span === null)
            <p class="card">Choisissez le premier et le dernier jour de la période.</p>
        @else
            <h2>{{ Str::ucfirst($span->label()) }}</h2>

            <div class="tiles">
                <div class="tile">
                    <p class="label">Dépenses de santé payées</p>
                    <p class="value">{{ Money::format($totals['paid']) }}</p>
                    <p class="hint">{{ count($rows) }} dépense(s) classée(s) en Santé, payée(s) sur la période.</p>
                </div>
                <div class="tile">
                    <p class="label">Remboursements reçus</p>
                    <p class="value">{{ Money::format($totals['refunded']) }}</p>
                    <p class="hint">
                        Imputés à ces dépenses, quel que soit le mois où ils ont été encaissés.
                        @if ($totals['excess'] > 0) Dont {{ Money::format($totals['excess']) }} au-delà des dépenses : à vérifier. @endif
                    </p>
                </div>
                <div class="tile">
                    <p class="label">Reste à charge actuel</p>
                    <p class="value">{{ Money::format($totals['remaining']) }}</p>
                    <p class="hint">Ce que ces dépenses ont coûté une fois les remboursements reçus déduits.</p>
                </div>
                <div class="tile">
                    <p class="label">Remboursements attendus</p>
                    <p class="value">{{ Money::format($totals['expected']) }}</p>
                    <p class="hint">Ce que vous avez noté attendre encore : ni une recette, ni une certitude.</p>
                </div>
                <div class="tile">
                    <p class="label">Suivis terminés</p>
                    <p class="value">{{ $totals['closed_count'] }}</p>
                    <p class="hint">Reste à charge définitif de ces dépenses : {{ Money::format($totals['closed_remaining']) }}.</p>
                </div>
            </div>

            <section class="card">
                <h2>Dépenses de santé</h2>
                <p class="hint">Les cotisations de mutuelle sont des primes d'assurance, pas des soins : elles ne sont pas suivies ici, et restent des dépenses de santé dans les analyses.</p>
                @if ($rows === [])
                    <p class="hint">
                        Aucune dépense classée en Santé sur cette période. Une dépense apparaît ici dès qu'elle est classée en Santé dans les
                        <a href="{{ route('transactions') }}">transactions</a>.
                    </p>
                @else
                    <div class="scroll"><table class="plain">
                        <thead>
                            <tr>
                                <th>Date</th><th>Libellé</th><th>Compte</th>
                                <th class="amount">Payé</th><th class="amount">Remboursé</th><th class="amount">Attendu</th><th class="amount">Reste à charge</th>
                                <th>État</th><th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php($line = $row['line'])
                                <tr wire:key="expense-{{ $line->id }}">
                                    <td>{{ $line->booked_on->format('d/m/Y') }}</td>
                                    <td>{{ $line->label }}<br><span class="hint">{{ $line->category?->path() }}</span></td>
                                    <td>{{ $line->account->name }}</td>
                                    <td class="amount">{{ Money::format($row['paid']) }}</td>
                                    <td class="amount">{{ Money::format($row['refunded']) }}</td>
                                    <td class="amount">{{ $row['expected'] === null ? '—' : Money::format($row['expected']) }}</td>
                                    <td class="amount">{{ Money::format($row['remaining']) }}</td>
                                    <td>
                                        {{ match ($row['state']) { 'closed' => 'suivi terminé', 'none' => 'non remboursée', 'partial' => 'partiellement remboursée', default => 'remboursée' } }}
                                        @if ($row['excess'] > 0)
                                            <br><span class="error">remboursements supérieurs à la dépense de {{ Money::format($row['excess']) }} : à vérifier</span>
                                        @endif
                                    </td>
                                    <td class="actions">
                                        <button type="button" class="link" wire:click="open('{{ $line->id }}')">{{ $open && $open['line']->id === $line->id ? 'Fermer' : 'Remboursements' }}</button>
                                        @if ($row['closed'])
                                            <button type="button" class="link" wire:click="reopen('{{ $line->id }}')">Rouvrir le suivi</button>
                                        @else
                                            <button type="button" class="link" wire:click="close('{{ $line->id }}')">Terminer le suivi</button>
                                        @endif
                                        <a href="{{ route('transactions', ['compte' => $line->account_id, 'libelle' => $line->label_key, 'du' => $line->booked_on->toDateString(), 'au' => $line->booked_on->toDateString()]) }}">Voir l'opération</a>
                                    </td>
                                </tr>
                                @if ($open && $open['line']->id === $line->id)
                                    <tr wire:key="open-{{ $line->id }}">
                                        <td colspan="9">
                                            <div class="card">
                                                <h3>Remboursements de « {{ $line->label }} »</h3>
                                                @if ($relations === [])
                                                    <p class="hint">Aucun remboursement n'est imputé à cette dépense.</p>
                                                @else
                                                    <table class="plain">
                                                        <thead><tr><th>Remboursement</th><th>Organisme</th><th class="amount">Imputé</th><th>Par</th><th>État</th><th>Actions</th></tr></thead>
                                                        <tbody>
                                                            @foreach ($relations as $entry)
                                                                @php($relation = $entry['relation'])
                                                                <tr wire:key="relation-{{ $relation->id }}">
                                                                    <td>
                                                                        {{ $relation->refund->booked_on->format('d/m/Y') }} — {{ $relation->refund->label }}
                                                                        <br><span class="hint">{{ $relation->refund->account->name }} · reçu {{ Money::format($relation->refund->amount_cents) }}</span>
                                                                    </td>
                                                                    <td>
                                                                        @if ($relation->undone_at === null && ! $relation->refund->trashed())
                                                                            <select wire:change="setPayer('{{ $relation->refund_id }}', $event.target.value)" aria-label="Organisme du remboursement {{ $relation->refund->label }}">
                                                                                <option value="" @selected($entry['payer'] === null)>Non précisé</option>
                                                                                @foreach ($payers as $payer)
                                                                                    <option value="{{ $payer->value }}" @selected($entry['payer'] === $payer)>{{ $payer->label() }}</option>
                                                                                @endforeach
                                                                            </select>
                                                                        @else
                                                                            {{ $entry['payer'] === null ? '—' : $entry['payer']->label() }}
                                                                        @endif
                                                                    </td>
                                                                    <td class="amount">{{ Money::format($relation->amount_cents) }}</td>
                                                                    <td>{{ $relation->author?->name }}<br><span class="hint">{{ $relation->created_at->setTimezone(config('app.timezone'))->format('d/m/Y') }}</span></td>
                                                                    <td>
                                                                        @if ($relation->undone_at !== null)
                                                                            {{-- Undone by nobody: a change of household untied what nobody could reach any more (AD-024). --}}
                                                                            défait le {{ $relation->undone_at->setTimezone(config('app.timezone'))->format('d/m/Y') }} {{ $relation->undone_by === null ? 'lors d\'un changement de foyer' : 'par '.$relation->undoer?->name }}
                                                                        @elseif ($entry['counts'])
                                                                            compté
                                                                        @else
                                                                            <span class="error">non compté : le remboursement est supprimé, classé hors Santé ou n'est plus une somme reçue ordinaire — défaire pour libérer</span>
                                                                        @endif
                                                                    </td>
                                                                    <td class="actions">
                                                                        @if ($relation->undone_at === null)
                                                                            <button type="button" class="link danger" wire:click="undo('{{ $relation->id }}')" wire:confirm="Défaire ce rapprochement ? Les deux opérations restent telles quelles.">Défaire</button>
                                                                        @endif
                                                                    </td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                @endif

                                                <form wire:submit="attachChosen">
                                                    <div class="row">
                                                        <div class="wide">
                                                            <label for="health-refund">Rattacher un remboursement</label>
                                                            <select id="health-refund" wire:model.live="form.refund">
                                                                <option value="">Choisir…</option>
                                                                @foreach ($choices as $choice)
                                                                    <option value="{{ $choice['line']->id }}">
                                                                        {{ $choice['line']->booked_on->format('d/m/Y') }} — {{ $choice['line']->label }} ({{ $choice['line']->account->name }}) —
                                                                        {{ $choice['already'] > 0 ? 'déjà imputé '.Money::format($choice['already']).', au plus '.Money::format($choice['most']) : 'au plus '.Money::format($choice['most']) }}{{ $choice['classified'] === 'health' ? '' : ' — sera classée en Santé au rattachement' }}
                                                                    </option>
                                                                @endforeach
                                                            </select>
                                                        </div>
                                                        <div>
                                                            <label for="health-amount">Montant imputé</label>
                                                            <input id="health-amount" type="text" inputmode="decimal" wire:model="form.amount" placeholder="12,50">
                                                        </div>
                                                        <button type="submit">Rattacher</button>
                                                    </div>
                                                    <p class="hint">
                                                        @if ($choices === [])
                                                            Aucun remboursement disponible pour cette dépense. Une somme reçue se propose ici quand son libellé désigne l'assurance maladie
                                                            ou une mutuelle, ou une fois classée en Santé dans les <a href="{{ route('transactions') }}">transactions</a>.
                                                        @else
                                                            Le montant proposé est le plus petit de ce qui reste du remboursement et de la dépense. Pour un remboursement déjà
                                                            imputé à cette dépense, le montant saisi remplace l'ancien.
                                                        @endif
                                                    </p>
                                                </form>

                                                <form wire:submit="expect('{{ $line->id }}')">
                                                    <div class="row">
                                                        <div>
                                                            <label for="health-expected">Remboursement encore attendu</label>
                                                            <input id="health-expected" type="text" inputmode="decimal" wire:model="form.expected" placeholder="{{ $row['expected'] === null ? 'aucun' : str_replace("\u{00A0}€", '', Money::format($row['expected'])) }}">
                                                        </div>
                                                        <button type="submit" class="secondary">Noter</button>
                                                    </div>
                                                    <p class="hint">
                                                        Facultatif, et saisi par vous : un attendu n'est ni une recette, ni une créance, ni une opération. Laissez vide pour le retirer.
                                                        Aucun taux de remboursement n'est calculé.
                                                    </p>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table></div>
                @endif
            </section>
        @endif

        @if ($span !== null)
            <section class="card">
                <h2>Remboursements à rattacher</h2>
                <p class="hint">
                    Les sommes reçues classées en Santé, celles auxquelles un organisme est donné, et celles que personne n'a classées dont le libellé
                    désigne l'assurance maladie ou une mutuelle — tant qu'une part n'est imputée à aucune dépense, quelle que soit la période.
                    Une proposition n'est jamais appliquée seule : c'est vous qui dites qu'une somme reçue est un remboursement, en la rattachant.
                </p>
                @if ($refunds === [])
                    <p class="hint">Aucun remboursement n'attend. Une somme reçue d'un autre organisme apparaît ici une fois classée en Santé dans les <a href="{{ route('transactions') }}">transactions</a>.</p>
                @else
                    <div class="scroll"><table class="plain">
                        <thead>
                            <tr><th>Date</th><th>Libellé</th><th>Compte</th><th>Organisme</th><th class="amount">Reçu</th><th class="amount">Non imputé</th><th>Proposition</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($refunds as $refund)
                                @php($line = $refund['line'])
                                <tr wire:key="refund-{{ $line->id }}">
                                    <td>{{ $line->booked_on->format('d/m/Y') }}</td>
                                    <td>
                                        {{ $line->label }}
                                        @if ($refund['classified'] !== 'health')
                                            <br><span class="hint">{{ $refund['classified'] === 'none' ? 'non classée' : 'classée hors Santé' }} — sera classée en Santé au rattachement</span>
                                        @endif
                                        <br><a href="{{ route('transactions', ['compte' => $line->account_id, 'libelle' => $line->label_key, 'du' => $line->booked_on->toDateString(), 'au' => $line->booked_on->toDateString()]) }}">Voir l'opération</a>
                                    </td>
                                    <td>{{ $line->account->name }}</td>
                                    <td>
                                        <select wire:change="setPayer('{{ $line->id }}', $event.target.value)" aria-label="Organisme du remboursement {{ $line->label }}">
                                            <option value="" @selected($refund['payer'] === null)>Non précisé{{ $refund['payer'] === null ? ' — sans doute : '.$refund['guess']->label() : '' }}</option>
                                            @foreach ($payers as $payer)
                                                <option value="{{ $payer->value }}" @selected($refund['payer'] === $payer)>{{ $payer->label() }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td class="amount">{{ Money::format($line->amount_cents) }}</td>
                                    <td class="amount">{{ Money::format($refund['available']) }}</td>
                                    <td>
                                        @if ($refund['proposal'])
                                            @php($proposed = $refund['proposal'])
                                            « {{ $proposed['line']->label }} » du {{ $proposed['line']->booked_on->format('d/m/Y') }} ({{ $proposed['line']->account->name }}),
                                            reste à charge {{ Money::format($proposed['remaining']) }}
                                            <span class="hint">· {{ $proposed['exact'] ? 'montant identique' : 'seule dépense compatible' }}</span>
                                            <br><button type="button" class="link" wire:click="attach('{{ $proposed['line']->id }}', '{{ $line->id }}', '{{ str_replace("\u{00A0}€", '', Money::format($proposed['amount'])) }}')">Rattacher {{ Money::format($proposed['amount']) }}</button>
                                        @elseif (! $refund['pending'])
                                            <span class="unknown">—</span>
                                        @elseif ($refund['candidates'] === 0)
                                            <span class="hint">Aucune dépense compatible dans les 180 jours précédents.</span>
                                        @else
                                            <span class="hint">{{ $refund['candidates'] }} dépenses compatibles : à choisir, depuis la dépense concernée.</span>
                                        @endif
                                        @foreach ($refund['stale'] as $entry)
                                            @php($stale = $entry['relation'])
                                            <br><span class="error">{{ Money::format($stale->amount_cents) }} imputés à « {{ $stale->expense->label }} » du {{ $stale->expense->booked_on->format('d/m/Y') }} :
                                                {{ $entry['lost'] === 'expense' ? 'dépense supprimée ou reclassée' : 'cette somme n\'est plus classée en Santé, elle ne compte plus comme remboursement' }} — défaire pour libérer.</span>
                                            <button type="button" class="link danger" wire:click="undo('{{ $stale->id }}')">Défaire</button>
                                        @endforeach
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @endif
            </section>
        @endif
    @endif
</div>
