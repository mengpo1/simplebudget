<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'SimpleBudget' }} — SimpleBudget</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body>
    @auth
        <header class="topbar">
            <a class="brand" href="{{ route('home') }}">SimpleBudget</a>
            <nav>
                <a href="{{ route('home') }}" @class(['current' => request()->routeIs('home')])>Tableau de bord</a>
                <a href="{{ route('accounts') }}" @class(['current' => request()->routeIs('accounts')])>Comptes</a>
                <a href="{{ route('transactions') }}" @class(['current' => request()->routeIs('transactions')])>Transactions</a>
                <a href="{{ route('imports') }}" @class(['current' => request()->routeIs('imports', 'imports.show')])>Imports</a>
                <a href="{{ route('transfers') }}" @class(['current' => request()->routeIs('transfers')])>Virements</a>
                <a href="{{ route('categories') }}" @class(['current' => request()->routeIs('categories')])>Catégories</a>
                <a href="{{ route('analyses') }}" @class(['current' => request()->routeIs('analyses')])>Analyses</a>
                <a href="{{ route('recurrences') }}" @class(['current' => request()->routeIs('recurrences')])>Charges et abonnements</a>
                <a href="{{ route('health') }}" @class(['current' => request()->routeIs('health')])>Santé</a>
                <a href="{{ route('loans') }}" @class(['current' => request()->routeIs('loans')])>Crédits</a>
                <a href="{{ route('wealth') }}" @class(['current' => request()->routeIs('wealth')])>Patrimoine</a>
                <a href="{{ route('household') }}" @class(['current' => request()->routeIs('household')])>Foyer</a>
                <a href="{{ route('exports') }}" @class(['current' => request()->routeIs('exports')])>Exports</a>
                {{-- How many alerts wait, among those of the accounts the reader sees: read, never worked out, on each page. --}}
                @php($waiting = \App\Models\Alert::query()->standing()->where('state', 'open')->count())
                <a href="{{ route('alerts') }}" @class(['current' => request()->routeIs('alerts')])>Alertes{{ $waiting > 0 ? " ({$waiting})" : '' }}</a>
                @can('admin')
                    <a href="{{ route('admin.users') }}" @class(['current' => request()->routeIs('admin.users')])>Administration</a>
                @endcan
                <a href="{{ route('profile.security') }}" @class(['current' => request()->routeIs('profile.security')])>Sécurité</a>
            </nav>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <span class="who">{{ auth()->user()->name }}</span>
                <button type="submit" class="link">Se déconnecter</button>
            </form>
        </header>
    @endauth

    <main @class(['narrow' => ! auth()->check()])>
        @php($statusMessages = [
            'password-updated' => 'Mot de passe modifié.',
            'two-factor-authentication-enabled' => 'Double authentification en cours d’activation : confirmez-la avec un code.',
            'two-factor-authentication-confirmed' => 'Double authentification activée.',
            'two-factor-authentication-disabled' => 'Double authentification désactivée.',
            'recovery-codes-generated' => 'Nouveaux codes de secours générés.',
        ])
        @if (session('status'))
            <p class="notice" role="status">{{ $statusMessages[session('status')] ?? session('status') }}</p>
        @endif

        {{ $slot }}
    </main>

    @auth
        <footer class="version">SimpleBudget {{ config('app.version') }}</footer>
    @endauth
</body>
</html>
