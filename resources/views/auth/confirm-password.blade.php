<x-layout title="Confirmation">
    <h1>Confirmez votre mot de passe</h1>

    <form method="POST" action="{{ route('password.confirm.store') }}" class="card">
        @csrf
        <p>Cette action est sensible : saisissez de nouveau votre mot de passe pour continuer.</p>

        <label for="password">Mot de passe</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required autofocus>

        @error('password')
            <p class="error" role="alert">{{ $message }}</p>
        @enderror

        <button type="submit">Confirmer</button>
    </form>
</x-layout>
