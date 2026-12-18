@use('App\Finance\Money')
@use('App\Livewire\Loans')

<div>
    <div class="with-info">
        <h1>Crédits</h1>
        <x-info label="Crédits">
            Chaque mensualité reste une seule opération bancaire, comptée une fois dans vos dépenses : un crédit n'ajoute aucune opération et ne change aucun total.
            Son échéancier dit, pour information, quelle part de chaque échéance rembourse le capital et quelle part paie les intérêts, l'assurance et les frais.
            Une échéance à venir n'est pas une opération, et n'est jamais « payée » sans un paiement réel rapproché.
        </x-info>
    </div>

    <x-result :message="$notice" :error="$errors->first('loans')" />

    {{-- The calculation is an estimation: said outside the fold, never folded away (UX07-C02); what it leaves out, behind its « ⓘ ». --}}
    <p class="hint">
        Seuls les prêts amortissables à taux fixe et à échéances constantes sont calculés ici, et ce calcul est une <strong>estimation</strong>, jamais l'échéancier de votre banque.
        <x-info label="Ce qui n'est pas calculé">
            Ne sont pas calculés : taux variable ou révisable, différé, prêt in fine, paliers, lissage, assurance calculée sur le capital restant dû,
            première échéance majorée d'intérêts intercalaires. Dans ces cas, importez l'échéancier du prêteur (CSV) ou corrigez les échéances : il est suivi tel quel.
        </x-info>
    </p>

    @if ($accounts->isEmpty() && $loans->isEmpty())
        <p class="card">Aucun compte à suivre. <a href="{{ route('accounts') }}">Créer un compte</a></p>
    @else
        @if ($editing === '')
            <p><button type="button" wire:click="startCreating">Ajouter un crédit</button></p>
        @else
            <form wire:submit="save" class="card" wire:key="loan-form-{{ $editing }}">
                <h2>{{ $editing === 'new' ? 'Nouveau crédit' : 'Modifier le crédit' }}</h2>
                <div class="row">
                    <div class="wide">
                        <label for="loan-name">Nom</label>
                        <input id="loan-name" type="text" wire:model="form.name" maxlength="80" required>
                    </div>
                    <div>
                        <label for="loan-lender">Prêteur (facultatif)</label>
                        <input id="loan-lender" type="text" wire:model="form.lender" maxlength="80">
                    </div>
                    <div>
                        <label for="loan-account">Compte de prélèvement</label>
                        @if ($editing === 'new')
                            <select id="loan-account" wire:model="form.account" required>
                                <option value="">Choisir…</option>
                                @foreach ($accounts as $account)
                                    <option value="{{ $account->id }}">{{ $account->name }}</option>
                                @endforeach
                            </select>
                        @else
                            <input id="loan-account" type="text" value="{{ $edited?->account->name }}" disabled>
                        @endif
                    </div>
                </div>
                <div class="row">
                    <div>
                        <label for="loan-principal">Capital emprunté</label>
                        <input id="loan-principal" type="text" inputmode="decimal" wire:model="form.principal" placeholder="10 000,00" required>
                    </div>
                    <div>
                        <label for="loan-rate">Taux annuel fixe (%)</label>
                        <input id="loan-rate" type="text" inputmode="decimal" wire:model="form.rate" placeholder="3,45" required>
                    </div>
                    <div>
                        <label for="loan-instalments">Nombre d'échéances</label>
                        <input id="loan-instalments" type="text" inputmode="numeric" wire:model="form.instalments" placeholder="240" required>
                    </div>
                    <div>
                        <label for="loan-frequency">Périodicité</label>
                        <select id="loan-frequency" wire:model="form.frequency">
                            @foreach ($frequencies as $frequency)
                                <option value="{{ $frequency->value }}">{{ $frequency->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="row">
                    <div>
                        <label for="loan-payment">Échéance hors assurance (facultatif)</label>
                        <input id="loan-payment" type="text" inputmode="decimal" wire:model="form.payment" placeholder="calculée si vide">
                    </div>
                    <div>
                        <label for="loan-insurance">Assurance par échéance</label>
                        <input id="loan-insurance" type="text" inputmode="decimal" wire:model="form.insurance" placeholder="0,00">
                    </div>
                    <div>
                        <label for="loan-fees">Frais de dossier</label>
                        <input id="loan-fees" type="text" inputmode="decimal" wire:model="form.fees" placeholder="0,00">
                    </div>
                </div>
                <div class="row">
                    <div>
                        <label for="loan-started">Date du prêt</label>
                        <input id="loan-started" type="date" wire:model="form.started_on" required>
                    </div>
                    <div>
                        <label for="loan-first-due">Première échéance</label>
                        <input id="loan-first-due" type="date" wire:model="form.first_due_on" required>
                    </div>
                    <div>
                        <label for="loan-followed">Suivi à partir du (facultatif)</label>
                        <input id="loan-followed" type="date" wire:model="form.followed_from">
                    </div>
                </div>
                @foreach (['account', 'name', 'lender', 'principal', 'rate', 'instalments', 'frequency', 'payment', 'insurance', 'fees', 'started_on', 'first_due_on', 'followed_from'] as $field)
                    @error('form.'.$field) <p class="error" role="alert">{{ $message }}</p> @enderror
                @endforeach
                <p class="hint">
                    Laissez l'échéance vide pour qu'elle soit calculée ; saisissez celle de votre contrat si vous la connaissez. Les frais de dossier sont payés une fois :
                    ils ne sont pas dans l'échéancier, et comptent dans le coût total. Avec « Suivi à partir du », les échéances antérieures sont réputées payées
                    sans que leurs paiements soient au registre : un crédit ancien se suit sans tout son historique bancaire.
                    @if ($editing !== 'new') Modifier ces conditions ne recalcule pas l'échéancier : c'est à demander ensuite, par « Recalculer l'échéancier ». @endif
                </p>
                <button type="submit">{{ $editing === 'new' ? 'Créer le crédit et calculer son échéancier' : 'Enregistrer' }}</button>
                <button type="button" class="secondary" wire:click="cancel">Annuler</button>
            </form>
        @endif

        @php($waiting = $loans->filter(fn (array $entry) => $entry['figures']['overdue'] > 0))
        @if ($waiting->isNotEmpty())
            <section class="card follow">
                <div class="card-head">
                    <h2>À rapprocher</h2>
                    <span class="badge warning">{{ $waiting->sum(fn (array $entry) => $entry['figures']['overdue']) }} échéance(s) échue(s)</span>
                </div>
                <ul class="waits">
                    @foreach ($waiting as $entry)
                        <li wire:key="waiting-{{ $entry['loan']->id }}">
                            <span>« {{ $entry['loan']->name }} » ({{ $entry['loan']->account->name }}) : {{ $entry['figures']['overdue'] }} échéance(s) échue(s) non rapprochée(s) d'un paiement.</span>
                            @if (! ($open && $open->is($entry['loan'])))
                                <button type="button" class="secondary" wire:click="open('{{ $entry['loan']->id }}')">Voir l'échéancier</button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="card follow">
            <div class="with-info">
                <h2>Vos crédits</h2>
                @if ($loans->isNotEmpty())
                    <x-info label="Vos crédits">
                    <strong>Retenu</strong> : s'il existe un constat, le dernier constat moins le capital des seules échéances dont le paiement est daté par la banque
                    après lui ; sinon la valeur d'après les paiements. Son origine est toujours dite, avec ce qui la fragilise : estimation, historique incomplet, incohérence.
                    <strong>Théorique</strong> : ce que l'échéancier laisse après la dernière échéance échue, que son paiement soit rapproché ou non.
                    <strong>D'après les paiements</strong> : capital emprunté moins le capital des échéances payées — un paiement réel couvre leur total attendu — et moins celui des
                    échéances réputées payées avant le suivi, qui est toujours une estimation. Une échéance partiellement payée ne le diminue pas.
                    <strong>Constat</strong> : capital restant dû à la fin d'un jour, saisi d'après un document du prêteur.
                    </x-info>
                @endif
            </div>
            @if ($loans->isEmpty())
                <p class="hint">Aucun crédit n'est suivi sur les comptes que vous voyez.</p>
            @else
                <x-table class="plain compact" label="Vos crédits">
                    <thead>
                        <tr>
                            <th>Crédit et compte</th><th class="amount">Capital restant dû retenu</th><th class="amount">Capital restant dû théorique</th>
                            <th class="amount">Capital restant dû d'après les paiements</th><th class="amount">Dernier constat</th>
                            <th class="amount">Échéance</th><th>Prochaine échéance</th><th>État</th><th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($loans as $entry)
                            @php([$loan, $sums, $kept] = [$entry['loan'], $entry['figures'], $entry['figures']['outstanding']])
                            <tr wire:key="loan-{{ $loan->id }}">
                                <td class="lead">{{ $loan->name }}<br><span class="hint">{{ $loan->lender ?? 'prêteur non précisé' }} · {{ $loan->account->name }}</span></td>
                                <td class="amount key">
                                    @if ($kept['cents'] === null) <span class="unknown">inconnu</span> @else {{ Money::format($kept['cents']) }} @endif
                                    <br>@include('livewire.partials.loan-outstanding', ['kept' => $kept])
                                </td>
                                <td class="amount">@if ($kept['theoretical'] === null) <span class="unknown">—</span> @else {{ Money::format($kept['theoretical']) }} @endif</td>
                                <td class="amount">
                                    @if ($kept['payments'] !== null) {{ Money::format($kept['payments']) }}
                                    @elseif ($kept['origin'] === 'none') <span class="unknown">—</span>
                                    @else <span class="unknown">inconnu</span><br><span class="hint">incohérent</span>
                                    @endif
                                </td>
                                <td class="amount">
                                    @if ($kept['observed'] === null) <span class="unknown">aucun</span>
                                    @else {{ Money::format($kept['observed']) }}<br><span class="hint">le {{ $kept['observed_on']->format('d/m/Y') }}</span>
                                    @endif
                                </td>
                                <td class="amount">
                                    {{ Money::format($loan->payment_cents + $loan->insurance_cents) }}
                                    <br><span class="hint">{{ $loan->frequency->label() }}{{ $loan->insurance_cents > 0 ? ', assurance comprise' : '' }}</span>
                                </td>
                                <td>
                                    @if ($sums['next'] === null)
                                        <span class="unknown">aucune</span>
                                    @else
                                        {{ $sums['next']['on']->format('d/m/Y') }}<br><span class="hint">{{ Money::format($sums['next']['total']) }} — pour information</span>
                                    @endif
                                </td>
                                <td>
                                    <span @class(['badge', 'success' => ! $loan->isEnded()])>{{ $loan->isEnded() ? 'terminé le '.$loan->ended_on->format('d/m/Y') : 'en cours' }}</span>
                                    @if ($sums['overdue'] > 0) <br><span class="hint">{{ $sums['overdue'] }} échéance(s) échue(s) non rapprochée(s)</span> @endif
                                </td>
                                <td class="actions">
                                    <button type="button" class="link" wire:click="open('{{ $loan->id }}')">{{ $open && $open->is($loan) ? 'Fermer' : 'Détail' }}</button>
                                    <button type="button" class="link" wire:click="startEditing('{{ $loan->id }}')">Modifier</button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            @endif
        </section>

        @if ($open)
            <section class="card" wire:key="open-{{ $open->id }}">
                <h2>{{ $open->name }} — chiffres et échéancier</h2>
                {{-- Where the instalments of the schedule come from, counted: what the terms say of an instalment describes those worked out here only. --}}
                @php($origins = $figures['planned']['sources'])
                @php($followsTerms = $rows === [] || $origins['computed'] > 0)
                <p>
                    {{ Money::format($open->principal_cents) }} empruntés{{ $open->lender ? ' auprès de '.$open->lender : '' }} le {{ $open->started_on->format('d/m/Y') }},
                    au taux fixe de {{ Loans::rate($open->rate_milli_percent) }} % l'an, sur {{ $open->instalments }} échéance(s) {{ $open->frequency->label() }}(s)
                    à partir du {{ $open->first_due_on->format('d/m/Y') }}, prélevées sur « {{ $open->account->name }} ».
                    Échéance hors assurance{{ $followsTerms ? '' : ' retenue pour un recalcul' }} : <strong>{{ Money::format($open->payment_cents) }}</strong>
                    ({{ $open->payment_given ? 'fournie par le prêteur' : 'calculée : une estimation' }}){{ $open->insurance_cents > 0 ? ', plus '.Money::format($open->insurance_cents).' d’assurance' : '' }}.
                    @if (! $followsTerms) L'échéancier ci-dessous ne la suit pas : ses échéances sont fournies par le prêteur ou corrigées à la main, et suivies telles quelles. @endif
                    Frais de dossier : {{ Money::format($open->fees_cents) }}, payés une fois, hors échéancier.
                    @if ($open->followed_from) Suivi à partir du {{ $open->followed_from->format('d/m/Y') }}. @endif
                    @if ($open->isEnded()) <strong>Terminé le {{ $open->ended_on->format('d/m/Y') }}</strong> : il n'est plus compté dans le capital restant dû. @endif
                </p>
                @if (! $figures['settles'])
                    <p class="error" role="alert">
                        L'échéancier ne solde pas le capital : la somme des capitaux remboursés est de {{ Money::format($figures['planned']['principal']) }} pour
                        {{ Money::format($open->principal_cents) }} empruntés, et il resterait {{ Money::format($rows === [] ? $open->principal_cents : end($rows)['instalment']->balance_after_cents) }} après la dernière échéance.
                        Corrigez les échéances, ou recalculez la suite.
                    </p>
                @endif

                {{-- What is left to repay today: the value kept with its name, then the other values, each with its own name. --}}
                @php($kept = $figures['outstanding'])
                <div class="tiles wide">
                    <div class="tile">
                        <p class="label">Capital restant dû retenu au {{ now()->format('d/m/Y') }}</p>
                        @if ($kept['cents'] === null)
                            <p class="value unknown">inconnu</p>
                        @else
                            <p class="value">{{ Money::format($kept['cents']) }}</p>
                        @endif
                        <p class="hint">@include('livewire.partials.loan-outstanding', ['kept' => $kept])</p>
                    </div>
                    <div class="tile">
                        <p class="label">Capital restant dû théorique au {{ now()->format('d/m/Y') }}</p>
                        @if ($kept['theoretical'] === null)
                            <p class="value unknown">—</p>
                        @else
                            <p class="value">{{ Money::format($kept['theoretical']) }}</p>
                        @endif
                        <p class="hint">D'après l'échéancier seul, après la dernière échéance échue.</p>
                    </div>
                    <div class="tile">
                        <p class="label">Capital restant dû d'après les paiements</p>
                        @if ($kept['payments'] !== null)
                            <p class="value">{{ Money::format($kept['payments']) }}</p>
                        @elseif ($kept['origin'] === 'none')
                            <p class="value unknown">—</p>
                        @else
                            <p class="value unknown">inconnu</p>
                            <p class="error">Incohérence : le capital des échéances payées ou réputées payées dépasse le capital emprunté. Aucune valeur n'est donnée, et rien n'est compté pour zéro.</p>
                        @endif
                        <p class="hint">
                            Capital emprunté moins le capital de {{ $figures['matched']['count'] }} échéance(s) payée(s)
                            ({{ $figures['matched']['sources']['computed'] }} calculée(s), donc de ventilation estimée ; {{ $figures['matched']['sources']['imported'] }} fournie(s) par le prêteur ;
                            {{ $figures['matched']['sources']['manual'] }} corrigée(s) à la main) et moins {{ Money::format($figures['deemed']['principal']) }} de capital réputé remboursé
                            avant le suivi (toujours une estimation). Une échéance partiellement payée ne le diminue pas.
                        </p>
                    </div>
                    <div class="tile">
                        <p class="label">Dernier constat</p>
                        @if ($kept['observed'] === null)
                            <p class="value unknown">aucun</p>
                            <p class="hint">Aucun capital restant dû n'a été saisi d'après un document du prêteur.</p>
                        @else
                            <p class="value">{{ Money::format($kept['observed']) }}</p>
                            <p class="hint">Capital restant dû constaté à la fin du {{ $kept['observed_on']->format('d/m/Y') }}, d'après le prêteur.</p>
                        @endif
                    </div>
                </div>

                <div class="tiles">
                    <div class="tile">
                        <p class="label">Échéances échues non rapprochées</p>
                        <p class="value">{{ $figures['overdue'] }}</p>
                        <p class="hint">Échues sans paiement rapproché : à rapprocher d'une opération du compte, ou à corriger.</p>
                    </div>
                    <div class="tile">
                        <p class="label">Prochaine échéance</p>
                        @if ($figures['next'] === null)
                            <p class="value unknown">aucune</p>
                        @else
                            <p class="value">{{ Money::format($figures['next']['total']) }}</p>
                            <p class="hint">Le {{ $figures['next']['on']->format('d/m/Y') }}. Une information : elle n'est comptée nulle part avant d'être réellement payée.</p>
                        @endif
                    </div>
                </div>

                <div class="with-info">
                    <h3>Constats du capital restant dû</h3>
                    <x-info label="Constats du capital restant dû">
                        Un constat est le capital restant dû à la fin du jour indiqué, tel que le donne un document du prêteur — relevé, tableau d'amortissement à jour, attestation.
                        À partir de ce jour, la valeur retenue part du dernier constat et n'en déduit que le capital des échéances dont le paiement est daté par la banque après lui :
                        ce qui a été payé ce jour-là ou avant est déjà dans le montant constaté, et une échéance réputée payée n'en est jamais déduite.
                        Un constat ne crée aucune opération et ne change aucun total ; il se corrige et se retire, et chaque décision reste lisible ci-dessous.
                    </x-info>
                </div>
                @if ($observations->isEmpty())
                    <p class="hint">Aucun constat n'est saisi pour ce crédit.</p>
                @else
                    <x-table class="plain" label="Constats du capital restant dû">
                        <thead><tr><th>Date du constat</th><th class="amount">Capital restant dû constaté</th><th>Saisi par</th><th>Actions</th></tr></thead>
                        <tbody>
                            @foreach ($observations as $observed)
                                <tr wire:key="observation-{{ $observed->id }}">
                                    <td>{{ $observed->observed_on->format('d/m/Y') }}</td>
                                    <td class="amount">{{ Money::format($observed->principal_cents) }}</td>
                                    <td>{{ $observed->author?->name ?? '—' }}</td>
                                    <td class="actions">
                                        <button type="button" class="link" wire:click="startObserving('{{ $observed->id }}')">Corriger le constat</button>
                                        <button type="button" class="link danger" wire:click="removeObservation('{{ $observed->id }}')"
                                            wire:confirm="Retirer le constat du {{ $observed->observed_on->format('d/m/Y') }} ? Le capital restant dû sera relu sans lui ; ce qu'il disait reste dans les décisions.">Retirer</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-table>
                @endif
                <form wire:submit="saveObservation('{{ $open->id }}')" wire:key="observation-form-{{ $observingId }}">
                    <div class="row">
                        <div>
                            <label for="observation-on">Date du constat</label>
                            <input id="observation-on" type="date" wire:model="observation.on" max="{{ now()->toDateString() }}" required>
                        </div>
                        <div>
                            <label for="observation-principal">Capital restant dû à la fin de ce jour</label>
                            <input id="observation-principal" type="text" inputmode="decimal" wire:model="observation.principal" placeholder="6 700,00" required>
                        </div>
                        <button type="submit" class="secondary">{{ $observingId === '' ? 'Ajouter le constat' : 'Enregistrer la correction' }}</button>
                        @if ($observingId !== '')
                            <button type="button" class="secondary" wire:click="cancel">Annuler</button>
                        @endif
                    </div>
                    @foreach (['on', 'principal'] as $field)
                        @error('observation.'.$field) <p class="error" role="alert">{{ $message }}</p> @enderror
                    @endforeach
                </form>

                <h3>Payé, remboursé, coût</h3>
                <x-table class="plain" label="Payé, remboursé, coût">
                    <thead>
                        <tr>
                            <th>Origine du chiffre</th><th class="amount">Mensualités réellement payées</th><th class="amount">Capital remboursé</th>
                            <th class="amount">Intérêts</th><th class="amount">Assurance</th><th class="amount">Frais</th><th class="amount">Coût financier</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>
                                <strong>Paiements rapprochés</strong><br><span class="hint">{{ $figures['matched']['count'] }} échéance(s) rapprochée(s) d'un paiement réel qui couvre leur total attendu</span>
                                @if ($figures['partial']['count'] > 0)
                                    <br><span class="hint">{{ $figures['partial']['count'] }} échéance(s) partiellement payée(s) : {{ Money::format($figures['partial']['paid']) }} payés
                                        pour {{ Money::format($figures['partial']['expected']) }} attendus — aucune de leurs parts n'est comptée</span>
                                @endif
                            </td>
                            <td class="amount">{{ Money::format($figures['matched']['paid']) }}</td>
                            @foreach (['principal', 'interest', 'insurance', 'fees', 'cost'] as $part)
                                <td class="amount">{{ Money::format($figures['matched'][$part]) }}</td>
                            @endforeach
                        </tr>
                        <tr>
                            <td>Réputé payé avant le suivi<br><span class="hint">{{ $figures['deemed']['count'] }} échéance(s) — estimation, aucun paiement au registre</span></td>
                            <td class="amount"><span class="unknown">—</span></td>
                            @foreach (['principal', 'interest', 'insurance', 'fees', 'cost'] as $part)
                                <td class="amount">{{ Money::format($figures['deemed'][$part]) }}</td>
                            @endforeach
                        </tr>
                        <tr>
                            <td>
                                Prévu sur tout l'échéancier<br>
                                <span class="hint">{{ $figures['planned']['count'] }} échéance(s){{ match (true) {
                                    $origins['computed'] === $figures['planned']['count'] => ' — estimation',
                                    $origins['computed'] > 0 => ', dont '.$origins['computed'].' calculée(s) (estimation)',
                                    $origins['manual'] === 0 => ' — fournie(s) par le prêteur',
                                    $origins['imported'] === 0 => ' — corrigée(s) à la main',
                                    default => ' — fournie(s) par le prêteur ou corrigée(s) à la main',
                                } }}</span>
                            </td>
                            <td class="amount"><span class="unknown">—</span></td>
                            @foreach (['principal', 'interest', 'insurance', 'fees', 'cost'] as $part)
                                <td class="amount">{{ Money::format($figures['planned'][$part]) }}</td>
                            @endforeach
                        </tr>
                    </tbody>
                </x-table>
                <p class="hint">
                    Coût financier = intérêts + assurance + frais. Les mensualités payées sont celles des opérations bancaires rapprochées, y compris pour une échéance
                    partiellement payée ; la répartition des échéances payées est lue dans
                    l'échéancier : {{ $figures['matched']['sources']['computed'] }} échéance(s) calculée(s) — une estimation —,
                    {{ $figures['matched']['sources']['imported'] }} fournie(s) par le prêteur, {{ $figures['matched']['sources']['manual'] }} corrigée(s) à la main.
                    @if ($figures['matched']['gap'] !== 0) Écart entre les paiements et le total attendu des échéances payées : {{ Money::format($figures['matched']['gap']) }}. @endif
                    Frais de dossier payés à part : {{ Money::format($open->fees_cents) }}.
                    Coût total prévu du crédit, frais de dossier compris : <strong>{{ Money::format($figures['planned']['cost_with_fees']) }}</strong> — une estimation,
                    pour {{ Money::format($figures['planned']['total']) }} d'échéances prévues.
                </p>

                <div class="row">
                    <button type="button" class="secondary" wire:click="recalculate('{{ $open->id }}')"
                        wire:confirm="Recalculer tout l'échéancier ? Toutes les échéances, y compris celles importées ou corrigées à la main, sont remplacées par un calcul au taux et à l'échéance du crédit.">Recalculer l'échéancier</button>
                    @if ($open->isEnded())
                        <button type="button" class="secondary" wire:click="reopen('{{ $open->id }}')">Rouvrir le crédit</button>
                    @else
                        <button type="button" class="secondary" wire:click="end('{{ $open->id }}')" wire:confirm="Dire que « {{ $open->name }} » est terminé ? Son échéancier et son historique sont conservés.">Terminer le crédit</button>
                    @endif
                </div>

                <form wire:submit="repayEarly('{{ $open->id }}')">
                    <h3>Remboursement anticipé</h3>
                    <div class="row">
                        <div>
                            <label for="early-on">Date</label>
                            <input id="early-on" type="date" wire:model="early.on" required>
                        </div>
                        <div>
                            <label for="early-principal">Capital remboursé</label>
                            <input id="early-principal" type="text" inputmode="decimal" wire:model="early.principal" placeholder="2 000,00" required>
                        </div>
                        <div>
                            <label for="early-fees">Frais (facultatif)</label>
                            <input id="early-fees" type="text" inputmode="decimal" wire:model="early.fees" placeholder="0,00">
                        </div>
                        <button type="submit" class="secondary">Ajouter et recalculer la suite</button>
                    </div>
                    @foreach (['on', 'principal', 'fees'] as $field)
                        @error('early.'.$field) <p class="error" role="alert">{{ $message }}</p> @enderror
                    @endforeach
                    <p class="hint">
                        Traitement minimal : une échéance saisie à la main est placée à sa date, puis toutes les échéances suivantes sont recalculées à échéance constante —
                        le crédit se termine plus tôt. Les intérêts de la période en cours ne sont pas proratisés : si votre banque vous remet un nouvel échéancier, importez-le.
                    </p>
                </form>

                @include('livewire.partials.loan-import')
                @include('livewire.partials.loan-schedule')

                <h3>Décisions</h3>
                <ul class="hint">
                    @foreach ($open->history as $entry)
                        <li>{{ \Carbon\CarbonImmutable::parse($entry['at'])->setTimezone(config('app.timezone'))->format('d/m/Y H:i') }} — {{ $entry['action'] }}{{ ($entry['name'] ?? null) ? ', par '.$entry['name'] : '' }}</li>
                    @endforeach
                </ul>
                <button type="button" class="secondary" wire:click="open('{{ $open->id }}')">Fermer</button>
            </section>
        @endif
    @endif
</div>
