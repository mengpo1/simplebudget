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
<label class="inline"><input type="checkbox" wire:model="form.fixed"> Charge fixe : ses paiements comptent dans le reste à vivre après charges fixes</label>
<label class="inline"><input type="checkbox" wire:model="form.subscription"> Abonnement : un service auquel vous avez souscrit</label>
