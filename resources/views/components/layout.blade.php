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
                <a href="{{ route('home') }}" @class(['current' => request()->routeIs('home')])>Comptes</a>
                @can('admin')
                    <a href="{{ route('admin.users') }}" @class(['current' => request()->routeIs('admin.users')])>Utilisateurs</a>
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
        @if (session('status'))
            <p class="notice" role="status">{{ session('status') }}</p>
        @endif

        {{ $slot }}
    </main>
</body>
</html>
