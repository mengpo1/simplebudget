@use('App\Finance\RegisterFilter')
@use('App\Models\Account')
@use('App\Models\Alert')
@use('Illuminate\Support\Str')
@php
    // The pages of a signed-in person carry the navigation. The sign-in pages and the error pages do not: an
    // error page reads nothing — not even who is signed in — so that it shows when the database does not answer.
    $framed = ! ($plain ?? false) && auth()->check();
    $statusMessages = [
        'password-updated' => 'Mot de passe modifié.',
        'two-factor-authentication-enabled' => 'Double authentification en cours d’activation : confirmez-la avec un code.',
        'two-factor-authentication-confirmed' => 'Double authentification activée.',
        'two-factor-authentication-disabled' => 'Double authentification désactivée.',
        'recovery-codes-generated' => 'Nouveaux codes de secours générés.',
    ];
    // The address of the stylesheet changes with the file: a browser never dresses the pages of a version with the
    // styles of another. Without the file the page is still served: an error page must never depend on it.
    $stylesheetDate = is_file($stylesheet = public_path('css/app.css')) ? filemtime($stylesheet) : 0;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'SimpleBudget' }} — SimpleBudget</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ $stylesheetDate }}">
</head>
<body>
    @if ($framed)
        @php
            // Three readings, each among what the reader sees and nothing else (the models carry that rule), read on
            // each page and never worked out here: the alerts that wait, what the register lists as uncategorised,
            // and the names of the accounts in service — names only, never an amount (DESIGN.md §2).
            $waiting = Alert::query()->standing()->where('state', 'open')->count();
            $toCategorise = (new RegisterFilter(category: 'none'))->query()->reorder()->count();
            $myAccounts = Account::query()->active()->orderBy('name')->pluck('name', 'id');
            $user = auth()->user();
            $initials = Str::of($user->name)->explode(' ')->filter()->take(2)->map(fn (string $word) => Str::upper(Str::substr($word, 0, 1)))->implode('');
        @endphp
        <a class="skip" href="#contenu">Aller au contenu</a>
        <div class="app">
            {{-- One menu for every width: a side column on a wide screen, the « Plus » panel of the bottom bar below. --}}
            <aside class="side" id="menu" popover>
                <a class="brand" href="{{ route('home') }}"><span class="mark" aria-hidden="true">S</span>SimpleBudget</a>
                <nav class="nav" aria-label="Navigation principale">
                    <ul>
                        <li class="in-bar"><x-nav-link route="home" icon="house">Accueil</x-nav-link></li>
                        <li class="in-bar"><x-nav-link route="transactions" icon="list">Opérations @if ($toCategorise > 0)<span class="count hot">{{ $toCategorise }}<span class="sr"> à catégoriser</span></span>@endif</x-nav-link></li>
                        {{-- Transitional: « Virements » leaves the menu when the register gets its tab (UX-02). --}}
                        <li><x-nav-link route="transfers" icon="arrow-left-right" class="sub">Virements</x-nav-link></li>
                        <li><x-nav-link route="imports" icon="upload" :within="['imports.show']">Importer</x-nav-link></li>
                        <li class="in-bar"><x-nav-link route="analyses" icon="chart-column">Analyses</x-nav-link></li>
                    </ul>
                    <p class="nav-title" id="nav-suivis">Suivis</p>
                    <ul aria-labelledby="nav-suivis">
                        <li><x-nav-link route="recurrences" icon="repeat">Charges et abonnements</x-nav-link></li>
                        <li><x-nav-link route="health" icon="heart">Santé</x-nav-link></li>
                        <li><x-nav-link route="loans" icon="landmark">Crédits</x-nav-link></li>
                        <li><x-nav-link route="wealth" icon="trending-up">Patrimoine</x-nav-link></li>
                    </ul>
                    <p class="nav-title" id="nav-organisation">Organisation</p>
                    <ul aria-labelledby="nav-organisation">
                        <li><x-nav-link route="accounts" icon="credit-card">Comptes</x-nav-link></li>
                        <li><x-nav-link route="categories" icon="tag">Catégories</x-nav-link></li>
                        <li><x-nav-link route="household" icon="users">Foyer</x-nav-link></li>
                    </ul>
                    <div class="narrow-only">
                        <p class="nav-title">{{ $user->name }}</p>
                        <x-account-links />
                    </div>
                    @if ($myAccounts->isNotEmpty())
                        <div class="side-accounts wide-only">
                            <p class="nav-title" id="nav-comptes">Mes comptes</p>
                            <ul aria-labelledby="nav-comptes">
                                @foreach ($myAccounts as $id => $name)
                                    <li><a href="{{ route('transactions', ['compte' => $id]) }}">{{ $name }}</a></li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </nav>
            </aside>

            <div class="main">
                <header class="top">
                    <a class="brand narrow-only" href="{{ route('home') }}"><span class="mark" aria-hidden="true">S</span>SimpleBudget</a>
                    {{-- One search field on a screen: the register keeps its own, in its toolbar. --}}
                    @unless (request()->routeIs('transactions'))
                        <form class="search" role="search" method="GET" action="{{ route('transactions') }}">
                            <label class="sr" for="recherche">Rechercher une opération par son libellé</label>
                            <x-icon name="search" />
                            <input id="recherche" name="q" type="search" placeholder="Rechercher une opération…" maxlength="255">
                        </form>
                    @endunless
                    <span class="spacer"></span>
                    <a class="icon-btn" href="{{ route('alerts') }}"@if (request()->routeIs('alerts')) aria-current="page"@endif aria-label="Alertes : {{ $waiting > 0 ? $waiting.' à traiter' : 'aucune à traiter' }}">
                        <x-icon name="bell" />@if ($waiting > 0)<span class="dot" aria-hidden="true">{{ $waiting }}</span>@endif
                    </a>
                    <button type="button" class="user wide-only" popovertarget="compte">
                        <span class="avatar" aria-hidden="true">{{ $initials }}</span><span>{{ $user->name }}</span><x-icon name="chevron-down" />
                    </button>
                    <div class="menu" id="compte" popover>
                        <x-account-links />
                    </div>
                </header>

                <main class="page" id="contenu" tabindex="-1">
                    @if (session('status'))
                        <x-message>{{ $statusMessages[session('status')] ?? session('status') }}</x-message>
                    @endif

                    {{ $slot }}
                </main>

                <footer class="version">SimpleBudget {{ config('app.version') }}</footer>
            </div>
        </div>

        {{-- Below the width of the side column: what is used every day, one action, and the rest behind « Plus ». --}}
        <nav class="tabbar" aria-label="Accès rapides">
            <x-nav-link route="home" icon="house">Accueil</x-nav-link>
            <x-nav-link route="transactions" icon="list">Opérations @if ($toCategorise > 0)<span class="dot">{{ $toCategorise }}<span class="sr"> à catégoriser</span></span>@endif</x-nav-link>
            <a class="add" href="{{ route('transactions') }}#saisie" aria-label="Saisir une opération"><span><x-icon name="plus" /></span></a>
            <x-nav-link route="analyses" icon="chart-column">Analyses</x-nav-link>
            <button type="button" popovertarget="menu"><x-icon name="menu" />Plus</button>
        </nav>
    @else
        <main class="page narrow" id="contenu">
            @if (session('status'))
                <x-message>{{ $statusMessages[session('status')] ?? session('status') }}</x-message>
            @endif

            {{ $slot }}
        </main>
    @endif
</body>
</html>
