@props(['entries', 'withSubject' => false])

{{-- Lines of the journal of sensitive administrative actions (App\Models\AdminAction). Read-only. --}}
<table>
    <thead>
        <tr>
            <th>Date</th>
            <th>Action</th>
            @if ($withSubject)
                <th>Utilisateur concerné</th>
            @endif
            <th>Précisions</th>
            <th>Auteur</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($entries as $entry)
            <tr>
                <td>{{ $entry->created_at->format('d/m/Y H:i') }}</td>
                <td>{{ $entry->action->label() }}</td>
                @if ($withSubject)
                    <td>{{ $entry->subject->username }}</td>
                @endif
                <td>{{ $entry->details }}</td>
                <td>{{ $entry->authorName() }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
