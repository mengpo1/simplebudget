<x-layout title="Accueil">
    @if ($recentAdminActions->isNotEmpty())
        <section class="notice" role="status">
            <strong>Actions récentes vous concernant</strong>
            <ul>
                @foreach ($recentAdminActions as $entry)
                    <li>
                        {{ $entry->created_at->format('d/m/Y H:i') }} — {{ $entry->action->label() }}@if ($entry->details) : {{ $entry->details }}@endif
                        — par {{ $entry->authorName() }}
                    </li>
                @endforeach
            </ul>
            Si l'une de ces actions vous surprend, parlez-en à son auteur ou à un autre administrateur.
            <a href="{{ route('profile.security') }}">Voir tout le journal</a>
        </section>
    @endif

    {{-- Named for screen readers; on screen, the month the page opens on is its title (DESIGN.md §3). --}}
    <div class="visually-hidden"><h1>Accueil</h1></div>

    <livewire:dashboard />
</x-layout>
