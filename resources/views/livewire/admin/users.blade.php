<div>
    <h1>Utilisateurs et foyers</h1>
    <p class="hint">
        L'administration gère les accès : par elle-même, elle n'ouvre ni les comptes ni les opérations des utilisateurs.
        Mot de passe réinitialisé, double authentification retirée, foyer ou rôle modifié, compte désactivé ou réactivé :
        chacune de ces actions est consignée sous votre nom et signalée à la personne concernée, qui seule la consulte.
    </p>

    {{-- No button closes the temporary password: shown once, it leaves with the next action, never by a slip. --}}
    <x-result :error="$errors->first('users')">
        @if ($temporaryPassword)
            Mot de passe provisoire de <strong>{{ $temporaryPasswordFor }}</strong> : <code>{{ $temporaryPassword }}</code><br>
            Transmettez-le de façon sûre : il ne sera plus affiché, et la personne devra le remplacer à sa première connexion.
        @endif
    </x-result>

    {{-- Folded away until asked for (details, no script); a refusal never folds it again. --}}
    <details class="fold" wire:ignore.self @if ($errors->hasAny(['name', 'username', 'householdId'])) open @endif>
        <summary class="btn"><x-icon name="plus" />Créer un utilisateur</summary>
        <div class="card">
            <form wire:submit="createUser">
                <label for="new-name">Nom affiché</label>
                <input id="new-name" type="text" wire:model="name" required>
                @error('name') <p class="error" role="alert">{{ $message }}</p> @enderror

                <label for="new-username">Identifiant de connexion (minuscules, chiffres, « . », « _ », « - »)</label>
                <input id="new-username" type="text" wire:model="username" autocomplete="off" required>
                @error('username') <p class="error" role="alert">{{ $message }}</p> @enderror

                <label for="new-household">Foyer</label>
                <select id="new-household" wire:model="householdId">
                    <option value="">Aucun</option>
                    @foreach ($households as $household)
                        <option value="{{ $household->id }}">{{ $household->name }}</option>
                    @endforeach
                </select>
                @error('householdId') <p class="error" role="alert">{{ $message }}</p> @enderror

                <label class="inline"><input type="checkbox" wire:model="isAdmin"> Administrateur</label>

                <button type="submit">Créer avec un mot de passe provisoire</button>
            </form>
        </div>
    </details>

    <x-table class="plain compact" label="Utilisateurs">
        <thead>
            <tr>
                <th>Identifiant</th>
                <th>Nom</th>
                <th>Foyer</th>
                <th>Rôle</th>
                <th>État</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($users as $user)
                {{-- The key carries what changes the buttons of the row: a button kept by the page from one state to the
                     next would go on asking the confirmation of the action it used to trigger. --}}
                <tr wire:key="user-{{ $user->id }}-{{ (int) $user->is_admin }}{{ (int) $user->isDisabled() }}{{ (int) ($user->two_factor_secret !== null) }}">
                    <td class="lead">{{ $user->username }}</td>
                    <td>{{ $user->name }}</td>
                    <td>
                        @if ($user->is(auth()->user()))
                            {{ $user->household?->name ?? 'Aucun' }}
                            <span class="hint">(modifiable par un autre administrateur)</span>
                        @else
                            <select aria-label="Foyer de {{ $user->username }}" wire:change="assignHousehold({{ $user->id }}, $event.target.value)">
                                <option value="" @selected($user->household_id === null)>Aucun</option>
                                @foreach ($households as $household)
                                    <option value="{{ $household->id }}" @selected($user->household_id === $household->id)>{{ $household->name }}</option>
                                @endforeach
                            </select>
                        @endif
                    </td>
                    <td>{{ $user->is_admin ? 'Administrateur' : 'Utilisateur' }}</td>
                    <td>
                        <x-badge :type="$user->isDisabled() ? 'warning' : 'success'">{{ $user->isDisabled() ? 'Désactivé' : 'Actif' }}</x-badge>
                        @if ($user->two_factor_confirmed_at) <x-badge>2FA</x-badge> @endif
                        @if ($user->password_change_required) <x-badge type="warning">mot de passe provisoire</x-badge> @endif
                    </td>
                    <td class="actions">
                        <button type="button" class="link" wire:click="resetPassword({{ $user->id }})" wire:confirm="Réinitialiser le mot de passe de {{ $user->username }} ?">Nouveau mot de passe</button>
                        {{-- The other account actions are rarer: behind « Autres actions » (REC-007). --}}
                        @php($menu = 'actions-user-'.$user->id)
                        <x-actions-menu :id="$menu" :name="$user->username">
                            @if ($user->two_factor_secret)
                                <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="resetTwoFactor({{ $user->id }})" wire:confirm="Retirer la double authentification de {{ $user->username }} ?"><x-icon name="shield-off" />Retirer la 2FA</button>
                            @endif
                            <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="toggleAdmin({{ $user->id }})" wire:confirm="{{ $user->is_admin ? 'Retirer le rôle administrateur à' : 'Donner le rôle administrateur à' }} {{ $user->username }} ?"><x-icon name="settings" />{{ $user->is_admin ? 'Retirer le rôle administrateur' : 'Rendre administrateur' }}</button>
                            @if ($user->isDisabled())
                                <button type="button" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="enable({{ $user->id }})"><x-icon name="user-check" />Réactiver</button>
                            @else
                                <button type="button" class="danger" popovertarget="{{ $menu }}" popovertargetaction="hide" wire:click="disable({{ $user->id }})" wire:confirm="Désactiver {{ $user->username }} ?"><x-icon name="user-x" />Désactiver</button>
                            @endif
                        </x-actions-menu>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </x-table>

    <section class="card">
        <h2>Foyers</h2>
        <ul>
            @forelse ($households as $household)
                <li>{{ $household->name }} — {{ $household->members_count }} membre(s)</li>
            @empty
                <li>Aucun foyer.</li>
            @endforelse
        </ul>
        <form wire:submit="createHousehold">
            <label for="new-household-name">Nouveau foyer</label>
            <input id="new-household-name" type="text" wire:model="householdName" required>
            @error('householdName') <p class="error" role="alert">{{ $message }}</p> @enderror
            <button type="submit">Créer le foyer</button>
        </form>
    </section>

</div>
