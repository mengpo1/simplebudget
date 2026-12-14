@use('App\Finance\Money')
@use('App\Models\LoanInstalment')
{{--
    The repayment schedule of the loan that is open: one row for each instalment — what is left to
    repay before and after it, its four parts, where they come from, where it stands and the payment
    set against it. $rows comes from App\Loans\Overview; $choices lists the lines to choose from for
    the instalment being matched. An instalment is never a line of the register.
--}}
<h3>Tableau d'amortissement</h3>
@if ($rows === [])
    <p class="hint">Cet échéancier est vide : recalculez-le, ou importez celui du prêteur.</p>
@else
    <p class="hint">
        Une ligne du compte, du montant exact de l'échéance et datée de 7 jours avant à 10 jours après elle, est proposée quand elle est la seule : rien n'est jamais rapproché d'office.
        Si le paiement diffère de l'échéance, l'écart reste affiché ; corrigez l'échéance pour qu'elle dise ce que la banque a prélevé, ou laissez l'écart visible.
    </p>
    {{-- A long schedule shows what waits — and the instalment being corrected or matched — with the instalments around today; the
         rest is one click away, and in every figure above. --}}
    @php($today = now()->toDateString())
    @php($nextAt = collect($rows)->search(fn (array $row) => $row['instalment']->due_on->toDateString() > $today))
    @php($nextAt = $nextAt === false ? count($rows) : $nextAt)
    @php($shown = $wholeSchedule || count($rows) <= \App\Livewire\Loans::SCHEDULE_SHORT ? $rows : array_filter($rows, fn (array $row, int $at) => abs($at - $nextAt) <= \App\Livewire\Loans::SCHEDULE_AROUND
        || in_array($row['state'], ['unmatched', 'partial', 'over'], true) || $row['dormant'] || $row['proposal'] !== null
        || in_array($row['instalment']->id, [$correctingId, $matchingId], true), ARRAY_FILTER_USE_BOTH))
    @if (count($shown) < count($rows))
        <p class="hint">{{ count($shown) }} échéance(s) sur {{ count($rows) }} : celles qui attendent un paiement et les plus proches d'aujourd'hui.
            <button type="button" class="link" wire:click="$set('wholeSchedule', true)">Afficher les {{ count($rows) }} échéances</button></p>
    @endif
    <x-table class="plain compact" label="Tableau d’amortissement">
        <thead>
            <tr>
                <th>N°</th><th>Date</th><th class="amount">Restant dû avant</th><th class="amount">Capital</th><th class="amount">Intérêts</th><th class="amount">Assurance</th>
                <th class="amount">Frais</th><th class="amount">Total</th><th class="amount">Restant dû après</th><th>Origine</th><th>État</th><th>Paiement</th><th>Actions</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($shown as $row)
                @php($instalment = $row['instalment'])
                <tr wire:key="instalment-{{ $instalment->id }}">
                    <td>{{ $instalment->number }}</td>
                    <td class="nowrap">{{ $instalment->due_on->format('d/m/Y') }}</td>
                    <td class="amount">{{ Money::format($row['before']) }}</td>
                    <td class="amount">{{ Money::format($instalment->principal_cents) }}</td>
                    <td class="amount">{{ Money::format($instalment->interest_cents) }}</td>
                    <td class="amount">{{ Money::format($instalment->insurance_cents) }}</td>
                    <td class="amount">{{ Money::format($instalment->fees_cents) }}</td>
                    <td class="amount">{{ Money::format($row['total']) }}</td>
                    <td class="amount">{{ Money::format($instalment->balance_after_cents) }}</td>
                    <td>{{ LoanInstalment::SOURCES[$instalment->source] }}</td>
                    <td>
                        {{ match ($row['state']) {
                            'paid' => 'payée', 'partial' => 'partiellement payée', 'over' => 'payée avec écart',
                            'deemed' => 'réputée payée, avant le suivi', 'planned' => 'prévue', default => 'non rapprochée',
                        } }}
                    </td>
                    <td>
                        @if ($row['line'])
                            <a href="{{ route('transactions', ['compte' => $row['line']->account_id, 'libelle' => $row['line']->label_key, 'du' => $row['line']->booked_on->toDateString(), 'au' => $row['line']->booked_on->toDateString()]) }}">{{ $row['line']->booked_on->format('d/m/Y') }} — {{ $row['line']->label }}</a>
                            <br><span class="hint">payé {{ Money::format($row['paid']) }}{{ $row['gap'] === 0 ? '' : ' pour '.Money::format($row['total']).' attendus : écart de '.Money::format($row['gap']) }}</span>
                        @elseif ($row['dormant'])
                            <span class="error">Le paiement lié ne compte plus : opération supprimée, déplacée sur un autre compte ou qui n'est plus un paiement. Le lien reprend si elle revient ; sinon, détachez-la.</span>
                        @elseif ($row['proposal'])
                            <span class="hint">Proposé :</span> {{ $row['proposal']->booked_on->format('d/m/Y') }} — {{ $row['proposal']->label }} ({{ Money::format(-$row['proposal']->amount_cents) }})
                            <br><button type="button" class="link" wire:click="match('{{ $instalment->id }}', '{{ $row['proposal']->id }}')">Rapprocher ce paiement</button>
                        @else
                            <span class="unknown">—</span>
                        @endif
                    </td>
                    <td class="actions">
                        @if ($instalment->transaction_id !== null)
                            <button type="button" class="link danger" wire:click="unmatch('{{ $instalment->id }}')" wire:confirm="Détacher le paiement de l'échéance n° {{ $instalment->number }} ? L'opération reste telle quelle.">Détacher</button>
                        @elseif ($row['state'] !== 'planned' || $instalment->due_on->lte(now()->addDays(15)))
                            <button type="button" class="link" wire:click="choose('{{ $instalment->id }}')">{{ $matchingId === $instalment->id ? 'Fermer la liste' : 'Choisir un paiement' }}</button>
                        @endif
                        <button type="button" class="link" wire:click="startCorrecting('{{ $instalment->id }}')">Corriger</button>
                        <button type="button" class="link" wire:click="recalculate('{{ $open->id }}', '{{ $instalment->id }}')"
                            wire:confirm="Recalculer la suite après l'échéance n° {{ $instalment->number }} ? Les suivantes, même importées ou corrigées à la main, sont remplacées par un calcul.">Recalculer la suite</button>
                    </td>
                </tr>
                @if ($correctingId === $instalment->id)
                    <tr wire:key="correct-{{ $instalment->id }}">
                        <td colspan="13">
                            <form wire:submit="correct" class="card">
                                <h3>Corriger l'échéance n° {{ $instalment->number }}</h3>
                                <div class="row">
                                    <div>
                                        <label for="part-due">Date</label>
                                        <input id="part-due" type="date" wire:model="part.due_on" required>
                                    </div>
                                    @foreach (['principal' => 'Capital', 'interest' => 'Intérêts', 'insurance' => 'Assurance', 'fees' => 'Frais'] as $field => $name)
                                        <div>
                                            <label for="part-{{ $field }}">{{ $name }}</label>
                                            <input id="part-{{ $field }}" type="text" inputmode="decimal" wire:model="part.{{ $field }}" placeholder="0,00">
                                        </div>
                                    @endforeach
                                    <button type="submit">Enregistrer</button>
                                    <button type="button" class="secondary" wire:click="cancel">Annuler</button>
                                </div>
                                @foreach (['due_on', 'principal', 'interest', 'insurance', 'fees'] as $field)
                                    @error('part.'.$field) <p class="error" role="alert">{{ $message }}</p> @enderror
                                @endforeach
                                <p class="hint">
                                    L'échéance devient « corrigée à la main ». Le capital restant dû des échéances suivantes est recalculé par simple soustraction ;
                                    pour refaire aussi leurs intérêts, demandez ensuite « Recalculer la suite ». Aucune opération bancaire n'est modifiée.
                                </p>
                            </form>
                        </td>
                    </tr>
                @endif
                @if ($matchingId === $instalment->id && $choices !== null)
                    <tr wire:key="choices-{{ $instalment->id }}">
                        <td colspan="13">
                            <div class="card">
                                <h3>Paiement de l'échéance n° {{ $instalment->number }} — {{ Money::format($row['total']) }} attendus le {{ $instalment->due_on->format('d/m/Y') }}</h3>
                                @if ($choices->isEmpty())
                                    <p class="hint">
                                        Aucune sortie d'argent de « {{ $open->account->name }} » dans les 15 jours autour de cette date n'est disponible :
                                        ni virement confirmé, ni ajustement, ni opération datée après aujourd'hui, ni opération qui paie déjà une échéance.
                                    </p>
                                @else
                                    <x-table class="plain" :label="'Opérations qui peuvent payer l’échéance n° '.$instalment->number">
                                        <thead><tr><th>Date</th><th>Libellé</th><th class="amount">Montant</th><th class="amount">Écart avec l'échéance</th><th>Actions</th></tr></thead>
                                        <tbody>
                                            @foreach ($choices as $line)
                                                <tr wire:key="choice-{{ $line->id }}">
                                                    <td>{{ $line->booked_on->format('d/m/Y') }}</td>
                                                    <td>{{ $line->label }}</td>
                                                    <td class="amount">{{ Money::format(-$line->amount_cents) }}</td>
                                                    <td class="amount">{{ -$line->amount_cents === $row['total'] ? 'aucun' : Money::format(-$line->amount_cents - $row['total']) }}</td>
                                                    <td class="actions"><button type="button" class="link" wire:click="match('{{ $instalment->id }}', '{{ $line->id }}')">Rapprocher</button></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </x-table>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endif
            @endforeach
        </tbody>
    </x-table>
@endif
