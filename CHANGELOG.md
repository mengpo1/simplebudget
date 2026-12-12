# Journal des modifications

Ce qui change d'une version à l'autre, pour la personne qui installe ou utilise SimpleBudget. Le détail par
lot de développement est dans [docs/ROADMAP.md](docs/ROADMAP.md) ; les prérequis, l'installation, la mise à
jour et les limites connues de la version courante sont dans
[docs/NOTES-DE-VERSION.md](docs/NOTES-DE-VERSION.md). Les numéros suivent le
[versionnage sémantique](https://semver.org/lang/fr/).

## Depuis la version candidate — non publié

Modifications faites après la validation de la `1.0.0-rc.1`. Le numéro de version n'est pas modifié.

### Modifié (UX-04, accueil)

- **Le mois en tête, entre deux flèches** : « Mois précédent » et « Mois suivant » (pas de flèche au-delà du
  mois en cours). « Période et comptes » est replié et s'ouvre d'un clic ; les choix de période et de comptes
  sont les mêmes qu'avant.
- **Cinq indicateurs sur une rangée** (deux puis trois sur tablette, deux, deux puis un sur téléphone) :
  revenus encaissés, dépenses effectuées, solde des flux, reste à vivre après charges fixes, liquidités
  disponibles. Les entrées et sorties de fonds et les ajustements ne sont plus des tuiles à part : ils sont
  sous le solde des flux. Chaque définition s'ouvre par le bouton « ? » à côté du nom. Aucun calcul ne change.
- **Écarts sous les revenus et les dépenses d'un mois terminé** : le pourcentage par rapport au mois précédent
  et au même mois un an plus tôt, avec le montant de ce mois-là, et « — période incomplète » quand ses
  données le sont. Un écart depuis 0 n'est pas calculé. Pendant le mois en cours, pour une année ou une
  période personnalisée, une phrase renvoie à la comparaison des analyses.
- **Nouveau : le bloc « À traiter »**, qui remplace la tuile « Alertes à traiter » : six nombres, chacun lien
  vers sa page (opérations à catégoriser, alertes ouvertes, virements supposés, imports à terminer, dépenses
  récurrentes proposées, remboursements de santé à rattacher). Ils comptent tous les comptes que vous voyez,
  quels que soient les comptes cochés.
- **Nouveau : « Dépenses sur douze mois »**, les douze mois qui finissent par le mois affiché, à côté des
  mêmes mois un an plus tôt. Un mois non terminé ou antérieur aux premières données d'un compte est
  « partiel » ; un mois sans aucune donnée n'a pas de barre et le tableau dit « aucune donnée » (ce n'est pas
  zéro dépense). Chaque barre mène aux dépenses du mois ; « Voir les chiffres » ouvre le tableau.
- **Ordre de la page** : puis « Où va l'argent », « Mes comptes » et « Suivis » (abonnements, dépenses
  exceptionnelles, reste à charge santé, capital restant dû, patrimoine net, quote-part des dépenses communes).

### Modifié (UX-03, catégorisation)

- **Changer la catégorie d'une opération en deux gestes** : un clic sur la catégorie de la ligne ouvre une
  recherche ; quelques lettres, et la première catégorie trouvée se valide d'un clic ou par « Entrée ». Sur
  téléphone aussi, sans passer par le détail de la ligne. Sans rien taper, toute la liste est proposée,
  catégories et sous-catégories.
- **Nouveau : la file « À catégoriser »**, sous l'onglet du même nom. Les opérations sans catégorie y sont
  regroupées par libellé et par sens (sorties et entrées séparées), du groupe le plus nombreux au plus rare,
  avec leur nombre, leur montant total, leurs dates et leurs comptes. « Classer les N opérations » fait de
  chacune un choix fait à la main. Une catégorie n'est proposée d'avance qu'à la personne qui l'a déjà choisie
  pour ce libellé sur l'un de ses comptes privés, et n'est jamais appliquée sans validation.
- **Ce qu'un choix fera est annoncé avant d'être enregistré**, pour une ligne, pour des lignes cochées et
  dans la file comme à la saisie : combien d'autres opérations prendront la catégorie, combien seront
  classées autrement ou redeviendront non catégorisées, combien garderont leur catégorie avec une autre
  provenance. Le message d'après donne les mêmes nombres — l'ancien « N autre(s) ont suivi » les confondait —
  et un lien liste les opérations modifiées. Si ces opérations ont changé entre-temps, rien n'est écrit :
  l'annonce est mise à jour et il faut valider de nouveau.
- **Catégorie de l'autre genre choisie à la main** : depuis une ligne, pour des lignes cochées et pour un
  groupe de la file, un avertissement dit avant l'enregistrement combien d'entrées d'argent compteront comme
  des remboursements, combien de sorties d'argent diminueront les revenus de la catégorie et combien
  d'opérations de montant nul ne compteront dans aucun total — un nombre par cas, jamais un avertissement
  global. Un choix dont l'avertissement n'a pas été affiché, ou ne vaut plus, n'est pas enregistré : il
  s'affiche, et il faut valider de nouveau. La saisie avertissait déjà ; la règle (R-19) ne change pas.
- **Catégories archivées** : rendre aux règles une opération qu'elles classaient déjà sous une catégorie
  depuis archivée ne lui retire plus cette catégorie (elle la perdait). Retirer un choix fait à la main sous
  une catégorie archivée reste possible : l'écran prévient d'abord que cette catégorie ne pourra plus lui
  être donnée tant qu'elle n'est pas remise en service.
- **Opération saisie sans catégorie** : le message d'enregistrement nomme la catégorie que les règles lui ont
  donnée et sa provenance, et dit ce que l'opération est réellement quand cette catégorie est de l'autre
  genre (un remboursement, par exemple).
- **Écran « Catégories » réorganisé** : par genre, chaque catégorie suivie de ses sous-catégories, pastilles
  « Commune », « Privée », « Archivée » ; création derrière « Nouvelle catégorie ». Aucune fonction retirée.
- **Deux membres qui classent au même instant** des opérations de même libellé ne se bloquent plus l'un
  l'autre : le second attend le premier un quart de seconde au plus ; au-delà, rien n'est écrit pour lui et
  l'écran lui demande de valider de nouveau. Un choix fait sur un compte privé ne retient rien de ce que voient
  les autres membres. Aucune règle de catégorisation n'est modifiée, aucun calcul non plus ; aucune migration.

### Modifié (UX-02, registre des opérations)

- **Écran « Opérations » redessiné** : une opération par ligne — date, libellé, catégorie, compte, montant —,
  quatorze opérations à l'écran sur un ordinateur au lieu d'aucune en entier, six sur un téléphone, où chaque
  opération tient sur deux lignes. Aucune adresse ne change, aucune fonction n'est retirée, aucun calcul n'est
  modifié.
- **Onglets** : « Toutes », « À catégoriser », « Virements à confirmer », « Charges fixes », « Datées dans le
  futur ». « Virements » quitte le menu : la page des virements est l'onglet « Virements à confirmer », à la
  même adresse.
- **Retrouver une opération** : la recherche trouve un mot du libellé ou un montant exact (« 45,90 », avec ou
  sans signe, avec ou sans « € »), sur l'écran « Opérations » comme depuis l'en-tête ; l'export des opérations
  filtrées suit la même recherche. Un filtre écrit dans l'adresse est lu comme le texte qu'il est.
  Les flèches font défiler les mois ; les autres filtres sont derrière « Filtres », et chaque filtre en
  vigueur est une pastille que l'on retire d'un clic. Le nombre d'opérations trouvées est écrit en tête.
- **Saisie d'une opération** : le formulaire s'ouvre par « Saisir », à toutes les largeurs (ou par le « + » de
  la barre du bas), et reste ouvert pour l'opération suivante. **Nouveau** : une catégorie facultative. Une
  catégorie choisie à la saisie est un choix fait à la main ; le formulaire dit, avant l'enregistrement, ce
  qu'il fera aux autres opérations de même libellé — combien prendront cette catégorie, combien seront
  classées autrement ou redeviendront non catégorisées, combien garderont leur catégorie avec une autre
  provenance — et rien n'est enregistré qui n'ait été annoncé : si l'annonce ne vaut plus, elle est mise à
  jour et il faut valider de nouveau. Une catégorie de l'autre genre est annoncée pour ce qu'elle fait — un
  remboursement, ou un revenu diminué — et l'opération n'est enregistrée qu'après cet avertissement ; une
  opération de montant nul, qui ne compte dans aucun total, n'est annoncée ni comme l'un ni comme l'autre.
- **Détail d'une ligne** : le bouton « … » ouvre le libellé en entier, la nature, la catégorie et qui l'a
  choisie, la répartition, l'origine de la ligne — le relevé importé qui l'a créée, même annulé depuis, ceux
  qui l'ont retrouvée, et le libellé donné par la banque, ou la saisie dans l'application — et toutes les
  actions de la ligne (modifier, charge fixe, suivre, exceptionnelle, corriger la répartition, supprimer).
- **Plusieurs lignes à la fois** : cocher des lignes fait apparaître une barre — catégoriser, marquer,
  exporter. Sur téléphone, un bouton montre les cases à cocher.
- **Cibles** : dans une ligne du registre, la case à cocher, la catégorie et le bouton « … » offrent 40 px au
  moins, 44 px au toucher.

### Modifié (UX-01, premier lot de la refonte de l'interface)

- **Nouvelle structure de toutes les pages** : menu à gauche sur un écran large ; sur tablette et téléphone,
  barre en bas de l'écran (« Accueil », « Opérations », saisir une opération, « Analyses », « Plus »). Le
  menu compte onze entrées en trois groupes. Aucune adresse ne change, aucune fonction n'est retirée.
- **Trois écrans changent de nom** : « Tableau de bord » devient « Accueil », « Transactions » devient
  « Opérations », « Imports » devient « Importer ».
- **Alertes, exports, sécurité, administration, déconnexion** quittent le menu : la cloche de l'en-tête
  ouvre les alertes et en donne le nombre ; les quatre autres sont dans le menu au nom de la personne (à la
  fin de « Plus » sur tablette et téléphone). « Virements » reste dans le menu, sous « Opérations ».
- **Nouveau** : sous le menu, « Mes comptes » — le nom des comptes en service, sans montant ; à côté
  d'« Opérations », le nombre d'opérations à catégoriser ; dans l'en-tête, une recherche d'opérations par
  leur libellé. Chacun ne montre que ce que la personne voit déjà.
- **Le résultat d'une action reste dans la fenêtre**, où que l'on soit dans la page, au lieu d'être écrit
  tout en haut.
- **Tableaux** : sur tablette et ordinateur, un tableau plus large que l'écran défile dans son cadre, avec
  ses en-têtes de colonnes ; la page ne défile plus de côté. Sur téléphone, chaque ligne est écrite en pile
  et chaque valeur suit le nom de sa colonne : aucun montant n'est à chercher en faisant glisser le tableau,
  aucun ne se lit sans son libellé.
- **Import d'un relevé** : l'avertissement des lignes qui ne peuvent pas être importées, le message sur le
  séparateur de milliers et le refus d'un relevé sans rien à confirmer gardent leurs mots et leur place, et
  portent un pictogramme. Sur téléphone, le rapport d'un import écrit chaque chiffre à côté de son nom.
- **Accessibilité** : lien « Aller au contenu » en premier arrêt de tabulation, un titre principal par
  page, focus visible partout, page courante annoncée, tableaux nommés, cibles tactiles agrandies.
- **Pages d'erreur en français** (page introuvable, accès refusé, page expirée, trop de demandes, erreur du
  serveur, maintenance…), sans détail technique.
- **Navigateur** : les menus « Plus » et celui de l'utilisateur demandent un navigateur de 2024 ou plus
  récent (Chrome ou Edge 114, Safari 17, Firefox 125).
- Texte un peu plus petit qu'avant (15 px au lieu de 16 ; 13 px dans les tableaux), selon l'échelle validée.
- Aucune opération de schéma, aucun changement de calcul, de permission ni d'export.

### Corrigé (IMPORT-01)

- **Séparateur de milliers d'un relevé CSV** : il est proposé d'après tous les montants du fichier quand ils
  ne laissent aucun doute, et demandé sinon ; il n'est plus réglé d'avance sur « Aucun ». Les profils
  enregistrés s'appliquent tels quels : un écart avec le fichier est signalé, jamais corrigé d'office.
  L'espace fine entre les milliers est lue comme une espace.
- **Lignes invalides** : la prévisualisation les annonce — nombre, motifs, accès direct, retour aux réglages
  de lecture — et dit que ses totaux ne les comptent pas. Importer un relevé sans elles demande une
  acceptation explicite ; un relevé dont aucune ligne ne se lit ne se confirme pas. Auparavant, un relevé
  dont les montants de mille euros ou plus n'étaient pas lus se confirmait sans avertissement.
- **Résultat d'un import** : le rapport et l'historique comptent à part cinq résultats — créées,
  rapprochées, doublons certains, ignorées, invalides —, au lieu de réunir les lignes ignorées et invalides
  d'une part, les lignes rapprochées et les doublons certains d'autre part.
- **Relevé OFX sans opération** : il s'importe comme avant s'il donne le solde du compte avec sa date ; s'il
  ne donne ni opération ni solde daté, il est refusé dès l'envoi au lieu de devenir un import vide.

## 1.0.0-rc.1 — version candidate, non publiée

Première version proposée comme stable, validée comme version candidate par le porteur le 2026-12-04. Elle
est « candidate » parce qu'elle n'a été vérifiée que sur des données synthétiques et des installations
d'essai : elle ne deviendra `1.0.0` que sur décision du porteur. Aucune étiquette Git, aucune release et
aucune image ne sont publiées.

### Ajouté (LOT-08)

- **Exports** : le registre en CSV ou en JSON (opérations cochées, ou toutes les opérations filtrées) et
  l'ensemble des données financières d'une personne en JSON versionné. Un export ne contient que ce que son
  auteur voit à l'écran ; les cellules de texte du CSV sont protégées contre l'exécution de formules dans un
  tableur ; chaque opération exportée dit si elle est datée dans le futur — elle ne compte alors dans aucun
  total avant son jour ([docs/EXPORTS.md](docs/EXPORTS.md)).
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
- **« Rester connecté »** : trente jours au plus, au lieu de quatre cents — le serveur refuse lui-même une
  connexion mémorisée plus ancienne ; sans effet pour un compte protégé par la double authentification, dont
  chaque connexion demande le code. Les connexions mémorisées par une version précédente ne sont plus
  reconnues : chacun se reconnecte une fois après la mise à jour.
- **Révocation des accès** : désactiver un compte, le réactiver ou réinitialiser son mot de passe ferme ses
  sessions, annule son « rester connecté » et abandonne une connexion restée en attente du code de double
  authentification, quel que soit l'instant ; confirmer la double authentification ferme les autres sessions
  du compte.
- **Base de données** : une opération de schéma, appliquée au premier démarrage — une colonne vide ajoutée
  aux utilisateurs. Aucune donnée existante n'est modifiée.
- **Restauration** : `restore.sh switch` refuse de mettre en service une sauvegarde quand la clé `APP_KEY`
  de l'installation est constatée différente de celle de la sauvegarde (code 18), avant toute confirmation
  et tout arrêt ; la sauvegarde reste consultable dans la base d'attente. `load` et `switch` affichent l'un
  de trois états : clé vérifiée, différente, non vérifiable. L'option `--allow-different-key`, distincte de
  la confirmation, lève ce refus pour un essai isolé. Une seule restauration à la fois par installation
  (code 19 ; `flock` est désormais requis sur l'hôte pour restaurer). Une archive déchiffrée laissée par un
  arrêt brutal est supprimée par la commande suivante, qui le dit. Les libellés « Clé APP_KEY : … » ont
  changé.

### Contenu fonctionnel (LOT-01 à LOT-07)

Comptes privés et joints, registre ligne par ligne avec historique, virements, rapprochement bancaire ;
import de relevés CSV et OFX avec prévisualisation, doublons et annulation ; catégories et classement
automatique local ; tableau de bord, analyses et comparaisons ; charges fixes, abonnements et alertes ;
remboursements de santé et reste à charge ; crédits et tableaux d'amortissement ; patrimoine brut et net ;
foyer et répartition des dépenses communes ; authentification sans inscription publique, double
authentification facultative, journal des actions d'administration.
