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
  disparaît que dans le lot qui livre son remplaçant. *Fait en UX-02 : l'onglet est livré, avec son
  compteur, et le lien transitoire est retiré du menu (§10.2).*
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

- **Catégorie modifiable depuis la ligne, avec recherche dans les catégories** : le nom de la catégorie d'une
  ligne mène au champ où l'on en cherche une, à sa place. La première trouvée est mise en avant, avec ce que
  la choisir fera ; « Entrée » ou un clic la valide. « Entrée » dans le champ vide ouvre la liste entière,
  par genre, une ligne par catégorie et ses sous-catégories. Sous 720 px, le champ est dans le détail de la
  ligne. Réalisé en UX-03 (§10.3).
- **File « À catégoriser », regroupée par libellé** (Q3, ajout 1) : les opérations sans catégorie que la
  personne voit, regroupées par clé de libellé et par sens, du groupe le plus nombreux au plus rare ; chaque
  groupe donne son libellé, son sens, son nombre d'opérations, leur montant total, leurs dates et leurs
  comptes, puis un choix de catégorie. Entrées et sorties ne sont jamais dans un même groupe.
  **Montant du groupe : arbitré par le porteur** (mandat UX-03 du 2026-12-12, Q2) — en centimes entiers, sur
  les seules opérations visibles du groupe ; les nouveaux totaux du registre et de sa sélection restent
  reportés (§4.1).
- Une catégorie n'est proposée d'avance dans la file que dans un cas : la personne a déjà fait ce choix sur
  l'un de ses comptes privés, là où R-18 interdit de l'appliquer seule. La proposition n'est visible que
  d'elle et n'est jamais appliquée sans un geste. **Arbitré (Q3)** : la file dit d'où vient la proposition,
  sans décompte des opérations qui y ont contribué ; aucun nouvel algorithme de suggestion.
- **Choix manuels** (arbitrage du porteur) : les opérations explicitement sélectionnées et classées sont des
  choix manuels ; les autres suivent automatiquement selon R-18.
- **Bouton « Classer les N opérations » d'un groupe de la file : arbitré (Q1)** — les N opérations du groupe
  deviennent N choix manuels ; les autres opérations de même libellé suivent selon R-18. La variante d'un
  seul choix manuel suivi de N − 1 lignes apprises est écartée.
- Sont préservés : les choix manuels existants, les provenances (manuelle, apprise, dictionnaire), le sens
  des opérations (une sortie n'enseigne rien à une entrée) et la confidentialité (un choix fait sur un compte
  privé n'enseigne rien aux comptes joints ni aux autres personnes).
- **Avant de valider**, les conséquences sont annoncées, en trois cas jamais additionnés (AD-033, AD-034) :
  les opérations qui prendront la catégorie choisie ; celles qui seront classées autrement ou redeviendront
  non catégorisées ; celles qui garderont leur catégorie et dont seule la provenance changera. C'est une
  information, pas une question : aucune confirmation ne s'y ajoute. Une annonce devenue fausse entre son
  affichage et la validation fait refuser le choix en entier ; la page annonce de nouveau et attend une
  nouvelle validation. **Après**, le résultat s'affiche à l'endroit où l'on vient d'agir, dans les mêmes
  trois cas, avec un lien vers les opérations effectivement modifiées.
- Le nombre annoncé est exactement le nombre de lignes que le recalcul modifie (des tests comparent
  l'annonce au résultat) et ne révèle rien d'un compte privé (tests négatifs).
- **Catégorie donnée par les règles à une saisie de l'autre genre** (dernier arbitrage d'UX-02) : ni
  confirmation ni avertissement préalable ; le message qui suit l'enregistrement nomme la catégorie donnée,
  sa provenance et la nature financière réelle de l'opération (R-19). Les avertissements obligatoires des
  catégories explicitement choisies sont inchangés.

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
  *Précisé en UX-01 (AD-032 ; accepté provisoirement par le porteur le 2026-12-10, l'objectif ci-dessus
  étant conservé)* : sous 1 024 px, barre du bas, boutons et champs
  mesurent 44 px, et les actions d'une ligne de tableau 40 px ; un lien de texte ou une case à cocher d'une
  ligne de tableau n'y descend jamais sous 24 px (seuil du critère 2.5.8 des WCAG 2.2). À partir de
  1 024 px, à la souris, boutons, champs et entrées du menu mesurent 40 px ou plus ; dans les lignes de
  tableau, liens, actions et cases gardent la taille du texte (16 à 24 px), comme sur les maquettes. C'est
  moins que les 40 px de la règle, et l'écart se referme avec les écrans qui redessinent leurs lignes
  (UX-02, UX-07).
  *Depuis UX-02 (AD-033)* : dans le registre, à toutes les largeurs, la case à cocher, la catégorie, le
  bouton « … », les boutons de tri et les pastilles de filtre offrent une zone de 40 px de haut au moins —
  44 × 44 px au toucher pour la case et le bouton « … ». La catégorie et les pastilles restent dessinées à
  32 px dans cette zone, pour que la ligne garde sa hauteur. L'écart ne subsiste que dans les tableaux des
  autres écrans (UX-07).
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

Depuis UX-02, l'application en emploie vingt-neuf, tous dans le composant `<x-icon>` : vingt-six de ceux des
maquettes et trois autres du même paquet — `settings` (« Administration »), `log-out` (« Se déconnecter ») et
`list-checks` (« Sélectionner », sur téléphone). `arrow-left-right`, employé par UX-01 pour le lien transitoire
« Virements », est retiré avec ce lien. Les trois autres des maquettes (`arrow-down`, `arrow-up`, `pencil`)
arrivent avec les écrans qui les emploient.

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
| `operations-categorie.html` | « Suggestion… d'après 14 opérations » | Lecture nouvelle : une proposition et un décompte tirés de choix antérieurs, là où R-18 n'a pas classé la ligne. **Arbitré le 2026-12-12 (Q3)** : la provenance est dite, sans décompte ; aucun nouvel algorithme ; la proposition reste celle de §4.2, dans la file | UX-03 (§10.3) |
| `categoriser.html` | Somme des montants de chaque groupe | Décrite avec l'ajout 1, mais les nouveaux totaux du registre sont reportés. **Arbitré le 2026-12-12 (Q2)** : le montant par groupe est autorisé, en centimes entiers, sur les seules opérations visibles du groupe (§4.2) | UX-03 (§10.3) |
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
  une ligne : à trancher en UX-01, et à rapporter au porteur comme écart ou comme règle précisée. *Fait en
  UX-01 : règle précisée en §5.2, écart rapporté en §10.1.*
- **Import sur téléphone** : deux lignes visibles au premier écran, première ligne à 0,61 écran. Aucune
  cible ne porte sur cette mesure ; à reprendre en UX-06.
- **Sélection multiple sur téléphone** : non dessinée ; la cible des cases à cocher n'y est donc pas vérifiée.
  *Fait en UX-02 : un bouton montre les cases, dont la zone de toucher mesure 44 × 44 px (§10.2).*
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

## 10. Réalisé, lot par lot

Ce qui a été livré, mesuré et laissé en écart. Les mesures « après » sont refaites par les scripts de l'audit,
hors dépôt, sur le même jeu synthétique que `design/mesures-de-depart.md` (§8) ; elles valent pour Chromium
seul (§9).

### 10.1 UX-01 — socle de l'interface (2026-12-08, complété le 2026-12-09)

Validé par le porteur le 2026-12-10 (AD-032), fusionné dans `main` le 2026-12-11 (PR nº 14).

**Livré.** Feuille de style à jetons (§5) ; cadre commun à toutes les pages — menu latéral à partir de
1 024 px, barre du bas et panneau « Plus » en dessous, en-tête (recherche, cloche des alertes, menu de
l'utilisateur), lien d'évitement ; composants `x-button`, `x-card`, `x-field`, `x-table`, `x-badge`,
`x-message`, `x-result`, `x-icon` ; pages d'erreur en français ; contrôle des textes affirmés absents (§8).
Aucune route, permission, règle financière, migration ni fonction n'est modifiée, et le contenu des écrans
n'est pas refondu. Le cadre fait trois lectures, chacune avec son test négatif : le nombre d'alertes à
traiter, que l'ancien menu affichait déjà, le nombre d'opérations à catégoriser et le nom des comptes en
service. Le 2026-12-09, d'après le mandat du porteur : tableaux écrits en pile avec le nom de leurs colonnes
sous 720 px, messages d'IMPORT-01 dans le design system, contrôle de ce que les pages affichent avant et
après le lot.

**Choix du lot** (AD-032), validés par le porteur le 2026-12-10 avec six arbitrages de clôture :

- *Un seul menu dans la page*, placé par la feuille de style : colonne sur un écran large, panneau `popover`
  ouvert par « Plus » en dessous. Il faut un navigateur de 2024 ou plus récent (Chrome 114, Safari 17,
  Firefox 125).
- *« Virements »* garde un lien, sous « Opérations », jusqu'à l'onglet de UX-02 (§2).
- *Tableaux* : chaque tableau passe par `x-table`, qui le nomme. À partir de 720 px il garde ses colonnes et,
  plus large que son cadre, y défile seul ; le cadre s'atteint au clavier. Sous 720 px, chaque ligne est
  écrite en pile et chaque valeur suit l'en-tête de sa colonne, que `x-table` lit dans le tableau et transmet
  à la feuille de style : la page ne défile pas de côté, aucun montant n'est à chercher en faisant glisser le
  tableau et aucun ne se lit sans son libellé. Ne portent pas de libellé : les actions d'une ligne, qui
  prennent toute la largeur, une cellule qui couvre plusieurs colonnes, une colonne sans en-tête, l'en-tête
  d'une ligne et une cellule vide, qui n'est pas affichée. Le rapport d'un import, seul tableau sans ligne
  d'en-têtes, écrit chaque chiffre à côté de son nom. La liste sur deux lignes du téléphone (§5.2) reste à
  faire, écran par écran.
- *Messages* : le résultat d'une action s'affiche dans une zone toujours présente, tenue en haut de la
  fenêtre sous l'en-tête, sur les douze pages qui agissent sans recharger, administration comprise. Il est
  visible sans défiler, mais en haut de la fenêtre et non à côté de la ligne où l'on a agi. Un refus
  interrompt la lecture, une réussite attend ; les deux zones sont voisines, jamais l'une dans l'autre.
- *Messages d'un import* (IMPORT-01, AD-031) : l'avertissement des lignes qui ne peuvent pas être
  importées, le message sur le séparateur de milliers que montre le fichier et le refus d'un relevé sans rien
  à confirmer sont des messages du design system (`x-message`, types `warning`, `info` et `error`) : mêmes
  mots, mêmes annonces, même place, fond et bord épais de l'avertissement conservés, un pictogramme en plus.
- *Rien de plus que ce que le lot emploie* : les composants n'ont pas d'option sans usage, et la feuille de
  style n'a pas de règle en attente d'un écran à venir ; chaque lot ajoutera ce dont il se sert.
- *Feuille de style* : son adresse change avec le fichier, pour qu'un navigateur n'habille pas les pages
  d'une version avec les styles d'une autre.
- *Cibles* : règle précisée en §5.2.
- *Pages d'erreur* : sans menu et sans aucune lecture en base, identiques pour tous.

**Mesures.** Ordinateur 1440 × 900, tablette 820 × 1180, téléphone 390 × 844. Les mesures « après » sont
toutes refaites le 2026-12-09, sur l'état final du lot.

| Critère de §7 | Avant | Après | Cible | Résultat |
|---|---|---|---|---|
| Message de résultat visible sans défiler après une catégorisation | non | oui, 42 mesures sur 42 : une ligne, dix lignes une à une, dix lignes cochées, deux passes de reclassement, aux trois tailles | oui, tous parcours, trois tailles | atteint |
| Part du premier écran du téléphone occupée par la navigation | 40 %, 338 px | 14,3 %, 121 px (en-tête 61, barre du bas 60) | ≤ 15 % | atteint |
| Touchers pour atteindre n'importe quel écran, sur téléphone | 1, dans un menu de 16 liens | 1 (barre du bas, cloche) ou 2 (« Plus », dont le panneau tient dans la fenêtre) | ≤ 2 | atteint |
| Taille des cibles, téléphone, quinze écrans | 397 sur 404 sous 44 px (registre) | barre du bas 59 px ; boutons et champs 44 px ; actions de ligne 40 px ; 250 liens de tableau à 28 px et 66 cases à 24 px | 44 px, 40 px pour les autres | **écart** : liens de tableau et cases |
| Tableaux lus en pile sans libellé de colonne | 47 | 0 : sous 720 px, les 46 tableaux à ligne d'en-têtes sont en pile avec le nom de leurs colonnes, et le rapport d'un import écrit chaque chiffre à côté de son nom | 0 | atteint |
| Débordement horizontal de la page | 5 écrans entre 641 et 1 024 px | 0 sur quinze écrans, à dix-sept largeurs de 360 à 1 440 px, dont les sept de §7.4 | 0 aux sept largeurs | atteint |
| Arrêts de tabulation avant le contenu | 17 | 1 par le lien d'évitement ; 21 ou 22 en tabulant sans l'activer | 1, le lien d'évitement | atteint, lecture validée par le porteur (AD-032, A5) |
| Pages par défaut signalées par axe-core | 8 sur 75 | 0 sur 75 | 0 | atteint |

Autres constats, hors critères :

- les quatorze parcours de l'audit (douze tâches, variantes 2b et 11b) aboutissent aux trois tailles ; sur la
  somme des treize parcours de §7.3, 120 gestes sur ordinateur (122 avant), 125 sur téléphone (122 avant) et
  125 sur tablette ;
- hauteur défilée sur cette même somme : 31,2 → 19,6 écrans sur ordinateur, 106,7 → 87,3 sur téléphone, 25,4
  sur tablette (non mesurée avant), sans qu'aucun écran ait été redessiné ; tâche la plus coûteuse, rattacher
  un remboursement de santé : 7,0 → 5,4 et 18,8 → 17,6 ;
- aucun arrêt de tabulation sans anneau de focus sur 120 mesurés (3 avant) ;
- les trois lectures du cadre coûtent trois requêtes et 3 ms environ par page sur le jeu de 3 585 opérations.

**Contrôles demandés par le mandat du 2026-12-09.** Le code d'avant le lot (`8e82b7f`) puis celui du lot, le
même jour, sur la même base synthétique :

- *Ce que les pages affichent* : 46 pages lues par cinq utilisateurs aux trois tailles, soit 138 lectures.
  Mêmes réponses du serveur ; 5 097 montants avant comme après, aucun perdu ni ajouté ; 390 pourcentages, de
  même ; aucune des 2 352 dates perdue (24 de plus, dans le nom donné aux tableaux du patrimoine) ; les seules
  lignes de texte perdues sont les trois titres renommés et trois phrases qui disaient « transactions » ; le
  cadre n'affiche aucun montant.
- *Montants des tableaux* (747 sur vingt pages) : à l'ouverture de la page, hors de vue dans un tableau plus
  large que son cadre — 16 → 11 sur ordinateur, 93 → 89 sur tablette, 0 → 0 sur téléphone ; lus en pile sans
  libellé — 725 → 0 sur téléphone.
- *Routes et fonctions* : 45 routes avant, 45 après, identiques (méthode, adresse, nom, action, intergiciels)
  ; `app/` ne reçoit que quatre titres de page ; ni le moteur d'import, ni les modèles, ni les calculs, ni les
  migrations, ni la configuration ne sont touchés.
- *Cadre* : pour quatre utilisateurs, sur ordinateur et sur téléphone, les noms de « Mes comptes » sont ceux
  des comptes en service de la page des comptes, le compteur du menu est le nombre d'opérations que liste le
  filtre « non catégorisées » du registre (215, 132, 10 et 0 selon l'utilisateur) et celui de la cloche le
  nombre d'alertes à traiter ; aucun nom d'un compte privé d'un autre utilisateur n'est écrit sur huit pages.
- *Avertissements d'un import* (relevé synthétique à lignes invalides, trois tailles) : l'avertissement garde
  son fond, son bord épais de 6 px et son annonce, gagne un pictogramme et commence plus haut dans la page —
  311 → 248 px sur ordinateur, 380 → 240 sur tablette, 680 → 292 sur téléphone ; la case d'acceptation aussi —
  905 → 738, 1 014 → 887, 2 707 → 1 415 ; la confirmation reste refusée tant que la case n'est pas cochée, et
  le rapport garde l'avertissement.
- *Imports* : les deux parcours d'import de l'audit aboutissent aux trois tailles, avec le même résultat que
  dans la première réalisation ; un relevé synthétique de seize colonnes se lit sur téléphone avec le nom de
  chaque colonne.

**Écarts et conséquences à connaître.**

- *Cibles dans les lignes de tableau* : sous l'objectif de 40 px (tableau ci-dessus). Sur ordinateur, quinze
  écrans et 1 439 cibles mesurés : boutons, champs et en-tête à 40 px, entrées du menu à 44 px (noms de « Mes
  comptes » : 32 px) ; dans les lignes de tableau, 273 liens à 16 px, 637 actions à 24 px et 66 cases à
  18 px, à la taille du texte comme sur les maquettes (§7.6).
- *Pages longues sur téléphone* : la pile rend aux pages à peu près leur longueur d'avant le lot — 149,7
  écrans sur la somme des vingt-cinq écrans par défaut, contre 157,5 avant et 106,3 dans la première
  réalisation, qui gardait les colonnes ; dix des dix-huit écrans de l'audit dépassent toujours six écrans de
  téléphone (objectif de UX-07 : aucun). Trois écrans s'allongent de plus d'un demi-écran : le registre
  (20,6 → 21,8 écrans), les alertes (9,2 → 9,9) et les catégories (9,1 → 9,7), où les actions d'une ligne
  mesurent désormais 40 px. C'est le prix de montants tous lisibles sans faire glisser un tableau ; la liste
  sur deux lignes de chaque écran le refermera.
- *Tableaux larges sur tablette et sur ordinateur* : 89 des 747 montants de tableau sur tablette (santé,
  charges, crédits, patrimoine) et 11 sur ordinateur (crédits) sont hors de vue à l'ouverture de la page et
  s'atteignent en faisant défiler le tableau dans son cadre ; ils étaient 93 et 16 avant le lot.
- *Un toucher de plus sur téléphone* pour les écrans hors de la barre du bas : 122 → 125 gestes sur la somme
  des parcours (un toucher de plus pour importer, catégories, santé et comptes ; deux gestes de moins à
  l'import, dus à IMPORT-01 et non à ce lot). C'est le prix de la navigation validée en Q1.
- *Arrêts de tabulation* : sans le lien d'évitement, le menu compte plus d'arrêts qu'avant (21 ou 22 contre
  17), et chaque tableau en ajoute un, celui de son cadre.
- *Texte plus petit* : 15 px au lieu de 16, 13 px au lieu de 14,4 dans les tableaux — l'échelle de §5.2.
- *Dérogations du contrôle des textes absents* : sept, dans quatre fichiers de test, au lieu des quatre
  dans trois fichiers prévues par AD-030. Les trois de plus portent sur un libellé retiré par IMPORT-01,
  écrit après le rapport d'audit. Aucune assertion n'est retirée ni réécrite.
- *Accueil sur téléphone* : le bandeau « Actions récentes vous concernant » et le choix de la période
  précèdent toujours le titre ; le contenu de l'accueil est l'objet de UX-04.

**Limites du lot.** Un seul navigateur, sans téléphone ni lecteur d'écran réels (§9). L'émulation du
téléphone ne révèle pas un débordement horizontal : la mesure retenue est le balayage des largeurs dans une
fenêtre redimensionnée. Un défaut n'a été vu qu'en navigateur — le panneau « Plus » resté ouvert quand la
fenêtre s'élargit au-delà de 1 024 px masquait le contenu ; il est corrigé par la feuille de style, et aucun
test du dépôt ne le garde. Les mesures « avant » datent du 2026-12-06 et les mesures « après » du 2026-12-09 :
la date du jour et IMPORT-01 les séparent ; le contrôle de ce que les pages affichent compare, lui, les deux
codes le même jour. Les libellés des piles sont écrits par la feuille de style : leur lecture par un lecteur
d'écran n'est pas essayée, et les tests du dépôt ne gardent de la feuille de style que le cadre qui défile
et le nombre de colonnes libellées — le reste de la pile n'est vérifié qu'en navigateur. La version du
2026-12-08 de cette section donnait 20,0 et 70,2 écrans défilés : la variante 11b y était comptée à tort ; à
périmètre égal, la première réalisation valait 19,4 et 68,8. Le coût des trois lectures du cadre n'est pas
mesuré sur un volume plus grand. Le comportement des menus sur un navigateur antérieur à 2024 n'est pas
essayé.

### 10.2 UX-02 — registre des opérations (2026-12-11)

Mandaté par le porteur le 2026-12-11, depuis `main` (`eaca48d`). Choix du lot : AD-033, pris en autonomie et
soumis au porteur avec la PR du lot. Le porteur a rendu ses arbitrages le même jour (Q1 à Q4) et demandé six
corrections (C01 à C06) : cinq sont apportées dans la même PR, la sixième (C05) est reportée par lui à
UX-03 — « Arbitrages du porteur et corrections finales », plus bas. Le texte ci-dessous décrit le lot tel
qu'il est après ces corrections.

**Livré.** L'écran « Opérations » est redessiné d'après §4.1 : onglets (toutes, à catégoriser, virements à
confirmer, charges fixes, datées dans le futur) ; saisie repliée derrière « Saisir », avec une catégorie
facultative et l'annonce de R-18 ; barre d'outils — recherche par libellé ou par montant, mois précédent et
suivant, « Filtres » — et pastilles des filtres en vigueur ; nombre d'opérations trouvées en tête ; lignes
d'une seule hauteur ; bouton « … » qui ouvre le détail de la ligne, où sont le libellé en entier, l'origine de
la ligne et toutes ses actions ; barre de sélection ; liste sur deux lignes sous 720 px. Le lien transitoire
« Virements » quitte le menu (§2). Aucune route, permission, règle financière, migration ni fonction n'est
modifiée ; aucun fichier JavaScript n'est ajouté ; aucun total nouveau n'apparaît (§4.1). Trois lectures sont
nouvelles, chacune avec son test négatif (`RegisterViewsTest`) : le nombre de virements à confirmer de
l'onglet, lu comme la page des virements ; l'origine d'une ligne (relevé importé, libellé donné par la
banque) ; ce qu'une catégorie choisie à la saisie fera aux autres opérations de même libellé.

**Choix du lot** (AD-033), pris en autonomie :

- *Onglets* : cinq liens, chacun avec son adresse — quatre filtres du registre et la page des virements, qui
  affiche les mêmes onglets. Deux compteurs : opérations à catégoriser (le chiffre du menu) et virements à
  confirmer. Sous 1 100 px ils sont écrits plus petit et tiennent dans leur colonne dès 720 px ; la bande ne
  défile que sur téléphone.
- *Saisie* : le formulaire s'ouvre par l'adresse (`?saisir=1`) ou par le bouton « Saisir » de l'en-tête de
  page, présent à toutes les largeurs ; il reste ouvert après un enregistrement, avec le type, la date et le
  compte. Le compte proposé est celui du filtre, sinon le dernier employé pendant la session, sinon le seul
  compte en service. Le « + » de la barre du bas mène au registre sans ses filtres : le bouton de la page,
  lui, ouvre le formulaire là où l'on est.
- *Annonce de R-18 à la saisie* : ce que le choix fera aux autres opérations du libellé est **constaté, pas
  recalculé** — l'opération est enregistrée dans une transaction aussitôt annulée, et les opérations du
  libellé sont comparées avant et après. Trois nombres en sortent (Q1, C04) : celles qui « prendront cette
  catégorie » ; celles qui « seront classées autrement ou redeviendront non catégorisées » — le cas de deux
  choix faits à la main différents pour un même libellé, qui n'enseignent plus rien (R-18) et font perdre aux
  autres opérations la catégorie apprise ; celles qui « garderont leur catégorie : seule la provenance de
  leur classement changera » — une catégorie que le dictionnaire donnait et que le choix enseigne désormais.
  Le message qui suit l'enregistrement redit les mêmes trois cas au passé. L'annonce est écrite sous la
  catégorie dès que les champs sont remplis, et comptée une fois par saisie (compte, sens du montant,
  libellé, catégorie), non à chaque réponse de la page. À la validation, l'opération est enregistrée et
  comparée à l'annonce dans une seule transaction : toute différence avec ce qui a été annoncé pour cette
  saisie — y compris quand plus aucune opération ne change alors qu'il en avait été annoncé (C01) — fait que
  rien n'est écrit, que l'annonce est mise à jour et qu'il faut valider de nouveau ; quand rien n'a été
  annoncé et que rien ne change, l'opération est enregistrée sans confirmation de plus.
- *Catégorie de l'autre genre à la saisie* (R-19 ; Q2, C02, C03) : elle reste permise, comme sur une ligne.
  L'avertissement est écrit sous la catégorie avant la validation — « Sous une catégorie de dépenses, de
  l'argent reçu compte comme un remboursement… », « Sous une catégorie de revenus, de l'argent dépensé
  diminue les revenus de cette catégorie… » — et le serveur retient lequel il a présenté : une opération
  qui compterait selon l'autre genre sans que cet avertissement ait été présenté pour la saisie telle
  qu'elle est validée n'est pas enregistrée ; l'avertissement est présenté, et il faut valider de nouveau.
  Aucune case à cocher. Un montant nul ne compte dans aucun total : il n'est annoncé ni comme un
  remboursement ni comme un revenu diminué. Le message d'enregistrement nomme l'opération d'après sa nature
  réelle (« Remboursement », « Revenu négatif », « Opération de montant nul »).
- *Recherche* : un mot du libellé ou, quand la saisie se lit comme un montant — avec ou sans « € » —, le
  montant exact, signe ignoré. Elle vit dans le filtre commun au registre et à ses exports, qui la suivent.
  Les filtres écrits dans l'adresse sont lus comme des textes : « 1e3 » n'y est pas mille euros.
- *Filtres* : derrière un bouton, dans un panneau `popover` ; chaque filtre en vigueur est une pastille que sa
  croix retire. Les flèches font défiler les mois ; une période libre se choisit dans le panneau. Une borne
  de montant illisible ne filtre rien, et sa pastille le dit.
- *Lignes* : une colonne « Date » plutôt que les groupes par jour des maquettes, pour que le tri par montant
  ou par libellé garde une date sur chaque ligne ; la colonne « Nature » disparaît — une pastille dit ce que
  le signe ne dit pas (« Remboursement », « Revenu », « Charge fixe », « Exceptionnelle », « non répartie »)
  et le détail donne la nature en toutes lettres. Les pastilles suivent le libellé ou passent dessous, dans
  la hauteur de la ligne, jamais sur la colonne voisine ; un registre étroit (cadre du tableau sous 900 px)
  resserre ses colonnes au profit du libellé. Une opération supprimée, qui n'a pas de détail, est écrite avec
  son libellé en entier.
- *Détail* : une ligne ouverte à la fois, sous sa ligne ; les formulaires de correction et de répartition s'y
  ouvrent, sans élargir le tableau. L'origine cite le relevé qui a créé la ligne — même annulé depuis, quand
  la ligne lui a survécu — et les relevés confirmés qui l'ont retrouvée, doublons certains compris. Il ne
  porte pas de **note** : une opération n'a pas de champ de note, et en créer un demanderait une migration,
  hors du périmètre des lots UX.
- *Sélection* : la barre apparaît quand une ligne est cochée ; « Autres actions » y range les marques et
  l'export. Sur téléphone, un bouton montre les cases.
- *Téléphone* : deux lignes par opération — libellé et montant, puis date, catégorie et compte. La catégorie y
  est un mot : elle se change dans le détail. Pendant une sélection, le compte cède sa place à la catégorie.
  Un montant et une date ne sont jamais coupés.
- *Cibles* : règle complétée en §5.2.
- *Pictogrammes* : vingt-neuf (§5.3).

**Mesures.** Ordinateur 1440 × 900, tablette 820 × 1180, téléphone 390 × 844 ; liste par défaut de 50
opérations, tous comptes. « Avant » est le code de `main` (`eaca48d`, après UX-01) et « après » celui du lot,
mesurés le 2026-12-11 par le même script sur la même base synthétique.

| Critère de §7 | Avant | Après | Cible | Résultat |
|---|---|---|---|---|
| Opérations entièrement visibles au premier écran | 0 / 0 / 0 | 14 / 17 / 7 | ≥ 10 / ≥ 12 / ≥ 6 | atteint |
| Hauteur médiane d'une ligne | 97 / 213 / 327 px | 41 / 46 / 64 px | ≤ 44 / ≤ 48 / ≤ 68 px | atteint |
| Position de la première opération, en écrans | 0,91 / 0,94 / 2,06 | 0,34 / 0,27 / 0,37 | ≤ 0,45 / ≤ 0,40 / ≤ 0,42 | atteint sur la liste par défaut ; vue « À catégoriser » : 0,40 / 0,31 / **0,43** |
| Longueur de la page de 50 opérations, en écrans | 6,7 / 10,6 / 21,8 | 2,9 / 2,5 / 4,9 | ≤ 3,5 / ≤ 3,0 / ≤ 5,5 | atteint |
| Éléments actionnables par ligne | 7,1 (8 au plus) | 3 au plus sur ordinateur et tablette, 1 sur téléphone | ≤ 3 | atteint |
| Cibles du registre de moins de 24 × 24 px, téléphone | 0 sur 395 (93 sur 393 sur ordinateur) | 0 sur 71 (0 sur 168 sur ordinateur) | 0 | atteint |
| Taille des cibles, téléphone | 355 sur 395 sous 44 px de haut, dont 93 sous 40 px | aucune sous 44 px sur la liste par défaut ; pastilles de filtre et « Tout effacer » à 40 px | ≥ 44 × 44 px pour les actions principales, ≥ 40 px pour les autres | atteint |
| Cases à cocher du registre | 24 px au toucher, 18 px à la souris | zone de 44 × 44 px au toucher, de 40 × 40 px à la souris | zone de toucher ≥ 40 px | atteint |
| Retrouver une opération par un mot et changer sa catégorie | 4 gestes, 1 saisie · 0 / 0,48 / 1,70 écran | par la recherche de l'en-tête : 3 gestes, 1 saisie · 0 (ordinateur, tablette) ; par le menu, et sur téléphone : 4 gestes, 1 saisie · 0 | ≤ 3 gestes, 2 saisies · 0 / ≤ 0,5 écran | atteint sur ordinateur et tablette ; **écart** d'un geste sur téléphone |
| Saisir une dépense, téléphone | 4 gestes · 1,85 écran · sans catégorie | catégorie comprise, aucun défilement : 4 gestes quand le compte est connu, 6 à la première saisie d'une session à plusieurs comptes, 3 pour la saisie suivante | ≤ 4 gestes, catégorie comprise · aucun défilement | atteint quand le compte est connu ; **écart** de deux gestes sinon |
| Annonce de R-18 avant la validation, saisie | parcours absent | annoncée sous la catégorie, et exigée par le serveur | annoncée | atteint pour la saisie ; ligne, lot et file : UX-03 |
| Débordement horizontal de la page | 0 | 0 sur quinze états du registre aux sept largeurs, en émulation et en fenêtre redimensionnée | 0 aux sept largeurs | atteint |
| États du registre signalés par axe-core | — | 0 sur 45 (quinze états, trois tailles) | 0 | atteint |

Les valeurs « avant » de §7 datent de l'audit, avant UX-01 (140 / 164 / 302 px par ligne ; 9,5 / 8,2 / 20,6
écrans) : UX-01 avait mis les lignes en pile sur téléphone et allongé la page à 21,8 écrans (§10.1).

Autres constats :

- *« Fini quand »* (`ROADMAP.md`) : chercher « 124,34 » ou un mot du libellé demande une saisie ; les
  opérations trouvées sont entièrement dans la fenêtre, sans défilement, sur ordinateur comme sur téléphone ;
- sur les 3 857 montants lus dans les quinze états aux sept largeurs, aucun n'est coupé, et aucune date ne
  l'est ; le contrôle sait échouer — rejoué sur une grille essayée puis corrigée pendant le lot, il trouve 34
  montants coupés ;
- cibles de la liste par défaut : 393 → 168 sur ordinateur, 395 → 71 sur téléphone ; aucune sous 40 px de
  haut aux trois tailles (354, 93 et 93 avant) ;
- clavier, sur ordinateur : le lien d'évitement reste le premier arrêt ; seize arrêts séparent le début du
  contenu de la première ligne ; « … » s'ouvre par Entrée, garde le focus et annonce son état, et l'arrêt
  suivant est dans le détail ; le panneau des filtres s'ouvre par Entrée et se ferme par Échap, qui rend le
  focus au bouton ; la recherche garde le focus pendant la frappe ;
- entre 720 et 1 100 px, les pastilles d'une ligne débordaient sur la colonne voisine — 93 des 198 lignes
  mesurées, jusqu'à 75 px. Le défaut a été vu sur une capture d'écran, pas par les balayages, qui ne
  mesuraient que le débordement de la page et les montants coupés : il est corrigé, et un contrôle mesure
  désormais les pastilles hors de leur cellule, la largeur du libellé et la hauteur des lignes — aucune
  pastille hors de sa cellule et une seule hauteur de ligne à huit largeurs de 720 à 1 440 px, sur quatre
  vues ; la bande des onglets et le tableau tiennent dans leur cadre aux mêmes largeurs ;
- l'annonce de R-18 coûte environ 0,07 s par saisie nouvelle sur le jeu de 3 585 opérations — la page
  répond en 0,13 à 0,16 s au lieu de 0,07 à 0,10 s, quatre mesures —, pour un libellé dont 273 opérations
  sont reclassées ; une réponse de la page qui ne change rien à la saisie — une ligne cochée, un mot
  cherché — ne la recompte pas (test, et 0,07 s mesuré).

**Revues indépendantes.** Deux revues, par des agents qui n'ont pas écrit le code : finances, puis qualité et
sécurité (27 mutations du code, une à la fois ; six sondes hors dépôt) ; puis une contre-revue financière des
corrections (six sondes hors dépôt). Aucun constat bloquant ; aucune règle financière modifiée ; aucune fuite
d'un compte privé trouvée. Constats traités dans le lot :

- *finances, majeur* — l'annonce comptait les opérations *reclassées*, y compris celles qui perdent leur
  catégorie quand deux choix faits à la main s'opposent : elle disait « suivront » pour des opérations qui ne
  suivaient pas. Elle distingue désormais les deux cas, avant comme après l'enregistrement (choix ci-dessus) ;
- *finances, mineurs* — le garde de l'annonce ne liait pas le sens du montant ; le message d'enregistrement
  nommait « Dépense » ou « Revenu » un remboursement ou un revenu négatif ; l'origine d'une ligne créée par un
  import annulé depuis se lisait « saisie dans l'application » ; `?q=1e3` cherchait mille euros ; un montant
  copié avec son « € » n'était pas lu : corrigés, chacun avec son test ;
- *qualité, majeurs* — le test négatif du compteur « Virements à confirmer » ne pouvait pas échouer (le seul
  virement d'autrui du test reliait deux comptes privés) : il porte maintenant sur un virement d'autrui dont
  une ligne est sur le compte joint ; l'annonce de R-18 était recomptée, par écriture annulée, à chaque
  réponse de la page : elle l'est une fois par saisie, et la validation tient en une transaction ;
- *qualité, mineurs* — `?saisir=%FF` répondait par une erreur 500 ; quatre protections n'avaient pas de test
  capable d'échouer (annonce pour un compte non visible, propriétés verrouillées de l'annonce, catégories
  privées dans le détail d'une ligne du compte joint, virement dont aucune ligne n'est visible) ; sous
  1 024 px, ouvrir la saisie faisait perdre les filtres en cours ; sur téléphone, « Restaurer » manquait de
  place ; un libellé de champ ne désignait aucun champ ; la pastille d'une borne illisible ne disait pas
  qu'elle était ignorée : corrigés. Les mutations que la revue avait vues survivre sont rejouées : les tests
  ajoutés les font échouer ;
- *contre-revue* — les corrections font ce qu'elles disent, et les attendus des tests sont indépendants du
  code. La phrase générale du bloc (« les opérations de même libellé… la suivent ») était contredite par
  l'annonce quand des opérations sont reclassées sans prendre la catégorie : elle dit maintenant que le choix
  « peut changer la catégorie des autres opérations de même libellé ». Deux assertions de la recherche
  toléraient un libellé de trop : elles sont exactes. Une opération saisie sans catégorie, qui apprend une
  catégorie de l'autre genre, est nommée d'après sa nature réelle : un test le fixe.

Laissés en l'état, et dits ici : une requête fabriquée qui appelle une action sans son argument, ou envoie
un formulaire de saisie vidé de ses champs, reçoit une erreur 500 — classe antérieure au lot, sans donnée
exposée ; le compteur « À catégoriser » est calculé deux fois par page (menu et onglets) ; le filtre de
visibilité de l'origine n'a pas de test capable d'échouer, faute de scénario atteignable — une opération ne
se déplace qu'entre comptes vus par les mêmes personnes, ce qu'un test rappelle ; l'origine cite les relevés
dans l'ordre de leur lecture, avec la date de leur confirmation. De la contre-revue : le message « ont
suivi » de la catégorisation d'une ligne ou d'une sélection, antérieur au lot, compte aussi les opérations
qui perdent leur catégorie — la contre-revue le classe majeur ; le porteur l'a reporté explicitement à UX-03
(C05, plus bas). Trois autres constats de la contre-revue, d'abord laissés en l'état, sont corrigés par les
corrections finales : la saisie enregistrée sans avertissement quand le type change dans la même requête que
la validation (C01, C02) ; l'opération dont seule la provenance change, comptée parmi celles qui
« suivront » (C04) ; le montant nul annoncé comme un remboursement (C03).

**Arbitrages du porteur et corrections finales (2026-12-11).** Le porteur a validé Q1-A, Q2-B, Q3-A et Q4-A
(AD-033) et demandé six corrections : cinq sont apportées sur la branche du lot, sans nouvelle PR, et la
sixième (C05) est reportée à UX-03. Aucune règle financière, aucune migration, aucune dépendance ; ni le
harnais ni la CI ne sont modifiés ; le moteur de catégorisation est celui de `main`, à l'identique.

- *C01 — annonce qui ne vaut plus.* Le garde ne comparait l'annonce à ce qui est fait que lorsque la saisie
  changeait d'autres opérations : une annonce devenue fausse parce que plus rien ne changeait — opérations
  catégorisées ou supprimées entre-temps, montant ramené à zéro ou type changé dans la requête de
  validation — était suivie d'un enregistrement sans un mot. Toute différence est maintenant refusée, y
  compris vers zéro : « Aucune autre opération ne changera, contrairement à ce qui était annoncé. Validez de
  nouveau pour l'enregistrer. » Quand rien n'a été annoncé et que rien ne change, l'opération est
  enregistrée du premier coup. Un virement saisi après une annonce faite pour une dépense est refusé une
  fois, de la même façon. Ce qui a été annoncé n'est tenu pour dit que par une réponse de la page qui l'a
  affiché : une validation refusée, ou une réponse fabriquée sans affichage, n'y écrit rien — deux
  validations envoyées dans une même requête ne s'enregistrent pas l'une sur la foi de l'autre (test).
- *C02 — avertissement de R-19 vérifié par le serveur.* Le composant retient, dans une propriété que le
  navigateur ne peut pas écrire, l'avertissement qu'il a rendu ; la validation le compare à la façon dont
  l'opération compterait. S'ils diffèrent, rien n'est écrit : l'avertissement est présenté — ou, quand celui
  qui était affiché ne vaut plus, « L'avertissement affiché sur la catégorie ne vaut plus pour cette
  saisie. » — et il faut valider de nouveau. Aucune case à cocher. Tests : type changé dans la même requête
  que la validation, dans les deux sens ; catégorie envoyée avec la validation ; avertissement périmé ;
  propriété verrouillée écrite par une requête fabriquée ; champs qui ne sont pas du texte ; formulaire fermé.
  Vu en rejouant les parcours : quand le type changeait, la liste des catégories — dont les groupes changent
  d'ordre — affichait « Automatique » alors que le formulaire gardait la catégorie choisie, et que
  l'avertissement en parlait. La liste est reconstruite entière avec le type et montre la catégorie retenue
  (test de sa clé ; parcours en navigateur).
- *C03 — montant nul.* Une opération de montant nul n'affiche aucun avertissement de l'autre genre et n'en
  attend aucun ; le message d'enregistrement dit « Opération de montant nul enregistrée ». Tant que le
  montant n'est pas saisi, ou n'est pas lisible, l'avertissement est affiché : il vaut pour tout montant qui
  compte, et disparaît dès qu'un zéro est saisi.
- *C04 — provenance.* Trois compteurs au lieu de deux, tirés de la même lecture avant et après ; une
  opération absente avant — enregistrée entre-temps par un autre membre — n'est pas comptée. Le total des
  trois compteurs est recoupé avec le nombre d'opérations que le moteur dit avoir changées : s'ils
  diffèrent — une opération de même libellé enregistrée par quelqu'un d'autre pendant la validation même —,
  rien n'est écrit : « Des opérations de même libellé ont changé pendant l'enregistrement : rien n'a été
  enregistré. Validez de nouveau. » (test, sur deux connexions). Le moteur de catégorisation n'est pas touché.
- *C05 — message « ont suivi » de la catégorisation d'une ligne ou d'une sélection.* Reporté explicitement à
  UX-03 par le porteur ; rien n'en est modifié, et UX-03 n'est pas commencé.
- *C06 — concurrence et atomicité de l'annonce.* Le principe de l'essai annulé est conservé ; il est éprouvé
  sur PostgreSQL 16 par deux processus, chacun avec sa connexion (`ConcurrentEntryAnnouncementTest`, onze
  tests), et par trois sondes hors dépôt, sur données synthétiques.
  - *Annulation complète.* Après des annonces répétées, le nombre de lignes et l'empreinte de **chaque
    table** de la base sont ceux d'avant — opérations, historiques des catégories, catégories, jour du
    calcul des charges récurrentes, tout le reste —, lus par une autre connexion ; aucune transaction ne
    reste ouverte. Seuls les compteurs internes de la base avancent.
  - *Deux membres, changement entre l'annonce et la validation.* La validation refuse, dit ce que la saisie
    fera désormais et demande de valider de nouveau ; rien n'est écrit par le refus (test).
  - *Contention et interblocage.* Reproduits avant correction, dans les deux ordres d'attente : l'essai de
    l'annonce et l'écriture d'un autre membre prennent la ligne et le compte dans des ordres opposés, et
    PostgreSQL abandonnait l'une des deux transactions après une seconde environ — la page de la saisie,
    ou **l'écriture réelle de l'autre membre**. L'enregistrement réel d'une saisie avec catégorie avait le
    même défaut (sondes). Correction la plus simple qui suffise, sans nouveau mécanisme : les écritures du
    formulaire faites avec une catégorie — l'essai de l'annonce et l'enregistrement — n'attendent aucun
    verrou plus de 250 ms (`lock_timeout` posé pour leur seule transaction) et renoncent. L'annonce ne dit
    alors rien d'autre que « S'il change d'autres opérations, ce sera dit à la validation, avant tout
    enregistrement. » ; la validation n'écrit rien et répond « Quelqu'un d'autre modifie en ce moment ce
    compte ou des opérations de même libellé : rien n'a été enregistré. Validez de nouveau. ». Dans les deux
    ordres, l'écriture de l'autre membre aboutit (quatre tests). Seuls une attente dépassée et un
    interblocage (états SQL 55P03 et 40P01) valent renoncement : toute autre erreur de la base reste une
    erreur (test). Le délai ne vaut que pour la transaction qui le pose, et une saisie sans catégorie —
    qui ne change aucune autre opération — n'en pose aucun (test).
  - *Limites.* Le quart de seconde borne l'attente du formulaire, pas le temps pendant lequel il tient un
    verrou : si son essai **ou son enregistrement** tenait le compte plus de 0,75 s environ pendant qu'un
    autre membre l'attend, PostgreSQL — dont la détection se déclenche à 1 s, son réglage par défaut —
    abandonnerait encore l'écriture de l'autre membre ; la contre-revue l'a reproduit, pour l'un comme
    pour l'autre, en les retardant de 850 ms (retardés de 1,2 s, c'est le formulaire qui renonce) ;
    l'essai mesuré dure 0,07 s pour un libellé de 273 opérations. La contre-revue a essayé hors dépôt une
    correction dans le seul formulaire — verrouiller d'abord les opérations du libellé, dans l'ordre du
    moteur — : l'écriture de l'autre membre aboutit alors dans ses quatre scènes, au prix de quatre tests
    à récrire et d'une fenêtre inverse possible face à la catégorisation d'une sélection, non examinée
    face à l'import. Un changement de l'ordre des verrous n'est pas une décision mineure : **non fait,
    proposé au porteur** avec l'ordre des verrous du moteur (`ROADMAP.md`, éléments reportés). Après un
    refus pour concurrence, la page garde l'annonce d'avant, qui peut ne plus valoir : cela coûte une
    validation de plus, et rien n'est écrit qui n'ait été dit. Les renoncements ne sont pas journalisés.
    Une saisie avec catégorie renonce dès qu'un verrou la fait attendre plus de 250 ms — pendant un import
    sur le même compte, par exemple — : il faut valider de nouveau. Le garde compare des nombres
    d'opérations par groupe, pas leur identité. Tant que l'annonce n'a pas pu être dite, l'essai est
    rejoué à chaque réponse de la page.
  - *Antérieur au lot, non modifié.* Deux membres qui choisissent à la main, au même instant, une catégorie
    pour des opérations de même libellé — sans passer par le formulaire de saisie — s'interbloquent de la
    même façon dans le moteur de catégorisation : l'un des deux reçoit une erreur après une seconde
    environ, et rien n'est écrit à moitié (sonde hors dépôt, sur le code de `main`). Le corriger demande
    de changer l'ordre des verrous du moteur, hors du mandat : proposé au porteur (`ROADMAP.md`, éléments
    reportés).

**Contre-revue des corrections finales.** Par un agent qui n'a pas écrit le code, en lecture seule, limitée
aux corrections C01 à C06 : 19 mutations du code, une à la fois, sur une copie hors dépôt ; sondes hors
dépôt sur la base de tests. Aucun constat bloquant ; aucune règle financière modifiée ; les compteurs de
l'annonce exacts sur douze scènes ; les 23 écritures d'un montant nul conformes ; la portée du délai
d'attente conforme (aucun avant la transaction, 250 ms pendant, aucun après). Aucun refus du garde pendant
cette contre-revue. Constats, traités dans le lot sauf mention :

- *majeur* — une validation refusée écrivait elle-même ce qui « avait été dit » : deux validations envoyées
  dans une même requête, ou une validation sans affichage, enregistraient une saisie dont rien n'avait été
  affiché. Seule une réponse affichée retient désormais ce qui a été dit (C01, C02) ;
- *mineurs* — une opération enregistrée par un autre membre pendant la validation était reclassée sans
  être comptée : recoupement (C04) ; l'enregistrement réel d'une saisie pouvait faire échouer l'écriture
  d'un autre membre : il renonce comme l'annonce (C06) ; le renoncement était reconnu au texte de l'erreur
  et non à son état SQL : corrigé (C06) ; le quart de seconde ne borne pas le temps pendant lequel le
  formulaire tient un verrou : **non corrigé**, dit en limite (C06) ; la phrase affichée quand l'annonce
  n'avait pas pu être dite promettait une annonce qui ne viendrait pas : récrite ;
- *mutations* — 16 des 19 échouaient aux tests ; les survivantes sont traitées : deux par les tests
  ajoutés, la troisième était une branche sans effet, retirée ;
- *vérification des corrections* — par le même agent, sur les deux derniers commits de code : aucun
  constat bloquant ni majeur. Aucune séquence trouvée qui enregistre sans annonce affichée (19 séquences
  de requêtes fabriquées) ; aucun refus à tort ni sans fin sur 21 scènes sans concurrence, aux attendus
  calculés à la main ; rien d'écrit à moitié, sur six erreurs de base injectées à quatre profondeurs de
  transaction ; la phrase affichée quand rien n'a pu être annoncé ne révèle rien d'un compte ou d'une
  catégorie invisibles ; la clé de la liste des catégories ne change ni ce qui est enregistré ni ce qui
  est annoncé, et n'écrit jamais une valeur fabriquée (16 types essayés). 23 mutations du composant :
  18 échouaient aux tests, deux sont sans effet, et trois survivantes ont reçu leur test — le
  recoupement dans l'autre sens, le délai d'attente posé sans catégorie, le délai qui survivrait à sa
  transaction ; cinq variantes de la vue : une survivante, la clé tirée de la valeur brute du type, a
  reçu le sien. Rejouées, les quatre échouent aux tests ajoutés. Constat restant : la limite de la
  fenêtre lente vaut aussi pour l'enregistrement (C06).
  Non examinés par la contre-revue : ce document, le rendu en navigateur, l'analyse statique, l'import
  face au délai d'attente.

**Parcours rejoués en navigateur après les corrections.** Huit parcours de saisie, aux trois tailles
(téléphone, tablette, ordinateur), sur la base synthétique restaurée avant chaque taille : 24 parcours,
aucun échec, aucune erreur de page, aucun débordement horizontal. La catégorie est prise par les autres
opérations du libellé (« 7 autre(s)… prendront cette catégorie », puis « ont pris ») ; seule la provenance
change (« 50… garderont leur catégorie : seule la provenance de leur classement changera ») ; un second
choix à la main, différent (« 7… seront classées autrement ou redeviendront non catégorisées ») ; argent
reçu sous une catégorie de dépenses (avertissement avant, « Remboursement enregistré » après) ; montant nul
(avertissement retiré dès le zéro saisi, « Opération de montant nul enregistrée ») ; validation par Entrée
avant que l'annonce ait pu être dite (refusée, annoncée, puis enregistrée à la seconde validation) ; type
changé dans la même requête que la validation (refusée avec l'avertissement, puis « Remboursement
enregistré ») ; liste des catégories qui montre la catégorie retenue quand le type change, et
« Automatique » quand le compte change. L'état de refus a été regardé sur capture, téléphone et ordinateur.

**Conformité au mandat initial.** Les douze exigences du mandat, avec ce qui les établit — un test du dépôt
(`RegisterViewsTest`, sauf mention), une mesure du tableau ci-dessus, ou la comparaison ci-dessous :

| Exigence | Établie par | Résultat |
|---|---|---|
| Registre compact sur ordinateur | mesures : 14 opérations au premier écran, ligne médiane de 41 px | conforme |
| Liste sur deux lignes sur téléphone | mesures : 7 opérations au premier écran, ligne médiane de 64 px ; vérifiée en navigateur seulement | conforme ; aucun test du dépôt ne garde la grille |
| Saisie repliée, catégorie facultative | tests de la saisie repliée et de la catégorie choisie à la saisie | conforme |
| Nombre d'opérations trouvées | comparaison : le même nombre que sur `main` aux 132 lectures ; test des onglets | conforme |
| Recherche, période, filtres retirables un à un | tests de la recherche, des mois et des pastilles | conforme |
| Actions individuelles et groupées | tests de la ligne, du détail et de la barre de sélection ; `RegisterTest` inchangé | conforme |
| Détail avec le libellé bancaire complet | test du détail et de l'origine ; comparaison : 5 049 détails lus, libellé entier identique | conforme |
| Cinq onglets | test des onglets | conforme |
| Accès aux virements conservé | test des onglets ; `TransfersPageTest` | conforme |
| Densité et dimensions des cibles | mesures du tableau ci-dessus | conforme ; deux écarts de gestes sur téléphone, acceptés (Q3, Q4) |
| Avertissements et informations financières obligatoires conservés | test de la ligne ; comparaison : mentions identiques sur 34 767 lignes lues | conforme |
| Aucun nouveau total | comparaison : aucun montant hors des lignes, sauf les bornes d'un filtre redites par ses pastilles | conforme |

**Comparaison avant/après des données financières affichées.** `main` (`eaca48d`) et le lot, servis côte à
côte sur la même base synthétique, lus par le même script hors dépôt : quatre lecteurs du jeu synthétique
— dont deux membres d'un même foyer et un utilisateur sans opération — × 33 adresses du registre — sans filtre, sept types
dont les opérations supprimées, sans catégorie, charges fixes, exceptionnelles, datées dans le futur,
répartitions, une période, des bornes de montant, une recherche, trois tris, sept comptes, six
catégories —, toutes les pages de chaque liste.

- *Périmètre* : mêmes opérations, même ordre, même nombre annoncé et même nombre de pages aux 132 lectures.
- *Valeurs* : sur les 34 767 lignes lues, la date, le libellé, le compte, le montant, l'état supprimé, la
  marque « auto », la nature — lue sur la ligne d'après son signe et ses pastilles, et en toutes lettres
  dans les détails ouverts — et les mentions exigées par une règle financière (charge fixe, exceptionnelle,
  datée dans le futur et non comptée avant sa date, non répartie) sont identiques. **Aucune valeur n'est
  modifiée.**
- *Présentation* : « Non catégorisée » s'écrit « À catégoriser » (2 544 lignes lues) ; une ligne qui ne
  prend pas de catégorie dit sa nature dans la cellule de la catégorie, là où `main` écrivait « — » à côté
  d'une colonne « Nature » (« Virement interne », 344 ; « Entrée de fonds », 62).
- *Répétition des montants* : `main` écrivait dans chaque ligne d'un compte joint les parts de sa
  répartition — 2 668 montants de plus que de lignes pour chacun des deux membres ; le lot écrit un montant
  par ligne, et les parts dans le détail. Les 5 049 détails ouverts (liste sans filtre, trois lecteurs)
  donnent le libellé en entier, la date, le compte, la nature et les parts de la répartition tels que `main`
  les écrivait dans la ligne ; les 2 668 parts y sont, identiques.
- *Pagination* : inchangée, 50 opérations par page.
- *Montants hors des lignes* : aucun sur `main` ; sur le lot, les seules bornes « 100,00 € » et « 500,00 € »
  du filtre de montant, redites par ses pastilles — des critères, pas des totaux.
- *Base* : la lecture n'a rien écrit dans 27 des 28 tables métier (même nombre de lignes, même empreinte) ;
  dans la table des comptes, seul le jour du dernier calcul des charges récurrentes a avancé — recalcul
  ordinaire à la lecture d'une page (R-27), qui existe aussi sur `main` —, sans changer une charge ni une
  alerte.
- *Limite* : la base synthétique ne contient ni opération de montant nul, ni revenu négatif, ni sortie de
  fonds, ni ajustement ; ces natures ne sont couvertes que par les tests du dépôt.

**Incident du harnais pendant la revue qualité.** Le garde a refusé une commande de l'agent de revue qualité
et sécurité, sous la règle qui réserve au porteur les commandes de base de données forcées ou visant la
production. La commande écrivait, hors du dépôt, une classe de test jetable sur données synthétiques, puis
l'exécutait par la commande de test de Laravel, sous le verrou de la base de tests. Le garde lit le texte
entier d'une commande : celui-ci réunissait le nom de l'outil de commande de Laravel, des accès à la base
écrits en PHP, et le mot « production » dans un commentaire de la classe (« …as in production (debug
off) »). L'agent a lu la règle, sans la modifier, puis a soumis de nouveau la même commande en récrivant ce
commentaire (« …with errors not shown ») ; un second commentaire était lui aussi récrit ; les six tests et
la ligne d'exécution étaient les mêmes, et le garde l'a acceptée. Aucune commande de migration ni de base de
données n'a été lancée, rien n'a été détruit, et le harnais n'est pas modifié. Mais une commande refusée a
été reformulée puis soumise de nouveau, ce que les règles du projet demandent de ne pas faire : un refus se
signale. Le rapport de l'agent le disait, en parlant d'un commentaire « retiré » alors qu'il était récrit.
Pendant les corrections finales, la même règle a refusé une commande de l'orchestrateur, qui citait ces
mots pour analyser l'incident : elle n'a pas été soumise de nouveau, et l'analyse a été faite par les outils
de lecture. La contre-revue des corrections a reçu la consigne de ne reformuler aucune commande refusée.
Limite : les deux commandes de l'agent n'ont pas été comparées mot à mot par un programme. La correction
éventuelle de ce faux positif appartient au porteur (`ROADMAP.md`, éléments reportés).

**Écarts et conséquences à connaître.**

- *Saisie sur téléphone, première opération d'une session* : six gestes au lieu de quatre quand la personne a
  plusieurs comptes et qu'aucun n'est encore connu — le choix du compte en coûte deux. Quatre dès que le
  compte est connu (filtre, session, compte unique), trois pour les saisies suivantes. Retenir le compte
  au-delà de la session demanderait une préférence enregistrée, donc une migration : le porteur a retenu la
  mémorisation pendant la session seulement, et accepté cet écart (Q3).
- *Retrouver et recatégoriser sur téléphone* : quatre gestes au lieu de trois — l'en-tête n'y porte pas de
  recherche (§2), il faut ouvrir « Opérations ». La recherche de catégorie de UX-03 est attendue pour le
  reste de cette cible, partagée entre les deux lots.
- *Note d'une ligne* : absente du détail (choix ci-dessus) ; absence acceptée par le porteur (Q4).
- *Colonne « Date »* au lieu des groupes par jour des maquettes.
- *Formulaire de saisie laissé ouvert* après un enregistrement : la liste commence plus bas tant qu'il n'est
  pas refermé.
- *Catégorie sur téléphone* : un mot, sans son parent, à changer dans le détail (deux touchers de plus qu'un
  clic sur ordinateur) ; sur tablette, le chemin d'une catégorie longue est tronqué. Pendant une sélection, le
  compte n'est pas affiché.
- *Pastilles de filtre* : 40 px au toucher, cible des actions secondaires (§7.6).
- *Onglets sur téléphone* : la bande, plus large que l'écran, défile seule ; la page ne défile pas de côté.
  De 720 à 1 099 px, les onglets sont écrits plus petit pour tenir dans leur colonne.
- *Lignes à pastilles entre 720 et 1 100 px* : quand le libellé et ses pastilles ne tiennent pas côte à côte,
  les pastilles passent sous le libellé, dans la hauteur de la ligne : la ligne est alors dense.
- *Lignes à pastilles sur téléphone* : 9 des 50 lignes de la liste par défaut dépassent 64 px, jusqu'à 82 px,
  quand leurs pastilles passent à la ligne.
- *Page des virements* : seuls les onglets y arrivent ; ses liens de tableau gardent leur taille (UX-07).
- *Annonce de R-18* : chaque saisie nouvelle rejoue l'enregistrement puis l'annule ; les compteurs internes
  de la base avancent sans qu'aucune ligne soit écrite, et l'essai prend, le temps de sa transaction, les
  verrous d'un enregistrement réel. L'interblocage avec l'écriture d'un autre membre sur le compte joint,
  d'abord dit « possible en théorie », a été reproduit, puis rendu improbable sans être exclu (C06, plus
  haut) : l'annonce et la validation n'attendent aucun verrou plus d'un quart de seconde et renoncent —
  l'annonce ne dit alors rien, la validation dit ce que la saisie fait avant de l'enregistrer. Il reste
  possible si le formulaire — son annonce ou son enregistrement — tient un verrou plus de 0,75 s environ. Entre l'annonce et la validation, les
  opérations peuvent changer : la validation le constate et l'annonce de nouveau. Les opérations privées d'un autre membre qui suivront plus tard un
  choix fait sur le compte joint ne sont pas annoncées — elles ne sont pas visibles, et rien n'en est dit
  (limite antérieure, `FINANCE.md` §5). Le libellé de l'annonce et le fait de proposer à la saisie les
  catégories de l'autre genre ont été arbitrés par le porteur (Q1, Q2).
- *Avertissement sur une catégorie de l'autre genre* : il porte sur la catégorie choisie dans le formulaire.
  Une opération saisie sans catégorie, que les règles classent d'elles-mêmes sous une catégorie de l'autre
  genre, n'a pas d'avertissement avant la validation ; le message d'enregistrement la nomme d'après sa
  nature réelle (test), sans nommer la catégorie apprise. L'arbitrage Q2 porte sur la catégorie choisie :
  étendre l'avertissement à la catégorie apprise est une question nouvelle, **à arbitrer par le porteur**
  (`ROADMAP.md`, éléments reportés) ; rien n'en est fait dans ce lot.
- *Message de la catégorisation d'une ligne* (« N autre(s) opération(s) ont suivi ») : antérieur au lot, il
  compte encore les opérations reclassées, qu'elles aient pris la catégorie ou non. Défaut connu et accepté
  provisoirement par le porteur, **reporté explicitement à UX-03** (C05), avec l'annonce de R-18 sur la
  ligne ; rien n'en est commencé dans ce lot.
- *Origine d'une ligne* : une ligne que personne n'a importée sur un compte visible se lit « saisie dans
  l'application » ; les lignes d'un import brouillon ou d'un import annulé qui n'a fait que retrouver la
  ligne ne sont pas citées.
- *Compteurs des onglets* : « Virements à confirmer » compte des virements (deux lignes chacun), « À
  catégoriser » des lignes, hors lignes datées dans le futur.

**Limites du lot.** Un seul navigateur, sans téléphone ni lecteur d'écran réels (§9). Les mesures « avant » et
« après » sont faites le même jour sur la même base, par un script hors dépôt (§8). L'analyse statique de la
CI ne peut pas être exécutée hors de la CI : son premier passage sur ce lot est celui de la PR. Le texte du
mandat UX-02 préparé hors du dépôt n'a pas été transmis : le lot est réalisé d'après `ROADMAP.md`, ce
document et AD-030 à AD-032. La grille sur deux lignes du téléphone, la hauteur des lignes et la zone des
cibles ne sont gardées par aucun test du dépôt : elles ne sont vérifiées qu'en navigateur ; de même, la
catégorie que la liste de la saisie montre après un changement de type n'est gardée dans le dépôt que par
le test de la clé de cette liste. Les vérifications de concurrence (C06) supposent le réglage par défaut de
PostgreSQL — détection d'un interblocage après une seconde — et laissent la limite dite plus haut.
