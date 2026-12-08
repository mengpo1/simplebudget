<x-layout title="Double authentification">
    <h1>Double authentification</h1>

    <form method="POST" action="{{ route('two-factor.login.store') }}" class="card">
        @csrf
        <x-field label="Code de votre application d'authentification" name="code" inputmode="numeric" autocomplete="one-time-code" autofocus />
        <x-field label="Ou un code de secours" name="recovery_code" autocomplete="off" />

        <x-button type="submit">Valider</x-button>
    </form>
</x-layout>
