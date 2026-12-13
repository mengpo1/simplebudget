@use('App\Finance\Money')
@use('App\Enums\RowMatch')
@use('App\Enums\RowOutcome')
{{-- Lines of a statement, with what the register says of each and what is decided: the lines to decide, or all of them. --}}
<x-table :label="$label">
    <thead>
        <tr><th>Nº</th><th>Date</th><th>Libellé du relevé</th><th class="amount">Montant</th><th>Comparaison avec le registre</th><th>{{ $import->isDraft() ? 'Catégorie prévue' : 'Catégorie' }}</th><th>{{ $import->isDraft() ? 'Décision' : 'Résultat' }}</th></tr>
    </thead>
    <tbody>
        @foreach ($list as $row)
            @php($candidates = collect($row->candidates ?? [])->map(fn ($id) => $lines->get($id))->filter())
            <tr wire:key="{{ $keyPrefix }}-{{ $row->position }}">
                <td>{{ $row->position }}</td>
                <td>{{ $row->booked_on?->format('d/m/Y') ?? '—' }}</td>
                <td>{{ $row->label }}@if ($row->reference) <span class="hint">(réf. {{ $row->reference }})</span>@endif</td>
                <td class="amount">{{ $row->amount_cents === null ? '—' : Money::format($row->amount_cents) }}</td>
                <td>
                    {{ $row->classification?->label() }}
                    @if ($row->error)
                        <span class="error">{{ $row->error }}</span>
                        {{-- Nothing half-read is kept of an invalid line: what the file says is shown, to check it and enter it by hand. --}}
                        <div class="hint">Dans le fichier : {{ collect($row->raw ?? [])->map(fn ($value) => trim((string) $value))->filter(fn ($value) => $value !== '')->implode(' · ') }}</div>
                    @endif
                    @if ($row->classification !== RowMatch::Ambiguous)
                        @foreach ($candidates as $candidate)
                            <div class="hint">↔ {{ $candidate->booked_on->format('d/m/Y') }} · {{ $candidate->label }} · {{ Money::format($candidate->amount_cents) }}{{ $candidate->trashed() ? ' (supprimée)' : '' }}{{ $candidate->account_id !== $import->account_id ? ' (déplacée vers « '.$candidate->account->name.' »)' : '' }}</div>
                        @endforeach
                    @endif
                </td>
                <td>
                    @if ($import->isDraft())
                        @if (array_key_exists($row->position, $proposals))
                            @php([$categoryId, $source] = $proposals[$row->position])
                            @php($category = $categoryId === null ? null : $categories->get($categoryId))
                            @if ($category)
                                {{ $category->path() }} <span class="hint">({{ $source?->label() }}, prévue)</span>
                            @else
                                <span class="hint">À catégoriser</span>
                            @endif
                        @endif
                    @elseif ($row->outcome === RowOutcome::Created && ($created = $lines->get($row->transaction_id)) !== null)
                        {{ $created->category?->path() ?? 'À catégoriser' }}
                    @endif
                </td>
                <td>
                    @if (! $import->isDraft())
                        {{ $row->outcome?->label() }}
                        @php($tied = $row->transaction_id ? $lines->get($row->transaction_id) : null)
                        @if ($tied && $row->outcome !== RowOutcome::Created)
                            <div class="hint">↔ {{ $tied->booked_on->format('d/m/Y') }} · {{ $tied->label }}{{ $tied->trashed() ? ' (supprimée)' : '' }}</div>
                        @elseif ($tied && $tied->trashed())
                            <div class="hint">(supprimée depuis)</div>
                        @endif
                    @elseif (in_array($row->classification, [RowMatch::Invalid, RowMatch::Certain], true))
                        {{ $row->planned()?->label() }}
                    @else
                        @php($current = $row->decision === null ? 'default' : ($row->decision === 'match' && $row->transaction_id ? 'match:'.$row->transaction_id : $row->decision))
                        <select aria-label="Décision pour la ligne {{ $row->position }}" wire:change="decide({{ $row->position }}, $event.target.value)">
                            @if ($row->classification === RowMatch::New)
                                <option value="default" @selected($current === 'default')>Créer</option>
                                <option value="skip" @selected($current === 'skip')>Ignorer</option>
                            @elseif ($row->classification === RowMatch::Deleted)
                                <option value="default" @selected($current === 'default')>Ne pas recréer</option>
                                <option value="create" @selected($current === 'create')>Recréer</option>
                            @elseif ($row->classification === RowMatch::Probable)
                                <option value="default" @selected($current === 'default')>Déjà présente : ne rien créer</option>
                                <option value="create" @selected($current === 'create')>C'est une autre opération : créer</option>
                                <option value="skip" @selected($current === 'skip')>Ignorer</option>
                            @else
                                <option value="default" @selected($current === 'default')>Choisir…</option>
                                @foreach ($candidates as $candidate)
                                    <option value="match:{{ $candidate->id }}" @selected($current === 'match:'.$candidate->id)>C'est : {{ $candidate->booked_on->format('d/m/Y') }} · {{ $candidate->label }}{{ $candidate->trashed() ? ' (supprimée : ne pas recréer)' : '' }}</option>
                                @endforeach
                                <option value="create" @selected($current === 'create')>C'est une autre opération : créer</option>
                                <option value="skip" @selected($current === 'skip')>Ignorer</option>
                            @endif
                        </select>
                    @endif
                </td>
            </tr>
        @endforeach
    </tbody>
</x-table>
