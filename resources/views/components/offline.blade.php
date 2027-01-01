{{-- Said when the browser loses the network (wire:offline, native to Livewire: no script of ours): what is on the
     page no longer follows what is asked of it, and what was asked meanwhile is not sent again. To be written
     inside a Livewire page; its zone is always there, so that what comes into it is announced, without
     interrupting: a refusal or a warning of the page keeps that right. At the top of each page, held under the header. --}}
<div class="offline" role="status">
    <div wire:offline><p class="msg warning"><x-icon name="triangle-alert" /><span><strong>Hors connexion.</strong> L'affichage ne suit plus vos actions et rien n'est enregistré. Une fois la connexion revenue, rechargez la page.</span></p></div>
</div>
