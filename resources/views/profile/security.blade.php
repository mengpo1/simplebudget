@php($user = auth()->user())

<x-layout title="Sécurité">
    <h1>Sécurité du compte</h1>

    <section class="card">
        <h2>Mot de passe</h2>
        <form method="POST" action="{{ route('user-password.update') }}">
            @csrf
            @method('PUT')
            <label for="current_password">Mot de passe actuel</label>
            <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>

            <label for="password">Nouveau mot de passe (12 caractères au moins)</label>
            <input id="password" name="password" type="password" autocomplete="new-password" required>

            <label for="password_confirmation">Confirmation</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>

            @foreach ($errors->updatePassword->all() as $message)
                <p class="error" role="alert">{{ $message }}</p>
            @endforeach

            <button type="submit">Modifier le mot de passe</button>
        </form>
    </section>

    <section class="card">
        <h2>Double authentification</h2>

        @if ($user->two_factor_secret === null)
            <p>Facultative. Une fois activée, un code de votre application d'authentification est demandé à chaque connexion.</p>
            <form method="POST" action="{{ route('two-factor.enable') }}">
                @csrf
                <button type="submit">Activer</button>
            </form>
        @elseif ($user->two_factor_confirmed_at === null)
            @if (time() - (int) session('auth.password_confirmed_at', 0) < config('auth.password_timeout'))
                <p>Scannez ce code avec votre application d'authentification, puis saisissez le code qu'elle affiche.</p>
                <div class="qr">{!! $user->twoFactorQrCodeSvg() !!}</div>
                <p>Clé de configuration : <code>{{ decrypt($user->two_factor_secret) }}</code></p>
            @else
                <p>L'activation est en attente. <a href="{{ route('password.confirm') }}">Confirmez votre mot de passe</a> pour afficher de nouveau le code à scanner.</p>
            @endif
            <form method="POST" action="{{ route('two-factor.confirm') }}">
                @csrf
                <label for="code">Code à 6 chiffres</label>
                <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required>
                @foreach ($errors->confirmTwoFactorAuthentication->all() as $message)
                    <p class="error" role="alert">{{ $message }}</p>
                @endforeach
                <button type="submit">Confirmer l'activation</button>
            </form>
            <form method="POST" action="{{ route('two-factor.disable') }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="link">Annuler</button>
            </form>
        @else
            <p>Activée depuis le {{ $user->two_factor_confirmed_at->format('d/m/Y') }}.</p>

            @if (in_array(session('status'), ['two-factor-authentication-confirmed', 'recovery-codes-generated'], true))
                <p>Conservez ces codes de secours en lieu sûr : chacun permet une connexion si vous perdez votre appareil. Ils ne seront plus affichés.</p>
                <ul class="codes">
                    @foreach ($user->recoveryCodes() as $code)
                        <li><code>{{ $code }}</code></li>
                    @endforeach
                </ul>
            @endif

            <form method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}">
                @csrf
                <button type="submit" class="secondary">Générer de nouveaux codes de secours</button>
            </form>
            <form method="POST" action="{{ route('two-factor.disable') }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="danger">Désactiver la double authentification</button>
            </form>
        @endif
    </section>

    <section class="card">
        <h2>Actions de l'administration sur votre compte</h2>
        <p class="hint">
            Un administrateur peut réinitialiser un mot de passe, retirer la double authentification, modifier un foyer ou un rôle,
            désactiver ou réactiver un compte. Chacune de ces actions est consignée ici, avec son auteur, de même que la transmission
            d'un compte joint dont un membre de votre foyer vous confie la responsabilité. Ce journal ne peut être ni modifié ni effacé
            depuis l'application.
        </p>
        @if ($user->adminActions->isEmpty())
            <p>Aucune action enregistrée.</p>
        @else
            <x-admin-actions :entries="$user->adminActions" />
        @endif
    </section>
</x-layout>
