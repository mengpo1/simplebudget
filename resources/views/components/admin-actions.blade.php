@props(['entries'])

{{-- Lines of the journal of sensitive administrative actions (App\Models\AdminAction), for the person concerned. Read-only. --}}
<x-table label="Actions de l'administration sur votre compte">
    <thead>
        <tr>
            <th>Date</th>
            <th>Action</th>
            <th>Précisions</th>
            <th>Auteur</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($entries as $entry)
            <tr>
                <td>{{ $entry->created_at->format('d/m/Y H:i') }}</td>
                <td>{{ $entry->action->label() }}</td>
                <td>{{ $entry->details }}</td>
                <td>{{ $entry->authorName() }}</td>
            </tr>
        @endforeach
    </tbody>
</x-table>
