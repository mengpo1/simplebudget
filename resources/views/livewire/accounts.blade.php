@use('App\Finance\Money')

<div>
    <x-offline />
    <h1>Gestion des comptes</h1>

    <x-result :message="$notice" />

    {{-- Folded away until asked for, by the browser alone (details, no script); a refusal never folds it again. --}}
    <details class="fold" wire:ignore.self @if ($errors->hasAny(['new.name', 'new.type', 'new.opening_balance', 'new.opening_on', 'new.joint'])) open @endif>
        <summary class="btn"><x-icon name="plus" />Nouveau compte</summary>
        <div class="card">
            <form wire:submit="create">
                <label for="new-name">Nom</label>
                <input id="new-name" type="text" wire:model="new.name" required>
                @error('new.name') <p class="error" role="alert">{{ $message }}</p> @enderror

                <label for="new-type">Type</label>
                <select id="new-type" wire:model="new.type">
                    @foreach ($types as $type)
                        <option value="{{ $type->value }}">{{ $type->label() }}</option>
                    @endforeach
                </select>

                <div class="row">
                    <div>
                        <label for="new-opening-balance">Solde initial (facultatif)</label>
                        <input id="new-opening-balance" type="text" inputmode="decimal" wire:model="new.opening_balance" placeholder="1 234,56">
                    </div>
                    <div>
                        <label for="new-opening-on">à la fin du</label>
                        <input id="new-opening-on" type="date" wire:model="new.opening_on">
                    </div>
                </div>
                @error('new.opening_balance') <p class="error" role="alert">{{ $message }}</p> @enderror
                @error('new.opening_on') <p class="error" role="alert">{{ $message }}</p> @enderror
                <p class="hint">Le solde relevé sur votre banque à la fin d'un jour ; sans lui, le solde du compte reste inconnu. Seules les opérations des jours suivants s'y ajoutent.</p>
                <p class="hint">Un compte courant compte dans les liquidités disponibles, un compte d'épargne non : ce choix se modifie ensuite, compte par compte.</p>

                @if ($hasHousehold)
                    <label class="inline"><input type="checkbox" wire:model="new.joint"> Compte joint, visible et utilisable par les membres de mon foyer</label>
                    @error('new.joint') <p class="error" role="alert">{{ $message }}</p> @enderror
                    <p class="hint">Ce choix est définitif : un compte privé ne devient pas joint, ni l'inverse.</p>
                @endif

                <button type="submit">Créer le compte</button>
            </form>
        </div>
    </details>


    @if ($active->isEmpty())
        <p class="card">Aucun compte en service. Créez votre premier compte avec « Nouveau compte ».</p>
    @else
        <section class="card follow">
        <h2>Comptes en service</h2>
        <x-table class="plain compact" label="Comptes en service">
            <thead>
                <tr>
                    <th>Compte</th>
                    <th>Type</th>
                    <th>Partage</th>
                    <th class="amount">Solde aujourd'hui</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($active as $account)
                    @php($balance = $account->balanceOn())
                    <tr wire:key="account-{{ $account->id }}">
                        <td class="lead"><a href="{{ route('transactions', ['compte' => $account->id]) }}">{{ $account->name }}</a></td>
                        <td>{{ $account->type->label() }} <span @class(['badge', 'success' => $account->available])>{{ $account->available ? 'dans les liquidités' : 'hors liquidités disponibles' }}</span></td>
                        <td>{{ $account->isJoint() ? 'Joint (titulaire : '.$account->owner->name.')' : 'Privé' }}</td>
                        <td class="amount key">
                            @if ($balance === null)
                                <span class="unknown" title="Aucun solde initial n'a été renseigné">inconnu</span>
                            @else
                                {{ Money::format($balance) }}
                            @endif
                        </td>
                        <td class="actions">
                            <button type="button" class="link" wire:click="startReconciling('{{ $account->id }}')">Rapprocher</button>
                            @can('manage', $account)
                                <button type="button" class="link" wire:click="startEditing('{{ $account->id }}')">Modifier</button>
                                {{-- The rare actions of a joint account, two of them, behind « Autres actions »; alone, archiving
                                     stays on the row (REC-007). --}}
                                @if ($account->isJoint())
                                    @php($menu = 'actions-account-'.$account->id)
                                    <x-actions-menu :id="$menu" :name="$account->name">
                                        <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="startHandingOver('{{ $account->id }}')"><x-icon name="users" />Transmettre</button>
                                        <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="archive('{{ $account->id }}')" wire:confirm="Archiver « {{ $account->name }} » ? Son historique est conservé et il pourra être remis en service."><x-icon name="archive" />Archiver</button>
                                    </x-actions-menu>
                                @else
                                    <button type="button" class="link" wire:click="archive('{{ $account->id }}')" wire:confirm="Archiver « {{ $account->name }} » ? Son historique est conservé et il pourra être remis en service.">Archiver</button>
                                @endif
                            @endcan
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        </section>
    @endif

    @if ($reconciling)
        <section class="card" wire:key="reconcile-{{ $reconciling->id }}">
            <h2>Rapprocher « {{ $reconciling->name }} »</h2>
            <p class="hint">Comparez le solde affiché par votre banque à une date donnée avec le solde calculé ici à la fin de ce même jour. Rien n'est enregistré sans votre demande.</p>
            <form wire:submit="compare" class="row">
                <div>
                    <label for="reconcile-on">Date</label>
                    <input id="reconcile-on" type="date" wire:model="reconciliation.on" required>
                </div>
                <div>
                    <label for="reconcile-observed">Solde constaté à la banque</label>
                    <input id="reconcile-observed" type="text" inputmode="decimal" wire:model="reconciliation.observed" placeholder="1 234,56" required>
                </div>
                <button type="submit">Comparer</button>
                <button type="button" class="secondary" wire:click="$set('reconcilingId', null)">Fermer</button>
            </form>
            @error('reconciliation.on') <p class="error" role="alert">{{ $message }}</p> @enderror
            @error('reconciliation.observed') <p class="error" role="alert">{{ $message }}</p> @enderror

            @if ($gap !== null)
                <p>
                    Solde calculé : <strong>{{ Money::format($computed) }}</strong> ·
                    Écart (constaté − calculé) : <strong>{{ Money::format($gap) }}</strong>
                </p>
                @if ($gap === 0)
                    <p class="notice" role="status">Aucun écart : le compte est rapproché à cette date.</p>
                @else
                    <p class="hint">Cherchez d'abord l'opération manquante, en trop ou mal saisie. Si l'écart reste inexpliqué, vous pouvez l'enregistrer comme ajustement : une ligne à part, ni revenu ni dépense, datée de ce jour et conservée avec son motif.</p>
                    <form wire:submit="adjust">
                        <label for="reconcile-reason">Motif de l'ajustement</label>
                        <input id="reconcile-reason" type="text" wire:model="reconciliation.reason" maxlength="150" required>
                        @error('reconciliation.reason') <p class="error" role="alert">{{ $message }}</p> @enderror
                        <button type="submit" class="secondary">Enregistrer un ajustement de {{ Money::format($gap) }}</button>
                    </form>
                @endif
            @endif
        </section>
    @endif

    @if ($handingOver)
        <section class="card" wire:key="handover-{{ $handingOver->id }}">
            <h2>Transmettre « {{ $handingOver->name }} »</h2>
            <p>Vous êtes titulaire de ce compte joint. Vous pouvez en transmettre la responsabilité à un autre membre de votre foyer.</p>
            <ul>
                <li><strong>Ce qui change</strong> : la personne choisie devient titulaire du compte. Elle seule pourra le modifier, l'archiver, le remettre en service ou le transmettre à son tour ; vous ne le pourrez plus. Elle en est informée sur sa page d'accueil.</li>
                <li><strong>Ce qui ne change pas</strong> : le compte reste un compte joint du même foyer, visible et utilisable par tous ses membres, vous compris. Ses opérations, son solde, ses crédits, ses charges récurrentes, ses alertes et ses imports restent tels quels.</li>
            </ul>
            <p class="hint">La transmission prend effet aussitôt, sans accord préalable de la personne choisie ; seul le nouveau titulaire pourra ensuite vous rendre le compte. Tant que vous êtes titulaire d'un compte joint, votre foyer ne peut pas être modifié.</p>
            @if ($members->isEmpty())
                <p class="notice" role="status">Aucun autre membre actif dans votre foyer : ce compte ne peut pas être transmis pour le moment.</p>
                <button type="button" class="secondary" wire:click="$set('handingOverId', null)">Fermer</button>
            @else
                <form wire:submit="handOver">
                    <label for="handover-to">Nouveau titulaire</label>
                    <select id="handover-to" wire:model="handover.to" required>
                        <option value="">Choisir un membre du foyer</option>
                        @foreach ($members as $member)
                            <option value="{{ $member->id }}">{{ $member->name }} ({{ $member->username }})</option>
                        @endforeach
                    </select>
                    @error('handover.to') <p class="error" role="alert">{{ $message }}</p> @enderror

                    <label class="inline"><input type="checkbox" wire:model="handover.confirmed"> Je transmets la responsabilité de ce compte : je ne pourrai plus le modifier ni l'archiver</label>
                    @error('handover.confirmed') <p class="error" role="alert">{{ $message }}</p> @enderror

                    <button type="submit">Transmettre le compte</button>
                    <button type="button" class="secondary" wire:click="$set('handingOverId', null)">Annuler</button>
                </form>
            @endif
        </section>
    @endif

    @if ($editing)
        <section class="card" wire:key="edit-{{ $editing->id }}">
            <h2>Modifier « {{ $editing->name }} »</h2>
            <form wire:submit="update">
                <label for="edit-name">Nom</label>
                <input id="edit-name" type="text" wire:model="edit.name" required>
                @error('edit.name') <p class="error" role="alert">{{ $message }}</p> @enderror

                <label for="edit-type">Type</label>
                <select id="edit-type" wire:model="edit.type">
                    @foreach ($types as $type)
                        <option value="{{ $type->value }}">{{ $type->label() }}</option>
                    @endforeach
                </select>

                <label class="inline"><input type="checkbox" wire:model="edit.available"> Compter son solde dans les liquidités disponibles</label>
                <p class="hint">À décocher pour l'épargne ou l'argent mis de côté : son solde reste affiché, mais n'entre pas dans les liquidités disponibles de l'accueil.</p>

                <div class="row">
                    <div>
                        <label for="edit-opening-balance">Solde initial</label>
                        <input id="edit-opening-balance" type="text" inputmode="decimal" wire:model="edit.opening_balance" placeholder="1 234,56">
                    </div>
                    <div>
                        <label for="edit-opening-on">à la fin du</label>
                        <input id="edit-opening-on" type="date" wire:model="edit.opening_on">
                    </div>
                </div>
                @error('edit.opening_balance') <p class="error" role="alert">{{ $message }}</p> @enderror
                @error('edit.opening_on') <p class="error" role="alert">{{ $message }}</p> @enderror
                <p class="hint">Le partage ({{ $editing->isJoint() ? 'joint' : 'privé' }}) est fixé à la création du compte et ne se modifie pas.@if ($editing->isJoint()) Sa responsabilité se transmet à un autre membre du foyer par l'action « Transmettre ».@endif</p>

                <button type="submit">Enregistrer</button>
                <button type="button" class="secondary" wire:click="$set('editingId', null)">Annuler</button>
            </form>
        </section>
    @endif

    @if ($archived->isNotEmpty())
        <section class="card follow">
            <h2>Comptes archivés</h2>
            <p class="hint">Un compte archivé garde ses opérations et son solde ; il ne reçoit plus de nouvelles opérations.</p>
            <label class="inline"><input type="checkbox" wire:model.live="showArchived"> Afficher les {{ $archived->count() }} compte(s) archivé(s)</label>
            @if ($showArchived)
                <x-table class="plain compact" label="Comptes archivés">
                    <thead>
                        <tr><th>Compte</th><th>Type</th><th>Partage</th><th class="amount">Solde aujourd'hui</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($archived as $account)
                            @php($balance = $account->balanceOn())
                            <tr wire:key="archived-{{ $account->id }}">
                                <td class="lead"><a href="{{ route('transactions', ['compte' => $account->id]) }}">{{ $account->name }}</a> <span class="badge">archivé</span></td>
                                <td>{{ $account->type->label() }}</td>
                                <td>{{ $account->isJoint() ? 'Joint (titulaire : '.$account->owner->name.')' : 'Privé' }}</td>
                                <td class="amount">{{ $balance === null ? 'inconnu' : Money::format($balance) }}</td>
                                <td class="actions">
                                    @can('manage', $account)
                                        <button type="button" class="link" wire:click="unarchive('{{ $account->id }}')">Remettre en service</button>
                                        @if ($account->isJoint())
                                            <button type="button" class="link" wire:click="startHandingOver('{{ $account->id }}')">Transmettre</button>
                                        @endif
                                    @endcan
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            @endif
        </section>
    @endif
</div>
