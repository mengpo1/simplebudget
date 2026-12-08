<x-layout title="Connexion">
    <h1>SimpleBudget</h1>

    <form method="POST" action="{{ route('login.store') }}" class="card">
        @csrf
        <x-field label="Identifiant" name="username" :value="is_string(old('username')) ? old('username') : ''" autocomplete="username" required autofocus />
        <x-field label="Mot de passe" name="password" type="password" autocomplete="current-password" required />

        <label class="inline"><input type="checkbox" name="remember"> Rester connecté sur cet appareil (30 jours au plus)</label>
        <p class="hint">Sans effet pour un compte protégé par la double authentification : le code est demandé à chaque connexion.</p>

        <x-button type="submit">Se connecter</x-button>
    </form>

    <p class="hint">Les comptes sont créés par un administrateur. En cas d'oubli du mot de passe, adressez-vous à lui.</p>
</x-layout>
