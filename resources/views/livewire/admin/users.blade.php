<div>
    <h1>Utilisateurs et foyers</h1>
    <p class="hint">L'administration gère les accès : par elle-même, elle n'ouvre ni les comptes ni les opérations des utilisateurs.</p>

    @if ($temporaryPassword)
        <p class="notice" role="status">
            Mot de passe provisoire de <strong>{{ $temporaryPasswordFor }}</strong> : <code>{{ $temporaryPassword }}</code><br>
            Transmettez-le de façon sûre : il ne sera plus affiché, et la personne devra le remplacer à sa première connexion.
        </p>
    @endif
    @error('users')
        <p class="error" role="alert">{{ $message }}</p>
    @enderror

    <table>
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
                <tr wire:key="user-{{ $user->id }}">
                    <td>{{ $user->username }}</td>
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
                        {{ $user->isDisabled() ? 'Désactivé' : 'Actif' }}
                        @if ($user->two_factor_confirmed_at) · 2FA @endif
                        @if ($user->password_change_required) · mot de passe provisoire @endif
                    </td>
                    <td class="actions">
                        <button type="button" class="link" wire:click="resetPassword({{ $user->id }})" wire:confirm="Réinitialiser le mot de passe de {{ $user->username }} ?">Nouveau mot de passe</button>
                        @if ($user->two_factor_secret)
                            <button type="button" class="link" wire:click="resetTwoFactor({{ $user->id }})" wire:confirm="Retirer la double authentification de {{ $user->username }} ?">Retirer la 2FA</button>
                        @endif
                        <button type="button" class="link" wire:click="toggleAdmin({{ $user->id }})" wire:confirm="{{ $user->is_admin ? 'Retirer le rôle administrateur à' : 'Donner le rôle administrateur à' }} {{ $user->username }} ?">{{ $user->is_admin ? 'Retirer le rôle administrateur' : 'Rendre administrateur' }}</button>
                        @if ($user->isDisabled())
                            <button type="button" class="link" wire:click="enable({{ $user->id }})">Réactiver</button>
                        @else
                            <button type="button" class="link danger" wire:click="disable({{ $user->id }})" wire:confirm="Désactiver {{ $user->username }} ?">Désactiver</button>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <section class="card">
        <h2>Créer un utilisateur</h2>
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

            <label class="inline"><input type="checkbox" wire:model="isAdmin"> Administrateur</label>

            <button type="submit">Créer avec un mot de passe provisoire</button>
        </form>
    </section>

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

    <section class="card">
        <h2>Journal des actions sensibles</h2>
        <p class="hint">
            Les actions les plus récentes d'abord (100 au plus). Chaque personne concernée voit les siennes sur sa page « Sécurité »
            et en est avertie sur sa page d'accueil. Ce journal ne peut être ni modifié ni effacé depuis l'application.
        </p>
        @if ($journal->isEmpty())
            <p>Aucune action enregistrée.</p>
        @else
            <x-admin-actions :entries="$journal" with-subject />
        @endif
    </section>
</div>
