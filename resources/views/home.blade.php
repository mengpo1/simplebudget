@use('App\Finance\Money')

<x-layout title="Comptes">
    @if ($recentAdminActions->isNotEmpty())
        <section class="notice" role="status">
            <strong>Actions récentes de l'administration vous concernant</strong>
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

    <h1>Mes comptes</h1>

    @if ($accounts->isEmpty())
        <p class="card">Aucun compte pour le moment. La création des comptes arrive avec le lot suivant.</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>Compte</th>
                    <th>Type</th>
                    <th>Partage</th>
                    <th class="amount">Solde aujourd'hui</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($accounts as $account)
                    @php($balance = $account->balanceOn())
                    <tr>
                        <td>{{ $account->name }}</td>
                        <td>{{ $account->type->label() }}</td>
                        <td>{{ $account->isJoint() ? 'Joint (titulaire : '.$account->owner->name.')' : 'Privé' }}</td>
                        <td class="amount">
                            @if ($balance === null)
                                <span class="unknown" title="Aucun solde initial n'a été renseigné">inconnu</span>
                            @else
                                {{ Money::format($balance) }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</x-layout>
