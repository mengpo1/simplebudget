<x-layout title="Exports">
    <h1>Exports</h1>

    <section class="card">
        <h2>Opérations du registre</h2>
        <p>Les opérations s'exportent depuis les <a href="{{ route('transactions') }}">transactions</a>, au format CSV (tableur) ou JSON :
            celles que vous avez cochées, ou toutes celles que listent les filtres en cours, toutes pages confondues.</p>
    </section>

    <section class="card">
        <h2>Toutes mes données financières</h2>
        <p>Un fichier JSON de tout ce que vous pouvez consulter ici : comptes, catégories, opérations et leur historique, virements, remboursements de santé,
            charges récurrentes, alertes, crédits, actifs et clés de répartition. Il contient exactement ce que les pages vous montrent, et rien de ce qu'elles ne vous montrent pas.</p>
        <form method="POST" action="{{ route('exports.data') }}">
            @csrf
            <button type="submit">Télécharger toutes mes données financières (JSON)</button>
        </form>
        <p class="hint">Ces fichiers contiennent vos données bancaires en clair : conservez-les en lieu sûr. Rien n'en est gardé sur le serveur.</p>
    </section>

    <section class="card">
        <h2>Sauvegarde technique</h2>
        <p>Un export n'est pas une sauvegarde : il ne contient ni les imports, ni les comptes d'utilisateurs, ni les données des autres personnes, et ne se réimporte pas.
            La sauvegarde complète de l'installation, et sa restauration, relèvent de l'administrateur du serveur, en ligne de commande.</p>
    </section>
</x-layout>
