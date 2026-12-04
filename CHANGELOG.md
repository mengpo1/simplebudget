# Journal des modifications

Ce qui change d'une version à l'autre, pour la personne qui installe ou utilise SimpleBudget. Le détail par
lot de développement est dans [docs/ROADMAP.md](docs/ROADMAP.md) ; les prérequis, l'installation, la mise à
jour et les limites connues de la version courante sont dans
[docs/NOTES-DE-VERSION.md](docs/NOTES-DE-VERSION.md). Les numéros suivent le
[versionnage sémantique](https://semver.org/lang/fr/).

## 1.0.0-rc.1 — version candidate, non publiée

Première version proposée comme stable. Elle est « candidate » parce qu'elle n'a été vérifiée que sur des
données synthétiques et des installations d'essai : elle ne deviendra `1.0.0` qu'après validation par le
porteur. Aucune étiquette Git, aucune release et aucune image ne sont publiées.

### Ajouté (LOT-08)

- **Exports** : le registre en CSV ou en JSON (opérations cochées, ou toutes les opérations filtrées) et
  l'ensemble des données financières d'une personne en JSON versionné. Un export ne contient que ce que son
  auteur voit à l'écran ; les cellules de texte du CSV sont protégées contre l'exécution de formules dans un
  tableur ([docs/EXPORTS.md](docs/EXPORTS.md)).
- **Sauvegarde technique** complète par `pg_dump`, chiffrée par OpenPGP pour une clé publique, avec somme
  SHA-256, journal, rotation et codes de sortie (`docker/backup.sh`).
- **Restauration** en ligne de commande, en deux temps, vers une base d'attente puis par renommage, la base
  remplacée étant conservée (`docker/restore.sh`), et essai automatique de la chaîne
  (`docker/backup-restore-test.sh`).
- **Déploiement de production** : `compose.production.yaml` (secrets obligatoires, base non publiée,
  cookies `Secure`, rotation des journaux) et `docker/production.env.example` ; procédure Portainer.
- **En-têtes de sécurité** sur toutes les réponses, dont une politique de sécurité de contenu stricte.
- **Numéro de version** affiché en pied de page.
- **Manuels** : [utilisateur](docs/MANUEL-UTILISATEUR.md) et
  [administrateur](docs/MANUEL-ADMINISTRATEUR.md).

### Modifié (LOT-08)

- **Reverse proxy** : plus aucun proxy n'est cru par défaut. L'adresse du proxy se déclare par
  `TRUSTED_PROXIES` — **à régler lors de la mise à jour** d'une installation placée derrière un proxy.
- **Cookies** : avec `compose.yaml`, ils sont marqués `Secure` dès que la requête arrive en HTTPS ; avec
  `compose.production.yaml`, toujours.
- **Changement de foyer** : les catégories sont reportées en une instruction par table ; l'opération est
  plus rapide et son résultat est inchangé.
- **Performances** : l'export du registre lit ses lignes en temps linéaire (18 000 lignes : 2 s au lieu de
  11 s) ; le compteur d'alertes de l'en-tête ne ralentit plus chaque page sur un gros registre ; la page du
  foyer lit ensemble les membres des répartitions corrigées. Résultats inchangés.
- Un état d'écran falsifié est refusé proprement au lieu de provoquer une erreur du serveur.

### Contenu fonctionnel (LOT-01 à LOT-07)

Comptes privés et joints, registre ligne par ligne avec historique, virements, rapprochement bancaire ;
import de relevés CSV et OFX avec prévisualisation, doublons et annulation ; catégories et classement
automatique local ; tableau de bord, analyses et comparaisons ; charges fixes, abonnements et alertes ;
remboursements de santé et reste à charge ; crédits et tableaux d'amortissement ; patrimoine brut et net ;
foyer et répartition des dépenses communes ; authentification sans inscription publique, double
authentification facultative, journal des actions d'administration.
