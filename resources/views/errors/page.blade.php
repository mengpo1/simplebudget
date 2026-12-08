{{-- Every error page: what happened and what to do, in French, without the navigation and without reading
     anything — it shows even when the database does not answer, and says nothing of what was asked for. --}}
@php
    $pages = [
        401 => ['Connexion requise', 'Connectez-vous pour consulter cette page.'],
        403 => ['Accès refusé', 'Vous n’avez pas le droit de consulter cette page ou de faire cette action.'],
        404 => ['Page introuvable', 'Cette page n’existe pas ou n’est plus disponible. Vérifiez l’adresse, ou repartez de l’accueil.'],
        405 => ['Action impossible à cette adresse', 'Cette adresse n’accepte pas ce type de demande. Revenez à la page précédente, puis recommencez.'],
        413 => ['Fichier trop volumineux', 'Ce qui a été envoyé dépasse la taille que le serveur accepte. Revenez à la page précédente et choisissez un fichier plus petit.'],
        419 => ['Page expirée', 'Par sécurité, cette page a expiré : rien n’a été enregistré. Revenez à la page précédente, rechargez-la, puis recommencez.'],
        429 => ['Trop de demandes', 'Trop de demandes sont arrivées en peu de temps. Patientez une minute avant de recommencer.'],
        500 => ['Erreur du serveur', 'Une erreur inattendue s’est produite : ce que vous veniez de demander n’a peut-être pas été enregistré. Réessayez dans un instant ; si l’erreur revient, prévenez la personne qui administre l’installation.'],
        503 => ['Maintenance en cours', 'SimpleBudget est momentanément indisponible, le temps d’une mise à jour ou d’une restauration. Réessayez dans quelques minutes.'],
    ];
    $code = $exception->getStatusCode();
    [$title, $text] = $pages[$code] ?? ($code >= 500 ? $pages[500] : ['Demande refusée', 'Cette demande n’a pas pu être traitée. Revenez à la page précédente, puis recommencez.']);
@endphp
<x-layout :title="$title" plain>
    <h1>{{ $title }}</h1>

    <x-card>
        <p>{{ $text }}</p>
        <p class="hint">Erreur {{ $code }}</p>
        <x-button :href="route('home')">Revenir à l’accueil</x-button>
    </x-card>
</x-layout>
