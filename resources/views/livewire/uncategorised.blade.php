@use('App\Finance\Money')

{{--
    The lines to categorise, label by label (DESIGN.md §4.2): one group a label key and a direction, the largest
    first, each with what it holds and the category to give its lines. What a choice does is told before it is
    validated; nothing a group shows comes from a line its reader does not see.
--}}
@php
    $kinds = ['expense' => 'Dépenses', 'income' => 'Revenus'];
    $count = fn (int $lines): string => number_format($lines, 0, ',', "\u{202F}").' '.($lines > 1 ? 'opérations' : 'opération');
@endphp
<div>
    <x-offline />
    <div class="page-head">
        <h1>Opérations</h1>
        <p class="sub">{{ $count($total + $unnamed) }} sans catégorie · {{ $groups->total() }} {{ $groups->total() > 1 ? 'groupes' : 'groupe' }} par libellé</p>
    </div>

    <x-register-tabs current="uncategorised" />

    <x-result :message="$notice" :error="$errors->first('queue')" :href="$changedCount > 0 ? route('transactions', ['modifiees' => '1']) : null" :more="'Voir les '.$changedCount.' opération(s) modifiée(s)'" />

    @if ($groups->total() === 0)
        <p class="card">{{ $unnamed === 0 ? 'Aucune opération à catégoriser.' : 'Aucune opération à regrouper par libellé.' }}</p>
    @else
        <section class="card queue" aria-labelledby="queue-title">
            <header>
                <div class="with-info">
                    <h2 id="queue-title">Par libellé (du plus fréquent au plus rare)</h2>
                    <x-info label="Par libellé">Classer un groupe fait de chacune de ses opérations un choix fait à la main. Les autres opérations de même libellé et de même sens
                        non classées à la main suivent ; un choix sur un compte privé ne change rien sur un compte joint.
                        Ce que fera un choix est annoncé sous le groupe, avant sa validation.</x-info>
                </div>
                <a href="{{ route('transactions', ['categorie' => 'none']) }}">Voir ces opérations une à une</a>
            </header>
            <ul class="groups">
                @foreach ($listed as $group)
                    @php
                        $acting = $group['taking'] !== null && $group['taking'] > 0 ? $group['taking'] : $group['lines'];
                        // Only what a line of this group may take: common categories alone when all its lines are on joint accounts (R-17).
                        $jointOnly = $group['accounts']->every->isJoint();
                        $ordered = $group['direction'] > 0 ? array_reverse($kinds, true) : $kinds;
                    @endphp
                    <li wire:key="{{ $group['name'] }}">
                        <div class="what">
                            <strong>{{ $group['key'] }}</strong>
                            <x-badge>{{ match ($group['direction']) { -1 => 'Sorties', 1 => 'Entrées', default => 'Montant nul' } }}</x-badge>
                            <small>
                                <span class="num">{{ $count($group['lines']) }} · {{ Money::format($group['cents']) }}</span>
                                · {{ $group['from']->equalTo($group['to']) ? 'le '.$group['from']->format('d/m/Y') : 'du '.$group['from']->format('d/m/Y').' au '.$group['to']->format('d/m/Y') }}
                                · {{ $group['accounts']->pluck('name')->implode(', ') }}
                                · <a href="{{ route('transactions', ['categorie' => 'none', 'libelle' => $group['key']]) }}" aria-label="Voir les opérations sans catégorie du libellé {{ $group['key'] }}">voir</a>
                            </small>
                        </div>
                        <div class="choice">
                            <label class="sr" for="category-{{ $group['name'] }}">Catégorie à donner aux opérations du libellé {{ $group['key'] }}</label>
                            <select id="category-{{ $group['name'] }}" wire:model.live="picked.{{ $group['name'] }}" aria-describedby="told-{{ $group['name'] }}{{ $group['counted'] !== '' ? ' counted-'.$group['name'] : '' }}">
                                <option value="">Choisir une catégorie…</option>
                                @foreach ($ordered as $kind => $title)
                                    <optgroup label="{{ $title }}">
                                        @foreach ($categories->where('kind.value', $kind)->filter(fn ($option) => $option->isCommon() || ! $jointOnly) as $option)
                                            <option value="{{ $option->id }}">{{ $option->path() }}{{ $option->isCommon() ? '' : ' (privée)' }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                            <button type="button" @class(['secondary' => $group['category'] === null]) wire:click="classify(@js($group['key']), {{ $group['direction'] }})">{{ $acting > 1 ? 'Classer les '.$acting.' opérations' : 'Classer l\'opération' }}<span class="sr"> du libellé {{ $group['key'] }}</span></button>
                        </div>
                        {{-- What the choice does, before it is made (R-18); where a proposal comes from, without any count. --}}
                        <p class="told" id="told-{{ $group['name'] }}" role="status">
                            @if ($group['category'] !== null)
                                @if ($group['proposed'] !== null && $group['proposed']->id === $group['category']->id)
                                    <span class="hint">Proposition : vous avez déjà choisi cette catégorie pour ce libellé sur l'un de vos comptes privés. Rien n'est classé tant que vous ne validez pas.</span>
                                @endif
                                @if ($group['taking'] === 0)
                                    Aucune opération de ce groupe ne peut prendre cette catégorie.
                                @elseif ($group['told'] === null)
                                    Ce que fera ce choix sera dit à la validation, avant tout enregistrement.
                                @else
                                    <strong>{{ $group['told'] }}</strong>
                                @endif
                            @endif
                        </p>
                        {{-- A category of the other kind than the money of the group changes how its lines count (R-19): read before the choice is validated. --}}
                        @if ($group['counted'] !== '')
                            <x-message type="warning" role="status" class="crossing" id="counted-{{ $group['name'] }}">{{ $group['counted'] }}</x-message>
                        @endif
                        @error('group.'.$group['name']) <p class="error" role="alert">{{ $message }}</p> @enderror
                    </li>
                @endforeach
            </ul>

            <div class="foot">
                <p>
                    Groupes {{ $groups->firstItem() }} à {{ $groups->lastItem() }} sur {{ $groups->total() }} · page {{ $groups->currentPage() }} sur {{ $groups->lastPage() }}
                    @if ($unnamed > 0) · {{ $count($unnamed) }} dont le libellé ne permet aucun regroupement : <a href="{{ route('transactions', ['categorie' => 'none']) }}">à classer une à une</a> @endif
                </p>
                <div class="pager">
                    @if (! $groups->onFirstPage())
                        <button type="button" class="secondary" wire:click="previousPage"><x-icon name="chevron-left" />Page précédente</button>
                    @endif
                    @if ($groups->hasMorePages())
                        <button type="button" class="secondary" wire:click="nextPage">Page suivante<x-icon name="chevron-right" /></button>
                    @endif
                </div>
            </div>
        </section>
    @endif
</div>
