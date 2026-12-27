{{-- The fields of a recurring expense: its name, its frequency, and what it is for its readers. --}}
<div class="row">
    <div class="wide">
        <label for="recurrence-name">Nom</label>
        <input id="recurrence-name" type="text" wire:model="form.name" maxlength="80" required>
    </div>
    <div>
        <label for="recurrence-frequency">Fréquence</label>
        <select id="recurrence-frequency" wire:model="form.frequency">
            @foreach ($frequencies as $frequency)
                <option value="{{ $frequency->value }}">{{ $frequency->label() }}</option>
            @endforeach
        </select>
    </div>
</div>
@error('form.name') <p class="error" role="alert">{{ $message }}</p> @enderror
@error('form.frequency') <p class="error" role="alert">{{ $message }}</p> @enderror
<label for="recurrence-kind">Nature du suivi</label>
<select id="recurrence-kind" wire:model="form.kind">
    <option value="fixed">Charge fixe</option>
    <option value="subscription">Abonnement (charge fixe)</option>
    <option value="plain">Simple récurrence</option>
</select>
@error('form.kind') <p class="error" role="alert">{{ $message }}</p> @enderror
<p class="hint">Les charges fixes et les abonnements comptent dans le reste à vivre après charges fixes.</p>
