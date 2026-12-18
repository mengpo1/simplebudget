@use('App\Finance\Money')
@use('App\Livewire\Health')

{{-- Health and refunds (DESIGN.md §4.5, §10.7): first the refunds that wait — those a click attaches at the head —,
     then the period and its five figures, then the expenses, the most recent first. A long list shows its first rows and
     the rest on demand: nothing is left out of a figure, and the expense that is open is always shown. --}}
<div>
    <h1>Santé et remboursements</h1>

    <x-result :message="$notice" :error="$errors->first('health')" :href="$noticeHref" :more="$noticeMore" />

    @if ($visible->isEmpty())
        <p class="card">Aucun compte à suivre. <a href="{{ route('accounts') }}">Créer un compte</a></p>
    @else
        @if ($span !== null)
            {{-- What is to undo comes first, then what a click attaches; the order of the rest is kept (the most recent first). --}}
            @php($waiting = collect($refunds)->sortBy(fn (array $refund) => $refund['stale'] !== [] ? 0 : ($refund['proposal'] === null ? 2 : 1))->values())
            @php($pending = $waiting->where('pending', true)->count())
            {{-- Five at first — but an imputation that no longer holds is a warning, never cut short: all of them are shown (UX07-C02). --}}
            @php($staleCount = $waiting->filter(fn (array $refund) => $refund['stale'] !== [])->count())
            @php($shownRefunds = $allRefunds ? $waiting : $waiting->take(max(Health::FIRST_REFUNDS, $staleCount)))
            <section class="card follow">
                <div class="card-head">
                    <h2>Remboursements à associer</h2>
                    <x-info label="Remboursements à associer">
                        Les sommes reçues classées en Santé, celles auxquelles un organisme est donné, et celles que personne n'a classées dont le libellé
                        désigne l'assurance maladie ou une mutuelle — tant qu'une part n'est associée à aucune dépense, quelle que soit la période.
                        Une proposition n'est jamais appliquée seule : c'est vous qui dites qu'une somme reçue est un remboursement, en l'associant à une dépense.
                        Associer relie deux opérations déjà présentes : aucune n'est créée, et ni leurs dates ni leurs montants ne changent.
                    </x-info>
                    @if ($pending > 0)
                        <span class="badge warning">{{ $pending }} en attente</span>
                    @endif
                </div>
                @if ($waiting->isEmpty())
                    <p class="hint">Aucun remboursement n'attend. Une somme reçue d'un autre organisme apparaît ici une fois classée en Santé dans les <a href="{{ route('transactions') }}">opérations</a>.</p>
                @else
                    <x-table class="plain compact" label="Remboursements à associer">
                        <thead>
                            <tr><th>Date</th><th>Libellé et compte</th><th>Organisme</th><th class="amount">Reçu</th><th class="amount">Montant restant à associer</th><th>Proposition</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($shownRefunds as $refund)
                                @php($line = $refund['line'])
                                <tr wire:key="refund-{{ $line->id }}">
                                    <td class="nowrap">{{ $line->booked_on->format('d/m/Y') }}</td>
                                    <td class="lead">
                                        {{ $line->label }}
                                        @if ($refund['classified'] !== 'health')
                                            <br><span class="hint">{{ $refund['classified'] === 'none' ? 'non classée' : 'classée hors Santé' }} — sera classée en Santé une fois associée</span>
                                        @endif
                                        <br><span class="hint">{{ $line->account->name }} ·</span> <a href="{{ route('transactions', ['compte' => $line->account_id, 'libelle' => $line->label_key, 'du' => $line->booked_on->toDateString(), 'au' => $line->booked_on->toDateString()]) }}">Voir l'opération</a>
                                    </td>
                                    <td class="whole">
                                        <select wire:change="setPayer('{{ $line->id }}', $event.target.value)" aria-label="Organisme du remboursement {{ $line->label }}">
                                            <option value="" @selected($refund['payer'] === null)>Non précisé{{ $refund['payer'] === null ? ' — sans doute : '.$refund['guess']->label() : '' }}</option>
                                            @foreach ($payers as $payer)
                                                <option value="{{ $payer->value }}" @selected($refund['payer'] === $payer)>{{ $payer->label() }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td class="amount">{{ Money::format($line->amount_cents) }}</td>
                                    <td class="amount key">{{ Money::format($refund['available']) }}</td>
                                    <td class="whole">
                                        @if ($refund['proposal'])
                                            @php($proposed = $refund['proposal'])
                                            « {{ $proposed['line']->label }} » du {{ $proposed['line']->booked_on->format('d/m/Y') }} ({{ $proposed['line']->account->name }}),
                                            reste à charge {{ Money::format($proposed['remaining']) }}
                                            <span class="hint">· {{ $proposed['exact'] ? 'montant identique' : 'seule dépense compatible' }}</span>
                                            <br><button type="button" class="decide" wire:click="attach('{{ $proposed['line']->id }}', '{{ $line->id }}', '{{ str_replace("\u{00A0}€", '', Money::format($proposed['amount'])) }}')">Associer {{ Money::format($proposed['amount']) }} à cette dépense</button>
                                        @elseif (! $refund['pending'])
                                            <span class="unknown">—</span>
                                        @elseif ($refund['candidates'] === 0)
                                            <span class="hint">Aucune dépense compatible dans les 180 jours précédents.</span>
                                        @else
                                            <span class="hint">{{ $refund['candidates'] }} dépenses compatibles : à choisir, depuis la dépense concernée.</span>
                                        @endif
                                        @foreach ($refund['stale'] as $entry)
                                            @php($stale = $entry['relation'])
                                            <br><span class="error">{{ Money::format($stale->amount_cents) }} associés à « {{ $stale->expense->label }} » du {{ $stale->expense->booked_on->format('d/m/Y') }} :
                                                {{ $entry['lost'] === 'expense' ? 'dépense supprimée ou reclassée' : 'cette somme n\'est plus classée en Santé, elle ne compte plus comme remboursement' }} — dissocier pour libérer.</span>
                                            <br><button type="button" class="secondary unlink" wire:click="undo('{{ $stale->id }}')">Dissocier le remboursement</button>
                                        @endforeach
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-table>
                    @if ($waiting->count() > $shownRefunds->count())
                        <button type="button" class="secondary show-all" wire:click="$set('allRefunds', true)">Afficher les {{ $waiting->count() - $shownRefunds->count() }} autres remboursements à associer</button>
                    @endif
                @endif
            </section>
        @endif

        <div class="dash-head">
            <h2>{{ $span === null ? 'Période personnalisée' : Str::ucfirst($span->label()) }}</h2>
            <details class="dash-choose" wire:ignore.self @if ($span === null || $chosen !== null || $this->period !== 'this-year') open @endif>
                <summary>Période et comptes</summary>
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
                @include('livewire.partials.perimeter', ['listed' => $visible])
            </details>
        </div>
        @error('period') <p class="error" role="alert">{{ $message }}</p> @enderror

        @if ($span === null)
            <p class="card">Choisissez le premier et le dernier jour de la période.</p>
        @else
            <div class="tiles five">
                <div class="tile">
                    <p class="label">Dépenses de santé payées <x-info label="Dépenses de santé payées">Les dépenses classées en Santé, payées sur la période et les comptes choisis, listées plus bas.</x-info></p>
                    <p class="value">{{ Money::format($totals['paid']) }}</p>
                    <p class="hint">{{ count($rows) }} dépense(s)</p>
                </div>
                <div class="tile">
                    <p class="label">Remboursements reçus <x-info label="Remboursements reçus">Associés à ces dépenses, quel que soit le mois où ils ont été encaissés. Dans les analyses, un remboursement compte le mois où il est encaissé.</x-info></p>
                    <p class="value">{{ Money::format($totals['refunded']) }}</p>
                    @if ($totals['excess'] > 0)
                        <p class="hint error">Dont {{ Money::format($totals['excess']) }} au-delà des dépenses : à vérifier.</p>
                    @endif
                </div>
                <div class="tile">
                    <p class="label">Reste à charge actuel <x-info label="Reste à charge actuel">Ce que ces dépenses ont coûté une fois les remboursements reçus déduits. Il se lit aussi dépense par dépense, plus bas.</x-info></p>
                    <p class="value">{{ Money::format($totals['remaining']) }}</p>
                </div>
                <div class="tile">
                    <p class="label">Remboursements attendus <x-info label="Remboursements attendus">Ce que vous avez noté attendre encore, dépense par dépense, pour les dépenses de la période.</x-info></p>
                    <p class="value">{{ Money::format($totals['expected']) }}</p>
                    <p class="hint">Noté par vous : ni une recette, ni une certitude.</p>
                </div>
                <div class="tile">
                    <p class="label">Suivis terminés <x-info label="Suivis terminés">Les dépenses dont vous avez terminé le suivi : plus aucun remboursement n'en est attendu. Un suivi se rouvre à tout moment.</x-info></p>
                    <p class="value">{{ $totals['closed_count'] }}</p>
                    <p class="hint">Reste à charge définitif : {{ Money::format($totals['closed_remaining']) }}</p>
                </div>
            </div>

            <section class="card follow">
                <div class="card-head">
                    <h2>Dépenses de santé</h2>
                    <x-info label="Dépenses de santé">Les cotisations de mutuelle sont des primes d'assurance, pas des soins : elles ne sont pas suivies ici, et restent des dépenses de santé dans les analyses.</x-info>
                </div>
                @if ($rows === [])
                    <p class="hint">
                        Aucune dépense classée en Santé sur cette période. Une dépense apparaît ici dès qu'elle est classée en Santé dans les
                        <a href="{{ route('transactions') }}">opérations</a>.
                    </p>
                @else
                    {{-- The first rows, or all of them once asked for — or once the expense that is open is further down; an expense
                         refunded beyond what it cost, or with a refund that counts nowhere, is always shown, with what is to check. --}}
                    @php($openAt = $open === null ? null : collect($rows)->search(fn (array $row) => $row['line']->id === $open['line']->id))
                    @php($shownRows = $allExpenses || ($openAt !== null && $openAt >= Health::FIRST_EXPENSES) ? $rows : array_values(array_filter($rows, fn (array $row, int $at) => $at < Health::FIRST_EXPENSES || $row['excess'] > 0 || $row['uncounted'] > 0, ARRAY_FILTER_USE_BOTH)))
                    <x-table class="plain compact" label="Dépenses de santé">
                        <thead>
                            <tr>
                                <th>Date</th><th>Libellé, catégorie et compte</th>
                                <th class="amount">Payé</th><th class="amount">Remboursé</th><th class="amount">Attendu</th><th class="amount">Reste à charge</th>
                                <th>État</th><th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($shownRows as $row)
                                @php($line = $row['line'])
                                <tr wire:key="expense-{{ $line->id }}" @class(['open' => $open && $open['line']->id === $line->id])>
                                    <td class="nowrap">{{ $line->booked_on->format('d/m/Y') }}</td>
                                    <td class="lead">{{ $line->label }}<br><span class="hint">{{ $line->category?->path() }} · {{ $line->account->name }}</span></td>
                                    <td class="amount">{{ Money::format($row['paid']) }}</td>
                                    <td class="amount">{{ Money::format($row['refunded']) }}</td>
                                    <td class="amount">{{ $row['expected'] === null ? '—' : Money::format($row['expected']) }}</td>
                                    <td class="amount key">{{ Money::format($row['remaining']) }}</td>
                                    <td>
                                        <span @class(['badge', 'success' => $row['state'] === 'full', 'warning' => in_array($row['state'], ['none', 'partial'], true)])>{{ match ($row['state']) { 'closed' => 'suivi terminé', 'none' => 'non remboursée', 'partial' => 'partiellement remboursée', default => 'remboursée' } }}</span>
                                        @if ($row['excess'] > 0)
                                            <br><span class="error">remboursements supérieurs à la dépense de {{ Money::format($row['excess']) }} : à vérifier</span>
                                        @endif
                                        {{-- What the detail says « non compté », said on the row: the expense is found without opening it. --}}
                                        @if ($row['uncounted'] > 0)
                                            <br><span class="error">{{ $row['uncounted'] }} remboursement(s) non pris en compte : voir « Associer ou dissocier »</span>
                                        @endif
                                    </td>
                                    <td class="actions">
                                        {{-- Named after what it opens: with a refund set against the expense, its « Dissocier » is there (REC-005). --}}
                                        <button type="button" class="link" wire:click="open('{{ $line->id }}')" aria-expanded="{{ $open && $open['line']->id === $line->id ? 'true' : 'false' }}">{{ $open && $open['line']->id === $line->id ? 'Fermer' : ($row['refunded'] > 0 || $row['uncounted'] > 0 ? 'Associer ou dissocier' : 'Associer un remboursement') }}</button>
                                        {{-- The rest is behind « Autres actions » (REC-007). --}}
                                        @php($menu = 'actions-expense-'.$line->id)
                                        <x-actions-menu :id="$menu" :name="$line->label.' du '.$line->booked_on->format('d/m/Y')">
                                            @if ($row['closed'])
                                                <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="reopen('{{ $line->id }}')"><x-icon name="repeat" />Rouvrir le suivi</button>
                                            @else
                                                <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="close('{{ $line->id }}')"><x-icon name="check" />Terminer le suivi</button>
                                            @endif
                                            <a href="{{ route('transactions', ['compte' => $line->account_id, 'libelle' => $line->label_key, 'du' => $line->booked_on->toDateString(), 'au' => $line->booked_on->toDateString()]) }}"><x-icon name="eye" />Voir l'opération</a>
                                        </x-actions-menu>
                                    </td>
                                </tr>
                                @if ($open && $open['line']->id === $line->id)
                                    <tr wire:key="open-{{ $line->id }}" id="detail" class="open">
                                        <td colspan="8">
                                            <div class="card">
                                                <h3>Remboursements de « {{ $line->label }} »</h3>
                                                @if ($relations === [])
                                                    <p class="hint">Aucun remboursement n'est associé à cette dépense.</p>
                                                @else
                                                    <x-table class="plain" :label="'Remboursements de « '.$line->label.' »'">
                                                        <thead><tr><th>Remboursement</th><th>Organisme</th><th class="amount">Montant associé</th><th>Par</th><th>État</th><th>Actions</th></tr></thead>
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
                                                                            dissocié le {{ $relation->undone_at->setTimezone(config('app.timezone'))->format('d/m/Y') }} {{ $relation->undone_by === null ? 'lors d\'un changement de foyer' : 'par '.$relation->undoer?->name }}
                                                                        @elseif ($entry['counts'])
                                                                            pris en compte
                                                                        @else
                                                                            <span class="error">non pris en compte — dissocier pour libérer</span>
                                                                            <x-info label="Remboursement non pris en compte" :id="'info-uncounted-'.$relation->id">Il est supprimé, daté dans le futur, classé hors Santé, ou n'est plus une somme reçue ordinaire : il ne compte plus pour cette dépense, et la part associée reste prise jusqu'à la dissociation.</x-info>
                                                                        @endif
                                                                    </td>
                                                                    <td class="actions">
                                                                        @if ($relation->undone_at === null)
                                                                            <button type="button" class="secondary unlink" wire:click="undo('{{ $relation->id }}')" wire:confirm="Dissocier ce remboursement de la dépense ? Le montant associé redevient à associer. Ce n'est pas une annulation : les deux opérations gardent leur montant, leur date et leur catégorie.">Dissocier le remboursement</button>
                                                                        @endif
                                                                    </td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </x-table>
                                                @endif

                                                <form wire:submit="attachChosen">
                                                    <div class="row">
                                                        <div class="wide">
                                                            <label for="health-refund">Remboursement à associer</label>
                                                            <select id="health-refund" wire:model.live="form.refund">
                                                                <option value="">Choisir…</option>
                                                                @foreach ($choices as $choice)
                                                                    <option value="{{ $choice['line']->id }}">
                                                                        {{ $choice['line']->booked_on->format('d/m/Y') }} — {{ $choice['line']->label }} ({{ $choice['line']->account->name }}) —
                                                                        {{ $choice['already'] > 0 ? 'déjà associé '.Money::format($choice['already']).', au plus '.Money::format($choice['most']) : 'au plus '.Money::format($choice['most']) }}{{ $choice['classified'] === 'health' ? '' : ' — sera classée en Santé une fois associée' }}
                                                                    </option>
                                                                @endforeach
                                                            </select>
                                                        </div>
                                                        <div>
                                                            <div class="with-info">
                                                                <label for="health-amount">Montant associé</label>
                                                                <x-info label="Montant associé">Le montant proposé est le plus petit de ce qui reste du remboursement et de la dépense. Pour un remboursement déjà associé à cette dépense, le montant saisi remplace l'ancien.</x-info>
                                                            </div>
                                                            <input id="health-amount" type="text" inputmode="decimal" wire:model="form.amount" placeholder="12,50">
                                                        </div>
                                                        <button type="submit">Associer à la dépense</button>
                                                    </div>
                                                    @if ($choices === [])
                                                        <p class="hint">
                                                            Aucun remboursement disponible pour cette dépense. Une somme reçue se propose ici quand son libellé désigne l'assurance maladie
                                                            ou une mutuelle, ou une fois classée en Santé dans les <a href="{{ route('transactions') }}">opérations</a>.
                                                        </p>
                                                    @endif
                                                </form>

                                                <form wire:submit="expect('{{ $line->id }}')">
                                                    <div class="row">
                                                        <div>
                                                            <div class="with-info">
                                                                <label for="health-expected">Remboursement encore attendu</label>
                                                                <x-info label="Remboursement encore attendu">Facultatif, et saisi par vous : un attendu n'est ni une recette, ni une créance, ni une opération. Laissez vide pour le retirer. Aucun taux de remboursement n'est calculé.</x-info>
                                                            </div>
                                                            <input id="health-expected" type="text" inputmode="decimal" wire:model="form.expected" placeholder="{{ $row['expected'] === null ? 'aucun' : str_replace("\u{00A0}€", '', Money::format($row['expected'])) }}">
                                                        </div>
                                                        <button type="submit" class="secondary">Noter</button>
                                                    </div>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </x-table>
                    @if (count($rows) > count($shownRows))
                        <button type="button" class="secondary show-all" wire:click="$set('allExpenses', true)">Afficher les {{ count($rows) - count($shownRows) }} dépenses plus anciennes</button>
                    @endif
                @endif
            </section>
        @endif
    @endif
</div>
