<x-layout title="Double authentification">
    <h1>Double authentification</h1>

    <form method="POST" action="{{ route('two-factor.login.store') }}" class="card">
        @csrf
        <label for="code">Code de votre application d'authentification</label>
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" autofocus>

        <label for="recovery_code">Ou un code de secours</label>
        <input id="recovery_code" name="recovery_code" type="text" autocomplete="off">

        @error('code')
            <p class="error" role="alert">{{ $message }}</p>
        @enderror
        @error('recovery_code')
            <p class="error" role="alert">{{ $message }}</p>
        @enderror

        <button type="submit">Valider</button>
    </form>
</x-layout>
