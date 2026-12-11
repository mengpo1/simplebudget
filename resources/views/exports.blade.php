<x-layout title="Exports">
    <h1>Exports</h1>

    <x-card title="Opérations du registre">
        <p>Les opérations s'exportent depuis l'écran des <a href="{{ route('transactions') }}">opérations</a>, au format CSV (tableur) ou JSON :
            celles que vous avez cochées, ou toutes celles que listent les filtres en cours, toutes pages confondues.</p>
    </x-card>

    <x-card title="Toutes mes données financières">
        <p>Un fichier JSON de tout ce que vous pouvez consulter ici : comptes, catégories, opérations et leur historique, virements, remboursements de santé,
            charges récurrentes, alertes, crédits, actifs et clés de répartition. Il contient exactement ce que les pages vous montrent, et rien de ce qu'elles ne vous montrent pas.</p>
        <form method="POST" action="{{ route('exports.data') }}">
            @csrf
            <x-button type="submit">Télécharger toutes mes données financières (JSON)</x-button>
        </form>
        <p class="hint">Ces fichiers contiennent vos données bancaires en clair : conservez-les en lieu sûr. Rien n'en est gardé sur le serveur.</p>
    </x-card>

    <x-card title="Sauvegarde technique">
        <p>Un export n'est pas une sauvegarde : il ne contient ni les imports, ni les comptes d'utilisateurs, ni les données des autres personnes, et ne se réimporte pas.
            La sauvegarde complète de l'installation, et sa restauration, relèvent de l'administrateur du serveur, en ligne de commande.</p>
    </x-card>
</x-layout>
