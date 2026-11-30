<x-layout title="Connexion">
    <h1>SimpleBudget</h1>

    <form method="POST" action="{{ route('login.store') }}" class="card">
        @csrf
        <label for="username">Identifiant</label>
        <input id="username" name="username" type="text" value="{{ is_string(old('username')) ? old('username') : '' }}" autocomplete="username" required autofocus>

        <label for="password">Mot de passe</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>

        @error('username')
            <p class="error" role="alert">{{ $message }}</p>
        @enderror

        <label class="inline"><input type="checkbox" name="remember"> Rester connecté sur cet appareil</label>

        <button type="submit">Se connecter</button>
    </form>

    <p class="hint">Les comptes sont créés par un administrateur. En cas d'oubli du mot de passe, adressez-vous à lui.</p>
</x-layout>
