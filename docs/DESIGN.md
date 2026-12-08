# Design et ergonomie — référence des lots UX

Référence de la refonte de l'interface (lots UX-01 à UX-08, `ROADMAP.md`). Elle consigne ce que le porteur a
validé définitivement le 2026-12-07, à la clôture de l'audit UX-00 (AD-030) : structure de l'application,
principes des écrans, design system, orientations des maquettes et critères de réception. Lire seulement la
section utile.

Pièces jointes : les maquettes, dans `docs/design/maquettes/` (§6) ; les mesures de l'interface avant la
refonte, dans [design/mesures-de-depart.md](design/mesures-de-depart.md).

## 1. Cadre

- La refonte change la présentation. Elle ne modifie ni règle financière, ni modèle de données, ni migration,
  ni permission, ni adresse : toutes les routes actuelles restent servies, avec les mêmes droits.
- Pile inchangée : Laravel, Blade, Livewire, PostgreSQL. Une feuille de style écrite à la main, sans étape de
  construction ni dépendance nouvelle.
- **Interactions sans script propre** (Q5) : `details`, `popover`, `dialog` et Livewire ; si un cas l'exige,
  une expression Alpine d'une ligne (Alpine est livré avec Livewire). Aucun fichier JavaScript n'est ajouté :
  AD-019 et le test du script unique restent intacts. Chaque changement de vue est essayé dans un navigateur
  sous la politique de sécurité de contenu.
- **Police du système, pictogrammes libres copiés, thème clair seul** (Q4, §5). Le thème sombre est reporté.
- **Ordre des lots** : navigation, registre et catégorisation avant l'accueil.
- **Tests** : un test qui vérifie un texte affiché est mis à jour avec l'écran, jamais affaibli ; les attendus
  financiers ne bougent pas. Chaque libellé modifié est recherché dans les tests et ses affirmations d'absence
  sont réécrites dans le même commit, avec une affirmation de présence à côté quand elle manque. Toute lecture
  de données financières à un endroit nouveau arrive avec son test négatif de confidentialité (`CLAUDE.md`,
  règle 4).
- Une mention exigée par une règle financière reste affichée, même quand l'explication qui l'accompagne est
  repliée, et même si elle coûte une ligne (§3, §7).

## 2. Structure et navigation (Q1)

Onze entrées en trois groupes. Seuls les noms et la disposition changent.

| Nº | Entrée | Groupe | Adresse, inchangée | Nom avant la refonte |
|---|---|---|---|---|
| 1 | Accueil | Au quotidien (groupe sans titre, en tête) | `/` | Tableau de bord |
| 2 | Opérations | Au quotidien | `/transactions` | Transactions |
| 3 | Importer | Au quotidien | `/imports` | Imports |
| 4 | Analyses | Au quotidien | `/analyses` | inchangé |
| 5 | Charges et abonnements | Suivis | `/charges` | inchangé |
| 6 | Santé | Suivis | `/sante` | inchangé |
| 7 | Crédits | Suivis | `/credits` | inchangé |
| 8 | Patrimoine | Suivis | `/patrimoine` | inchangé |
| 9 | Comptes | Organisation | `/comptes` | inchangé |
| 10 | Catégories | Organisation | `/categories` | inchangé |
| 11 | Foyer | Organisation | `/foyer` | inchangé |

Cinq liens quittent le menu, sans que leur page ni leur adresse change :

| Lien actuel | Accès après la refonte |
|---|---|
| Virements `/virements` | Onglet « Virements à confirmer » de l'écran des opérations, avec son compteur |
| Alertes `/alertes` | Cloche de l'en-tête, avec le nombre d'alertes ouvertes, et ligne « Alertes » de la liste « À traiter » de l'accueil |
| Exports `/exports`, Sécurité `/profil/securite`, Administration `/administration/utilisateurs` | Menu de l'utilisateur, en haut à droite, avec « Se déconnecter » ; « Administration » seulement pour un administrateur, comme aujourd'hui |

- **À partir de 1 024 px** : menu latéral. **En dessous** (tablette et téléphone) : barre fixe en bas de
  l'écran — Accueil, Opérations, un bouton « Saisir » (une action, pas une rubrique), Analyses, « Plus ».
  « Plus » ouvre un panneau qui contient les huit autres entrées, puis Exports, Sécurité et la déconnexion.
  Ce sont les mêmes liens, dans le même ordre : seule la feuille de style les place autrement.
- **Mes comptes** (Q3, ajout 5) : sous le menu latéral, le **nom** des comptes que la personne voit, sans
  aucun montant ; chaque nom mène aux opérations du compte. Les comptes archivés n'y sont pas. Test négatif :
  un compte privé n'est jamais listé chez une autre personne.
- **Compteurs** (Q3, ajout 2) : le nombre d'opérations à catégoriser à côté d'« Opérations » ; le nombre
  d'alertes ouvertes sur la cloche, que le menu actuel affiche déjà à côté d'« Alertes ». Ils se mettent à
  jour au chargement de page suivant. Test négatif : l'activité d'un compte privé ne fait bouger aucun
  compteur d'une autre personne. Les maquettes montrent un second compteur, à côté de « Santé » : le rapport
  validé ne prévoit dans le menu que celui d'« Opérations » (§6, « montré, non validé »).
- **Aucun écran ne perd son accès en cours de route.** Le menu à onze entrées, « Mes comptes », le compteur
  d'« Opérations », la cloche et le menu de l'utilisateur arrivent avec la structure, en UX-01 ; l'onglet
  « Virements à confirmer » en UX-02 ; la liste « À traiter » en UX-04. Tant que l'onglet n'existe pas,
  « Virements » garde un accès visible (lien transitoire, à préciser en UX-01 et à rapporter) ; il ne
  disparaît que dans le lot qui livre son remplaçant.
- **Un seul champ de recherche par écran** : celui de l'en-tête sur tous les écrans, sauf le registre, qui
  garde le sien dans sa barre d'outils. Sur téléphone, l'en-tête n'en porte pas.
- **Socle d'accessibilité** : lien d'évitement en premier arrêt de tabulation, un titre de niveau 1 par page,
  repères (`nav`, `main`, `header`), focus visible, page courante annoncée (`aria-current`).
- Les tests qui figent des libellés du menu et leur ordre sont réécrits dans le même commit que le menu.

## 3. Accueil (Q2, Q3, Q8)

L'accueil s'ouvre sur le mois en cours ; le mois précédent est à un geste, par une flèche. L'avis de période
incomplète (R-21) reste au-dessus des chiffres. **Cinq indicateurs prioritaires** ouvrent l'écran. Leurs noms,
leurs définitions et leurs liens vers les opérations sont inchangés (R-19, R-20) ; seul leur rang change.
L'ordre ci-dessous est celui des maquettes : une proposition, que le mandat ne fixe pas (l'écran actuel
présente le solde des flux, puis les liquidités, puis le reste à vivre).

| Rang | Indicateur | Ce qui reste affiché, définition repliée ou non |
|---|---|---|
| 1 | Revenus encaissés | Lien vers ses opérations ; écart avec la période comparée quand elle est permise (ci-dessous) |
| 2 | Dépenses effectuées | Lien vers ses opérations ; même écart |
| 3 | Solde des flux | Entrées de fonds, sorties de fonds et ajustements, à part, chacun avec son lien |
| 4 | Reste à vivre après charges fixes | Nombre de charges fixes comptées et leur total ; rappel qu'il est surestimé s'il en manque une ; nombre de récurrences proposées qui attendent une décision ; « incomplet » sans aucune charge fixe payée (R-20) |
| 5 | Liquidités disponibles | Date du solde et comptes retenus ; un solde inconnu est signalé et le total dit « partiel » (R-20) |

- Reste à vivre, solde des flux et liquidités disponibles restent trois chiffres distincts, chacun avec sa
  définition, jamais présentés comme équivalents (DF-021, R-20). Les définitions passent derrière une aide ;
  les mentions du tableau, elles, restent visibles.
- Disposition : une rangée de cinq sur ordinateur ; deux puis trois sur tablette ; deux, deux, puis un sur
  téléphone.
- **« À traiter »** (Q3, ajout 2) : ce qui attend une décision, avec un nombre par ligne — opérations à
  catégoriser, alertes ouvertes, virements supposés, imports à terminer, dépenses récurrentes proposées,
  remboursements de santé à rattacher. Chaque nombre compte ce que son écran liste déjà : aucune règle
  nouvelle, mais une lecture nouvelle, avec son test négatif.
- **Écarts** (Q3, ajout 3) : sous les revenus et sous les dépenses, l'écart avec le mois précédent et avec le
  même mois un an avant, par le calcul des analyses (R-21). **Pour une période terminée seulement** : tant que
  le mois est en cours, l'accueil n'affiche aucun écart, dit « mois en cours » et renvoie aux analyses (Q8).
- **Graphique des douze mois, à deux séries** (Q3, ajout 4) : la période étudiée en foncé, les douze mois
  précédents en clair ; un mois non terminé ou antérieur aux premières données reste marqué « partiel » (R-21).
- Viennent ensuite les catégories classées, les comptes, puis une bande « Suivis » : abonnements payés,
  dépenses exceptionnelles, reste à charge de santé, capital restant dû, patrimoine net, quote-part des
  dépenses communes, chacun avec son lien.

## 4. Principes validés des autres écrans

### 4.1 Registre des opérations (UX-02)

- Lignes d'une seule hauteur ; saisie repliée derrière un bouton ; recherche, période et filtres actifs en
  pastilles retirables une à une ; un menu d'actions par ligne ; une barre d'actions quand des lignes sont
  cochées ; liste sur deux lignes sur téléphone.
- Onglets : toutes, à catégoriser, virements à confirmer, charges fixes, datées dans le futur.
- **Nombre d'opérations trouvées** en tête de liste (Q3, ajout 9). Les nouveaux totaux du registre et de la
  sélection sont **reportés** : aucun total nouveau n'apparaît dans le registre ni dans la barre de sélection.
- **Le libellé de la banque reste accessible en entier** : le détail d'une ligne le donne, avec la date, le
  compte, la catégorie et sa provenance, l'origine de la ligne et sa note.
- Sur téléphone, le haut de l'écran reste court : six opérations entièrement visibles au premier écran (§7).
- **Catégorie à la saisie manuelle** (Q3, ajout 7) : un champ facultatif. Une catégorie choisie à la saisie est
  un choix manuel : R-18 s'applique aussitôt, et le formulaire l'annonce. Champ vide : comportement actuel.

### 4.2 Catégorisation (UX-03)

**R-18 est conservée intégralement.** L'apprentissage reste automatique et systématique : ni case à cocher,
ni réglage, ni moyen de s'y soustraire.

- Catégorie modifiable depuis la ligne, avec recherche dans les catégories.
- **File « À catégoriser », regroupée par libellé** (Q3, ajout 1) : les opérations sans catégorie que la
  personne voit, regroupées par clé de libellé et par sens, du groupe le plus nombreux au plus rare ; chaque
  groupe donne son nombre d'opérations, leurs dates et leurs comptes, puis un choix de catégorie. Les
  maquettes y ajoutent la somme des montants du groupe, que le rapport décrivait avec l'ajout 1 (« un nombre
  et une somme par libellé »). Les nouveaux totaux du registre étant reportés (§4.1), cette somme est **à
  confirmer par le porteur avant UX-03**.
- Une catégorie n'est proposée d'avance dans la file que dans un cas : la personne a déjà fait ce choix sur
  l'un de ses comptes privés, là où R-18 interdit de l'appliquer seule. La proposition n'est visible que
  d'elle et n'est jamais appliquée sans un geste.
- **Choix manuels** (arbitrage du porteur) : les opérations explicitement sélectionnées et classées sont des
  choix manuels ; les autres suivent automatiquement selon R-18.
- **Bouton « Classer les N » d'un groupe de la file** : deux lectures restent possibles. Lecture proposée,
  celle du rapport : le bouton appelle l'action groupée actuelle sur les N lignes du groupe, qui deviennent
  N choix manuels. Variante que le rapport laissait à trancher : un seul choix manuel, les N − 1 autres
  lignes devenant « apprises ». Un choix manuel n'est jamais remplacé par un recalcul, une ligne apprise
  peut l'être (R-18) : la différence n'est donc pas que d'affichage. **À confirmer par le porteur avant
  UX-03**, avec la revue financière.
- Sont préservés : les choix manuels existants, les provenances (manuelle, apprise, dictionnaire), le sens
  des opérations (une sortie n'enseigne rien à une entrée) et la confidentialité (un choix fait sur un compte
  privé n'enseigne rien aux comptes joints ni aux autres personnes).
- **Avant de valider**, les conséquences sont annoncées : le nombre d'opérations qui suivront, « jamais
  classées à la main ». C'est une information, pas une question. **Après**, le résultat s'affiche à l'endroit
  où l'on vient d'agir, avec un lien vers les opérations modifiées.
- Le nombre annoncé est une lecture nouvelle : il doit être exactement le nombre de lignes que le recalcul
  modifiera (un test compare l'annonce au résultat) et ne rien révéler d'un compte privé (test négatif).

### 4.3 Analyses (UX-05, Q8)

- **R-21 est inchangée** (option A). Les analyses s'ouvrent sur des périodes entières, avec l'avis de période
  incomplète. La comparaison **à date égale** reste « sur demande » : elle devient un bouton visible, à un
  geste, et les dates comparées sont toujours affichées.
- Bascule mois ou année ; n'importe quel mois accessible par deux flèches ; tableau des écarts en euros et en
  pourcentage, trié par écart ; chaque montant mène à ses opérations.
- Le tableau annuel des catégories, mois par mois, est **reporté** (Q3, ajout 6).

### 4.4 Imports (UX-06)

- Étapes visibles (fichier, colonnes, vérification, rapport) ; résumé chiffré avant la confirmation ; lignes
  douteuses isolées, une décision par ligne ; reprise d'un import interrompu depuis l'accueil. Le moteur
  d'import n'est pas modifié.
- **Reprise des réglages** (Q3, ajout 8) : à la lecture d'un CSV, les réglages du dernier import que la
  personne a confirmé sur ce compte sont déjà en place, tous modifiables. La reprise se limite aux imports de
  la personne elle-même (test négatif : les réglages d'un autre membre ne sont jamais repris).
- Lignes invalides et séparateur de milliers : traités par la correction ciblée IMPORT-01 (AD-031 ;
  `FINANCE.md`, R-14 et R-16) — avertissement, motifs, accès aux lignes, retour aux réglages, acceptation
  explicite d'un import partiel, décompte des cinq résultats (créées, rapprochées, doublons certains,
  ignorées, invalides). UX-06 conserve ces éléments, leurs textes et leurs règles ; seule leur présentation
  change.

### 4.5 Écrans de suivi et d'organisation (UX-07)

Mêmes composants partout, formulaires repliés, densité réduite, ce qui attend une décision en tête de chaque
écran.

## 5. Design system (Q4)

Un outil pour lire des chiffres : fond calme, une seule couleur d'action, des montants alignés, la couleur
réservée à ce qui demande une décision. La planche de référence est `docs/design/maquettes/systeme.html`.

### 5.1 Jetons

| Jeton | Valeur | Rôle | Contraste |
|---|---|---|---|
| Encre | `#0F172A` | Texte principal, montants | 17,9:1 |
| Encre secondaire | `#334155` | Texte courant des tableaux | 10,4:1 |
| Atténué | `#475569` | Aides, légendes, en-têtes de colonnes | 7,6:1 |
| Primaire | `#1E40AF` | Action principale, lien, élément actif | 8,7:1 |
| Positif | `#047857` | Entrées d'argent, état réussi | 5,5:1 |
| Négatif | `#B91C1C` | Erreurs, suppression | 6,5:1 |
| Attention | `#92400E` sur `#FEF3C7` | À traiter, à trancher | 6,4:1 sur son fond |
| Bordure de champ | `#64748B` | Contour des champs et des cases | 4,8:1 |
| Série, série douce | `#257DE0`, `#84B9F3` | Graphiques : période étudiée, période comparée | couleurs actuelles, conservées |
| Fond, surface, filet | `#F4F6F8`, `#FFFFFF`, `#E2E8F0` | Plan de page, cartes, séparateurs | sans objet |

Contrastes calculés selon la formule WCAG, sur fond blanc sauf mention ; le seuil AA est de 4,5:1 pour le
texte et de 3:1 pour les contours de champs et les éléments graphiques. Les noms exacts des variables CSS sont
ceux de `docs/design/maquettes/mock.css`, section « Jetons ».

### 5.2 Règles

- **Une dépense n'est pas une erreur.** Les montants restent en encre ; seuls le signe et l'alignement les
  distinguent. Le vert marque une entrée, toujours avec le signe « + ». Le rouge est réservé aux erreurs et
  aux suppressions.
- **Typographie** : police du système, six tailles (12, 13, 15, 18, 22, 28 px), chiffres tabulaires partout
  où des montants s'alignent.
- **Espacements** sur une échelle de 4 à 48 px ; deux rayons (6 et 10 px) ; une seule ombre, réservée aux
  menus et à la barre de sélection.
- **Cibles** : 40 px de haut au minimum. Sur téléphone, les actions principales et la barre du bas offrent
  une cible d'au moins 44 × 44 px.
- **Tableaux** : lignes denses à la souris (38 px), hautes au toucher (46 px et plus).
- **Graphiques** : une teinte, la période étudiée en foncé et la période comparée en clair ; un seul axe ; un
  tableau à côté de chaque graphique ; pas de camembert.
- **Trois largeurs** : liste sur deux lignes et barre du bas sous 720 px ; tableaux et barre du bas de 720 à
  1 023 px ; menu latéral à partir de 1 024 px.
- **État jamais porté par la couleur seule** : chaque pastille a son texte, chaque message son pictogramme,
  chaque écart sa flèche et son signe.
- **Messages** : le résultat d'une action s'affiche à proximité de l'endroit où l'on vient d'agir, visible
  sans défiler.
- **Mouvement** : transitions de 120 ms sur les survols, rien d'autre, et rien du tout si le système demande
  un mouvement réduit.

### 5.3 Pictogrammes

Vingt-neuf pictogrammes, en SVG dans les pages, copiés sans modification du jeu libre Lucide, version
1.88.0 (licence ISC ; certains dérivent de Feather, licence MIT) : provenance et licences dans
`THIRD_PARTY_NOTICES.md` et `docs/design/maquettes/LUCIDE-LICENSE.txt`. Aucune dépendance n'est installée. Un
pictogramme accompagne un texte ou porte un nom accessible ; il n'est jamais le seul porteur d'un état.

Noms Lucide employés par les maquettes : `arrow-down`, `arrow-up`, `bell`, `chart-column`, `check`,
`chevron-down`, `chevron-left`, `chevron-right`, `credit-card`, `download`, `ellipsis`, `funnel`, `heart`,
`house`, `info`, `landmark`, `list`, `lock`, `menu`, `pencil`, `plus`, `repeat`, `search`, `tag`,
`trending-up`, `triangle-alert`, `upload`, `users`, `x`. Un pictogramme ajouté dans un lot vient du même jeu,
à la même version, et complète la ligne de `THIRD_PARTY_NOTICES.md`.

## 6. Maquettes

Onze pages HTML statiques et leur feuille de style, dans `docs/design/maquettes/`. Elles s'ouvrent dans un
navigateur depuis un clone du dépôt, sans serveur : aucun script, aucun appel extérieur. Leurs chiffres et
leurs libellés sont inventés. Elles montrent une direction validée, pas un comportement vérifié ; quelques
éléments qu'elles montrent ne sont pas validés (liste plus bas).

| Fichier | Ce qu'il montre |
|---|---|
| `accueil.html` | Accueil : cinq indicateurs, « À traiter », graphique à deux séries, catégories, comptes, suivis |
| `plus.html` | Le même écran, panneau « Plus » de la barre du bas ouvert |
| `operations.html` | Registre : onglets, recherche, période, filtres en pastilles, nombre d'opérations |
| `operations-detail.html` | Détail d'une ligne ouvert : libellé de la banque en entier, provenance, origine, note |
| `operations-categorie.html` | Choix d'une catégorie depuis la ligne, avec l'annonce des opérations qui suivront |
| `operations-selection.html` | Lignes cochées et barre d'actions |
| `categoriser.html` | File « À catégoriser », regroupée par libellé |
| `analyses.html` | Analyses d'un mois : comparaison, écarts, catégories |
| `analyses-annee.html` | Analyses d'une année, après le choix « à date égale » |
| `import.html` | Import : étapes, résumé chiffré, lignes à décider |
| `systeme.html` | Planche du design system : couleurs, typographie, composants, règles |

Ajustements demandés par le porteur à la validation, et ce que les maquettes en font :

| Ajustement | Dans les maquettes |
|---|---|
| Éviter la duplication des champs de recherche | Un champ par écran (§2) |
| Conserver l'accès aux libellés bancaires complets | Détail de ligne (`operations-detail.html`) |
| Réduire l'encombrement du haut du registre sur téléphone | Première opération à 322 px du haut, contre 557 px dans la première version |
| Six opérations visibles au premier écran sur téléphone | Six, mesurées (§7) |
| Conserver les informations financières obligatoires et les avertissements | Mentions de R-20 visibles sous chaque indicateur, définition repliée ou non (§3) |
| Actions principales d'au moins 44 × 44 px sur téléphone | Boutons, champs, listes, boutons à pictogramme et barre du bas à 44 px ; cibles secondaires à 40 px |
| Supprimer les fonctionnalités reportées | Retirés : tableau annuel des catégories, totaux du registre et de la sélection |

**Montré par les maquettes, non validé.** Ces éléments ne figurent pas parmi les neuf ajouts arbitrés en Q3.
Le rapport en évoque deux dans ses parcours proposés — la plus forte hausse en tête des analyses, la
suggestion tirée des choix précédents — sans les avoir soumis à un arbitrage. Aucun n'existe dans
l'application. Ils ne se réalisent pas sans arbitrage du porteur, à demander avant le lot concerné :

| Maquette | Élément | Pourquoi il demande un arbitrage | Lot concerné |
|---|---|---|---|
| `analyses-annee.html` | « Moyenne mensuelle… sur 11 mois terminés », « Mois le plus dépensier » | Chiffres nouveaux ; une moyenne demande une règle d'arrondi | UX-05 |
| `analyses.html` | « Plus forte hausse », « Plus forte baisse » | Mise en avant nouvelle, tirée du tableau des écarts | UX-05 |
| `import.html` | Colonne « Catégorie proposée », « 34 catégorisées d'après vos choix · 7 à catégoriser » | Catégorisation calculée avant la confirmation : comportement nouveau de l'import | UX-06 |
| `accueil.html`, `plus.html` | « 9 libellés · 196,00 € en novembre » ; « Remboursements de santé attendus · Depuis plus de 30 jours » | Somme et critère d'ancienneté nouveaux ; le rapport compte les « remboursements à rattacher », que l'écran « Santé » liste déjà | UX-04 |
| `operations-categorie.html` | « Suggestion… d'après 14 opérations » | Lecture nouvelle : une proposition et un décompte tirés de choix antérieurs, là où R-18 n'a pas classé la ligne | UX-03 |
| `categoriser.html` | Somme des montants de chaque groupe | Décrite avec l'ajout 1, mais les nouveaux totaux du registre sont reportés : à confirmer (§4.2) | UX-03 |
| toutes | Compteur à côté de « Santé » dans le menu | Le rapport ne prévoit dans le menu que le compteur d'« Opérations » | UX-01 |

Ce que les maquettes ne montrent pas : la sélection de plusieurs lignes sur téléphone (non dessinée) ; les
analyses dans leur état par défaut pour une période en cours, par périodes entières ; un mois en cours sur
l'accueil (elles montrent un mois terminé) ; les écrans de suivi et d'organisation. Les cartes de l'accueil
y sont plus légères que ce que §3 exige : ni ajustements ni liens sous le solde des flux, pas de lien vers
les charges fixes comptées, pas de « dépenses exceptionnelles » dans la bande « Suivis ».

## 7. Critères de réception

Objectifs mesurables validés par le porteur. « Avant » est mesuré sur l'interface actuelle
(`design/mesures-de-depart.md`, dont §1.6 pour les lignes du registre) ; « Maquette » sur les maquettes
ajustées, par le même procédé. Sauf mention, les valeurs se lisent dans l'ordre ordinateur (1440 × 900),
tablette (820 × 1180), téléphone (390 × 844).

**Tout écart à un objectif est signalé explicitement**, avec sa raison, dans le compte rendu du lot. Une cible
n'est jamais ajustée après coup sans que le porteur le sache. Aucune cible ne prime sur l'exactitude
financière, la confidentialité ou l'accessibilité.

### 7.1 Densité du registre

Liste par défaut de 50 opérations, tous comptes.

| Mesure | Avant | Maquette | Cible | Lot |
|---|---|---|---|---|
| Opérations entièrement visibles au premier écran | 0 / 0 / 0 | 10 / 12 / 6 | ≥ 10 / ≥ 12 / ≥ 6 | UX-02 |
| Hauteur médiane d'une ligne | 140 / 164 / 302 px | 41 / 46 / 66 px | ≤ 44 / ≤ 48 / ≤ 68 px | UX-02 |
| Position de la première opération, en écrans depuis le haut | 1,14 / 1,05 / 2,79 | 0,44 / 0,39 / 0,38 | ≤ 0,45 / ≤ 0,40 / ≤ 0,42 | UX-02 |
| Longueur de la page de 50 opérations, en écrans | 9,5 / 8,2 / 20,6 | ≈ 2,9 / 2,5 / 4,6, calculé | ≤ 3,5 / ≤ 3,0 / ≤ 5,5 | UX-02 |
| Éléments actionnables par ligne | 5,1 | 3 | ≤ 3 | UX-02 |

### 7.2 Rapidité de catégorisation

Tâches de l'audit, rejouées par le même script. Un geste est un clic ou un toucher ; un choix dans une liste
déroulante en compte deux. Défilement en écrans, ordinateur puis téléphone.

| Tâche ou mesure | Avant | Cible | Lot |
|---|---|---|---|
| Retrouver une opération par un mot et changer sa catégorie | 4 gestes, 1 saisie · 0,7 / 2,4 écrans | ≤ 3 gestes, 2 saisies · 0 / ≤ 0,5 écran | UX-02, UX-03 |
| Classer dix opérations de dix libellés différents, une à une | 33 gestes · 3,0 / 8,2 écrans | ≤ 21 gestes · ≤ 1,0 / ≤ 2,0 écrans | UX-03 |
| Classer dix opérations cochées dans une même catégorie | 18 gestes · 2,2 / 8,3 écrans | ≤ 15 gestes · ≤ 0,5 / ≤ 2,0 écrans | UX-03 |
| Classer toutes les opérations d'un même libellé depuis la file | non mesuré : la file n'existe pas | ≤ 3 gestes par libellé, quel que soit le nombre d'opérations | UX-03 |
| Entrées à parcourir pour trouver une catégorie | 63, sans recherche | la catégorie voulue parmi les 8 premières après trois lettres, pour chacune des 64 catégories du jeu | UX-03 |
| Parcours où le nombre d'opérations qui suivront (R-18) est annoncé avant la validation | aucun | tous : ligne, lot, file, saisie | UX-02, UX-03 |
| Message de résultat visible sans défiler après une catégorisation | non : écrit en haut de la page | oui, dans tous les parcours, aux trois tailles | UX-01 |

### 7.3 Défilements et accueil

Hauteur à faire défiler pour amener la cible au centre de la fenêtre, en écrans, ordinateur puis téléphone.

| Mesure | Avant | Cible | Lot |
|---|---|---|---|
| Tâche la plus coûteuse des douze | 7,0 / 18,8 | aucune au-delà de 1,5 / 4,0 | UX-08 |
| Somme des parcours mesurés (les douze tâches et la variante 2b ; la variante 11b n'est pas comptée) | 31,2 / 106,7 | ≤ 10 / ≤ 35 | UX-08 |
| Importer le relevé suivant | 8 gestes · 1,6 / 8,5 | ≤ 5 gestes, plus un par ligne douteuse · ≤ 0,5 / ≤ 3,0 | UX-06 |
| Trouver la catégorie qui a le plus augmenté et voir ses opérations | 8 gestes · 4,7 / 15,7 | ≤ 4 gestes · ≤ 1,0 / ≤ 3,0 | UX-05 |
| Lire le reste à vivre et sa composition | 5 gestes · 3,1 / 11,0 | ≤ 1 geste · 0 / ≤ 0,5 | UX-04 |
| Rattacher un remboursement de santé | 2 gestes · 7,0 / 18,8 | 2 gestes · ≤ 0,5 / ≤ 1,0 | UX-07 |
| Premier chiffre de l'accueil, en écrans depuis le haut (trois tailles) | 0,80 / 0,76 / 1,59 | ≤ 0,30 aux trois tailles (maquette : 0,17 / 0,12 / 0,16) | UX-04 |
| Les cinq indicateurs prioritaires entièrement dans le premier écran | non : le reste à vivre est à 905 px du haut sur ordinateur, 2 399 px sur téléphone | 5 sur 5 aux trois tailles (maquette : 5 sur 5) | UX-04 |
| Écrans par défaut de plus de 3,5 écrans d'ordinateur | 7 sur 18 | 0 | UX-07 |
| Écrans par défaut de plus de 6 écrans de téléphone | 10 sur 18 | 0 | UX-07 |

### 7.4 Interactions sur téléphone

Fenêtre de 390 × 844 px, au toucher.

| Mesure | Avant | Maquette | Cible | Lot |
|---|---|---|---|---|
| Part du premier écran occupée par la navigation | 40 %, 338 px | 14 % | ≤ 15 % | UX-01 |
| Touchers pour atteindre n'importe quel écran | 1, dans un menu de 16 liens sur huit lignes | 1 ou 2 | ≤ 2, depuis la barre du bas | UX-01 |
| Cibles du registre de moins de 24 × 24 px | 94 sur 404 | 0 sur 21 | 0, liens dans une phrase exceptés | UX-02 |
| Taille des cibles | 397 sur 404 sous 44 px de haut | 3 sur 21 à 40 px (secondaires), aucune en dessous | ≥ 44 × 44 px pour la barre du bas et les actions principales ; ≥ 40 px de haut pour les autres, liens dans une phrase exceptés | UX-01, UX-02 |
| Cases à cocher du registre | 13 px | zone de 40 px sur tablette ; non dessinées sur téléphone | zone de toucher ≥ 40 px | UX-02 |
| Saisir une dépense | 4 gestes, 2 champs · 2,5 écrans défilés · sans catégorie | — | ≤ 4 gestes, catégorie comprise · aucun défilement | UX-02 |
| Tableaux lus en pile sans libellé de colonne | 47 : tous les tableaux des vues, comptés dans le code | — | 0 | UX-01, UX-07 |
| Débordement horizontal de la page | 5 écrans entre 641 et 1 024 px | 0 sur les pages mesurées, aux trois tailles | 0 à 360, 390, 768, 820, 1 024, 1 280 et 1 440 px | UX-01 |

### 7.5 Clavier et structure

| Mesure | Avant | Cible | Lot |
|---|---|---|---|
| Arrêts de tabulation avant le contenu | 17 | 1, le lien d'évitement | UX-01 |
| Pages par défaut signalées par axe-core | 8 sur 75 | 0 | UX-01, UX-08 |

### 7.6 Écarts déjà connus à la clôture de UX-00

- **Accueil sur téléphone** : avec cinq indicateurs, la liste « À traiter » commence à 724 px du haut ; seul
  son titre tient dans le premier écran (784 px utiles au-dessus de la barre du bas). C'est la conséquence
  annoncée du choix de cinq indicateurs.
- **Accueil, « 5 sur 5 »** : mesuré sur des cartes plus légères que ce que §3 exige (§6). Sur téléphone, la
  dernière carte finit à 708 px pour 784 px utiles : les mentions et les liens manquants peuvent coûter des
  lignes. À remesurer en UX-04, avec les cartes complètes ; les mentions obligatoires priment sur la cible.
- **Registre sur téléphone** : trois cibles secondaires mesurent 40 px de haut (deux pastilles de filtre et
  « Tout effacer ») : conformes à la cible des actions secondaires, sous celle des actions principales.
- **Ordinateur** : les maquettes gardent de nombreuses cibles sous les 40 px de la règle (§5.2). Sur le
  registre, 35 cibles sur 71 : 13 cases à cocher de 24 × 24 px, 11 sélecteurs de catégorie et « Tout
  effacer » à 28 px de haut, 2 pastilles de filtre, 2 petits boutons et 4 noms de comptes à 32 px, 2 flèches
  de période de 38 × 38 px. Sur les autres pages : aides « Définition » de 24 × 24 px, liens de tableau à
  28 px, choix de l'import à 30 px, onglets de période à 34 px. Aucune cible mesurée n'est sous 24 × 24 px. La règle
  des 40 px et celle des lignes de 38 px à la souris ne se tiennent pas ensemble pour une cible placée dans
  une ligne : à trancher en UX-01, et à rapporter au porteur comme écart ou comme règle précisée.
- **Import sur téléphone** : deux lignes visibles au premier écran, première ligne à 0,61 écran. Aucune
  cible ne porte sur cette mesure ; à reprendre en UX-06.
- **Sélection multiple sur téléphone** : non dessinée ; la cible des cases à cocher n'y est donc pas vérifiée.
- La longueur de page du registre est calculée : les maquettes ne montrent que douze lignes.

## 8. Vérification à chaque lot

- Tous les écrans du lot sont vérifiés dans un navigateur à 1440 × 900, 820 × 1180 et 390 × 844, et l'absence
  de débordement horizontal aux sept largeurs de §7.4, sous la politique de sécurité de contenu.
- Les mesures de ses écrans sont refaites avant et après, sur le même jeu synthétique, par le même procédé ;
  UX-08 les refait toutes et dit chaque objectif atteint ou manqué.
- Les essais en navigateur restent des scripts hors dépôt, rejoués et rapportés à chaque lot ; leur entrée
  dans le dépôt et dans la CI se décide en UX-08 (Q6).
- **Contrôle des textes affirmés absents** (Q6, option A, autorisé pour UX-01 dans le périmètre d'AD-030) : un
  texte littéral qu'un test affirme absent d'une page doit exister dans ce que l'application affiche ou dans
  les données que les tests créent ; sinon l'affirmation ne peut plus échouer et le contrôle la refuse. C'est
  un filet de sécurité : il ne remplace jamais les tests de confidentialité, dont les vérifications positives
  et négatives, les attendus financiers et la capacité effective d'échouer sont conservés.
- `make ci` avant chaque publication, puis les trois jobs de la CI GitHub ; une revue indépendante,
  proportionnée au périmètre, par lot.

## 9. Limites connues

- **L'audit n'a pas observé d'utilisateurs.** C'est une expertise mesurée ; les essais des utilisateurs sont
  prévus en UX-08. Si leurs gênes principales sont ailleurs, l'ordre des lots change.
- **Un seul navigateur** (Chromium sans écran) : ni Safari, ni Firefox, ni téléphone réel, ni lecteur d'écran
  réel. Le contrôle automatique d'accessibilité ne détecte qu'une partie des défauts.
- **Un seul foyer synthétique.** Les décomptes de gestes sont ceux du chemin le plus court suivi par un
  script ; la hauteur défilée est un modèle, qui sous-estime ; aucun temps humain n'est mesuré.
- **Les maquettes sont des images fixes** en HTML et CSS, avec des chiffres inventés : les décomptes « après »
  sont des estimations jusqu'à la mesure de chaque lot.
- **Scripts de mesure, générateur du jeu synthétique et captures hors dépôt.** Ils sont dans deux archives
  remises au porteur — celle de l'audit (151 fichiers) et celle des maquettes ajustées, avec le script de
  leurs mesures —, ni dans Git ni dans une sauvegarde ; les 592 captures de l'audit (217 Mo) ne sont pas
  conservées et se refont. Les scripts portent les chemins de la session d'audit et n'ont tourné
  que là. Sans cette archive, refaire les mesures demande de réécrire les scripts à partir des méthodes
  décrites dans `design/mesures-de-depart.md`.
- **Contrôle des textes absents** : un filet, pas une preuve. Il dit qu'un texte existe dans le dépôt, pas
  qu'il est sur la page testée. À l'essai, hors dépôt, sur cinq libellés renommés : deux signalés aussitôt, un
  après correction des autres tests, deux jamais (l'ancien libellé subsistait ailleurs dans le code). Il ne lit
  pas les autres façons d'affirmer une absence. La règle de lot de §1 reste donc nécessaire.
- **Skill UI UX Pro Max** : employé hors dépôt, à une version épinglée (`UPSTREAM.md` §12). Ses
  recommandations ont été triées ; une partie contredisait les contraintes du projet.
- **Série claire des graphiques** : `#84B9F3` a un contraste de 2,06:1 sur blanc, sous le seuil de 3:1 des
  éléments graphiques. Les deux bleus actuels sont conservés tels que validés ; chaque graphique est doublé
  de son tableau. À réexaminer à la passe d'accessibilité de UX-08.
- **Séparateur de milliers à l'import** : traité par IMPORT-01 (AD-031) ; limites restantes dans `FINANCE.md` §5.
