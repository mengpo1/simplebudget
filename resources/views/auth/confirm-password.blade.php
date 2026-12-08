<x-layout title="Confirmation">
    <h1>Confirmez votre mot de passe</h1>

    <form method="POST" action="{{ route('password.confirm.store') }}" class="card">
        @csrf
        <p>Cette action est sensible : saisissez de nouveau votre mot de passe pour continuer.</p>

        <x-field label="Mot de passe" name="password" type="password" autocomplete="current-password" required autofocus />

        <x-button type="submit">Confirmer</x-button>
    </form>
</x-layout>
