# UX-08 — fiche de réception manuelle

Fiche unique des essais manuels qui conditionnent la réception définitive de la refonte UX (AD-039). Valider
les arbitrages Q1 à Q11 (2026-12-14) n'est pas recevoir la refonte : elle est reçue, ou non, par le porteur
une fois ces essais faits et leurs constats examinés.

**Réception d'UX-08 validée par le porteur le 2026-12-24, avec les réserves consignées** (Q4, VoiceOver, NVDA,
et les essais listés au « Résultat de la réception » comme non déclarés conformes). N1 : conforme.

**État au 2026-12-24, avant cette validation (réception utilisateur du porteur)** : réception utilisateur **favorable, sous réserve
de la dernière correction** d'« À catégoriser » (faite, à recevoir : N1) ; arbitrages R1-A, R2-A, R3-A,
S1-B, S2-A, S3-A, S4-A et S5-A validés. Aucun résultat essai par essai n'a été transmis pour M1 et M2 : ils
ne sont pas déclarés conformes. Les réserves restent ouvertes : Q4 (texte seul à 200 %), VoiceOver (E1 à
E6), NVDA (F1, F2). Décompte et réserves inchangés par ailleurs :

**État au 2026-12-22 (réception ciblée de `cb05623` par le porteur)** : sur les 60 essais (M1 et M2 non faits), 47 sont effectués, dont
**20 déclarés conformes** (I1, I3 ; J1, J2, K1 à K6, K8 à K10 ; A4, A7, B1, B2, C3, C4 et G2, rejoués en
non-régression), **1 écart à corriger** (J3) et **26 effectués sans conformité consignée** (le reste de A, B,
C, D, G et H, dont D2, dont la non-régression est reportée) ; 10 sont reportés par décision du porteur (E1 à
E6, F1, F2, J4 et K7 : lecteurs d'écran) et 1 est à revoir (I2, REC-002). Un essai effectué n'est conforme
qu'une fois son constat écrit et déclaré conforme. Observation du porteur jointe à J3 : trop d'informations
dans l'ensemble ; des textes simples et concis, le détail dans un manuel d'utilisation. J3 est corrigé et les
aides raccourcies (choix du porteur du 2026-12-22, « Aides et ⓘ seulement ») : deux essais à recevoir,
section M. La réception d'UX-08 n'est pas définitive. Les premiers constats du porteur (REC-001 à REC-003, 2026-12-15) sont corrigés et ajoutés en section I, ceux du complément de réception (REC-002, REC-004, REC-005, 2026-12-18) en section J. Chaque case reste « non fait » jusqu'à
l'exécution effective de l'essai, par la personne qui le fait, avec la date et le matériel. Une case n'est
jamais cochée d'avance, ni d'après un essai automatique : les scripts de `tests/browser` mesurent Chromium, pas
Safari, Firefox, un appareil réel ni un lecteur d'écran.

Ce que cette fiche ne fait pas : elle ne déclare pas la conformité à WCAG 2.2 AA, qui n'est pas atteinte (Q4
ouverte, voir G) ; elle ne modifie aucun objectif de DESIGN §7. Un défaut constaté est un constat à rapporter,
pas une raison de changer un objectif.

## 1. Préparer

1. Instance isolée, données exclusivement synthétiques : suivre `tests/browser/README.md`, section « Instance
   de réception isolée, sur Mac » (dossier `~/simplebudget-essai`, projet Docker `sb-essai`, base
   `simplebudget_essai`, port 8090). Jamais de relevé, d'identifiant ni de mot de passe bancaire réels.
2. Données : `sh tests/browser/base.sh seed --demo --today=$(date +%F)`. Entre deux essais qui écrivent
   (import, classement, association d'un remboursement) : `sh tests/browser/base.sh restore`.
3. Connexion sur http://localhost:8090 (sur le Mac) ou http://ADRESSE-DU-MAC:8090 (téléphone, tablette :
   README, « Depuis un téléphone ou une tablette du réseau local »). Mot de passe de toutes les personnes
   synthétiques : `essai-ux08-mot-de-passe`. Cinq essais de connexion manqués bloquent une minute.
4. Le relevé à importer : `tests/browser/fixtures/releve-essai-lignes-invalides.csv` (le transférer sur le
   téléphone ou la tablette par AirDrop ou par un dossier partagé, sans service en ligne). Les relevés du
   compte joint générés sont dans `tests/browser/out/files/`.

| Identifiant | Pour quoi |
|---|---|
| `alice` | parcours principal : avis DF-023, Santé « non pris en compte », catégorisation, import, comptes privés et joints |
| `bob` | même foyer : compte privé d'Alice invisible, solde d'ouverture inconnu sur son compte |
| `carol` | personne seule : rien du foyer Martin ne doit apparaître |
| `dora` | aucune donnée : écrans vides qui disent quoi faire |
| `admin` | administration des personnes, aucun compte |

## 2. Situations de test

Toutes présentes après l'étape 2 ; vérifiées sur une instance neuve construite depuis un clone propre le
2026-12-14 (Chromium, script) : ce constat ne remplace aucun essai ci-dessous.

| Situation | Où la trouver | Comportement attendu |
|---|---|---|
| S1 — avis DF-023 | `alice`, Accueil, en tête | « Actions récentes vous concernant » : deux actions de l'administrateur (mot de passe réinitialisé, double authentification retirée), auteur et date, lien « Voir tout le journal » ; placement validé (Q1-A) : en tête |
| S2 — périodes partielles des graphiques | `alice`, Accueil (douze mois) et Analyses | le mois en cours est marqué partiel (« mois non terminé ») : colonne pâle à tirets foncés, et la mention dans le tableau |
| S3 — catégorisation | `alice`, Opérations, onglet « À catégoriser » | environ 230 opérations sans catégorie (229 avec la date du 2026-12-14), groupées par libellé ; un choix + « Classer les N opérations » classe le groupe ; R-18 annoncé avant la validation |
| S4 — import d'un CSV à lignes invalides | `alice`, Importer, « Compte courant Alice », le fichier ci-dessus | réglages repris du dernier import ; 8 lignes lues, 3 « À créer », 5 « Invalides » avec leur motif (date illisible, montant illisible, débit et crédit, montant absent, débit de signe contraire) ; rien n'est écrit avant « Confirmer l'import », qui exige la case « J'importe ce relevé sans ses 5 ligne(s) invalide(s) » |
| S5 — remboursement de santé non pris en compte | `alice`, Santé | une dépense dit « 1 remboursement(s) non pris en compte : voir « Associer ou dissocier » » sur sa ligne ; le détail dit pourquoi ; les totaux ne le comptent pas |
| S6 — comptes privés et joints | `alice`, `bob`, `carol`, « Gestion des comptes », « Accès rapide aux comptes » et « Soldes de mes comptes » de l'Accueil | Alice voit ses comptes privés, le compte joint et l'épargne commune ; Bob ne voit aucun compte privé d'Alice, ni dans les listes ni dans les totaux ; Carol ne voit rien du foyer Martin |
| S7 — patrimoine incomplet | `alice` puis `bob`, Patrimoine | le compte titres jamais valorisé est listé comme manquant et le total est dit incomplet, jamais compté pour zéro ; chez Bob, le solde d'ouverture inconnu est dit |

## 3. Comment remplir

Pour chaque essai : faire le parcours entièrement, au clavier, au toucher ou au lecteur d'écran selon la
section ; comparer à l'attendu ; noter ce qui diffère, même mineur. Le statut d'un essai est l'un de :
**non fait** (état initial), **fait — conforme**, **fait — écart** (constat à rapporter), **fait — bloquant**
(perte d'information ou de fonctionnalité), **impossible** (matériel absent : dire lequel). Depuis les
résultats provisoires du porteur (2026-12-18) : **fait — conformité à consigner** (effectué, mais le constat
n'est pas encore écrit : un essai effectué n'est pas pour autant conforme), **reporté** (par décision du
porteur), **à revoir**.

En tête de chaque section, noter : date, personne, matériel, système et version, navigateur et version,
lecteur d'écran et version, largeur de fenêtre ou orientation.

À noter dans tous les cas : texte coupé ou masqué, débordement horizontal (barre de défilement en bas de
page), élément caché par la barre du bas, message de résultat absent ou non annoncé, montant différent d'un
écran à l'autre, donnée d'une autre personne visible. Une capture d'écran aide ; elle ne contient que des
données synthétiques.

## A. Safari sur macOS

Matériel : ______ · Safari ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| A1 | Ouvrir http://localhost:8090, saisir `alice` et le mot de passe, « Se connecter » ; laisser le gestionnaire de mots de passe proposer l'enregistrement | formulaire lisible ; « Identifiant » et « Mot de passe » reconnus par le gestionnaire ; arrivée sur l'Accueil | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| A2 | Accueil (S1, S2) : lire l'avis DF-023 ; parcourir le graphique des douze mois à la touche Tab | avis en tête, complet ; chaque colonne prend un anneau de focus visible ; la colonne du mois en cours est dite partielle | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| A3 | Réduire la fenêtre à environ 820 px puis 390 px de large ; ouvrir et fermer « Plus » | aucune barre de défilement horizontale ; le panneau « Plus » s'ouvre et se referme, au clavier comme à la souris | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| A4 | Opérations, « Saisir » : saisir une dépense de 12,50 € sur « Compte courant Alice » avec une catégorie, valider | ce qui suivra est annoncé avant la validation (R-18) ; message de résultat visible sans défiler ; l'opération apparaît dans le registre avec 12,50 € | effectué selon le porteur (2026-12-18) ; rejoué en non-régression sur `cb05623` : conforme (porteur, 2026-12-22) | fait — conforme |
| A5 | Onglet « À catégoriser » (S3) : choisir une catégorie pour le premier groupe, « Classer les N opérations » | le groupe disparaît de la file ; le message dit combien d'opérations sont classées | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| A6 | Importer (S4) : « Compte courant Alice », le fichier, « Continuer » ; lire la vérification ; « Voir ces lignes » ; cocher la case, « Confirmer l'import » | 3 à créer, 5 invalides avec leur motif ; rien d'écrit avant la confirmation ; rapport final avec 3 opérations créées | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| A7 | Santé (S5), Patrimoine (S7), Analyses (S2) | mentions « non pris en compte », « incomplet » et « mois non terminé » visibles et compréhensibles | effectué selon le porteur (2026-12-18) ; rejoué en non-régression sur `cb05623` : conforme (porteur, 2026-12-22) | fait — conforme |

## B. Firefox (macOS ou Windows)

Matériel : ______ · Firefox ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| B1 | Connexion `alice`, Accueil (S1, S2) ; Tab sur les colonnes du graphique | anneau de focus de 3 px sur chaque colonne ; colonne partielle à fond pâle et tirets foncés | effectué selon le porteur (2026-12-18) ; rejoué en non-régression sur `cb05623` : conforme (porteur, 2026-12-22) | fait — conforme |
| B2 | Opérations : filtres, puis « Saisir » une dépense (comme A4) | annonce R-18, message visible, montant exact | effectué selon le porteur (2026-12-18) ; rejoué en non-régression sur `cb05623` : conforme (porteur, 2026-12-22) | fait — conforme |
| B3 | « À catégoriser » (S3) : rechercher une catégorie par ses trois premières lettres dans le choix de catégorie d'une ligne | la catégorie cherchée est parmi les premiers résultats ; le bouton dit ce que fera le choix | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| B4 | Import (S4), comme A6 | comme A6 | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| B5 | Fenêtre à 390 px : Accueil, Opérations, Santé, Patrimoine | aucun débordement horizontal ; tableaux en pile lisibles | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |

## C. Un vrai téléphone (environ 390 px de large)

Matériel : ______ · système ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| C1 | Connexion `alice` par l'adresse du Mac sur le réseau local | clavier adapté à chaque champ ; bouton « Se connecter » non caché par le clavier | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| C2 | Accueil (S1, S2) en portrait, puis en paysage | avis lisible ; graphique et tableau lisibles ; colonnes du graphique touchables (Q10 : sous 40 px, noter toute touche manquée) | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| C3 | Barre du bas : chaque entrée, puis « Plus » et ses entrées | aucune cible masquée ni touche manquée ; rien du contenu caché sous la barre | effectué selon le porteur (2026-12-18) ; rejoué en non-régression sur `cb05623` : conforme (porteur, 2026-12-22) | fait — conforme |
| C4 | « + » de la barre du bas : saisir une dépense | le clavier ne cache ni le champ saisi ni le bouton de validation ; message de résultat visible | effectué selon le porteur (2026-12-18) ; rejoué en non-régression sur `cb05623` : conforme (porteur, 2026-12-22) | fait — conforme |
| C5 | « À catégoriser » (S3) : classer un groupe du bout du doigt | choix de catégorie utilisable au doigt ; groupe classé | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| C6 | Importer (S4) depuis le téléphone, le fichier transféré par AirDrop ou dossier partagé | étapes lisibles ; résumé chiffré avant confirmation ; rien d'enregistré avant la confirmation | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| C7 | Connexion `bob` puis `carol` (S6) : Accueil et « Gestion des comptes » | aucune donnée privée d'Alice chez Bob ; rien du foyer Martin chez Carol | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |

## D. Une vraie tablette (environ 820 px de large)

Matériel : ______ · système ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| D1 | Connexion `alice` ; Accueil en portrait puis en paysage | mise en page adaptée aux deux orientations, aucun débordement | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| D2 | « Plus », « Santé » (S5) : repérer la dépense « non pris en compte » ; « Remboursements », « Remboursement à associer », « Associer à la dépense » sur une autre dépense | ligne « non pris en compte » lisible ; association faite, résultat affiché, totaux mis à jour | effectué selon le porteur (2026-12-18), conformité à consigner ; non-régression sur `cb05623` reportée par le porteur (2026-12-22) | fait — conformité à consigner |
| D3 | Patrimoine (S7), puis Analyses (S2) | total dit incomplet ; mois partiel dit | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| D4 | Import (S4) | comme C6 | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |

## E. VoiceOver (macOS avec Safari, ou iOS)

Matériel : ______ · système ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| E1 | Connexion `alice` au clavier et à la voix | chaque champ annoncé par son nom ; erreur de connexion annoncée | reporté par décision du porteur (message du 2026-12-18) | reporté |
| E2 | Accueil (S1) | lien d'évitement « Aller au contenu » ; avis « Actions récentes vous concernant » lu ; colonnes du graphique annoncées avec leur mois et leur montant ; mois partiel dit | reporté par décision du porteur (message du 2026-12-18) | reporté |
| E3 | Saisie d'une dépense (A4) | l'annonce de R-18 est lue avant le bouton de validation ; le message de résultat est annoncé sans déplacer le focus | reporté par décision du porteur (message du 2026-12-18) | reporté |
| E4 | Catégorisation (S3) : recherche de catégorie d'une ligne | le nombre de résultats et ce que fera le choix sont annoncés | reporté par décision du porteur (message du 2026-12-18) | reporté |
| E5 | Import (S4) | tableau de vérification : chaque valeur lue avec le nom de sa colonne ; lignes invalides et débit de signe contraire annoncés ; case de confirmation nommée | reporté par décision du porteur (message du 2026-12-18) | reporté |
| E6 | Santé (S5) : la dépense « non pris en compte », puis une association | la mention « non pris en compte » est lue avec la dépense ; le résultat de l'association est annoncé | reporté par décision du porteur (message du 2026-12-18) | reporté |

## F. NVDA sous Windows, si disponible (Firefox ou Chrome)

Matériel : ______ · Windows ______ · NVDA ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| F1 | E1 à E3 avec NVDA | mêmes annonces ; avis DF-023 annoncé (rôle `status`) | reporté par décision du porteur (message du 2026-12-18) | reporté |
| F2 | E4 à E6 avec NVDA | mêmes annonces | reporté par décision du porteur (message du 2026-12-18) | reporté |

Si aucun poste Windows n'est disponible : statut « impossible », sans conclusion sur NVDA.

## G. Zoom du texte seul à 200 % (WCAG 1.4.4, Q4)

Anomalie connue et laissée ouverte (Q4) : la racine des styles fige la taille du texte ; avec le texte seul
agrandi à 200 %, les tuiles de l'en-tête de l'accueil débordent et des libellés du registre sont tronqués. Le
report de la correction est accepté **sous réserve de ces essais** : toute perte d'information ou de
fonctionnalité constatée ici est soumise au porteur, avec la capture et l'écran.

Réglage : Safari, menu Présentation, « Zoom du texte seulement » puis agrandir jusqu'à 200 % ; Firefox, menu
Affichage, Zoom, « Zoom texte seulement », puis Cmd + (ou Ctrl +) jusqu'à 200 %.

| N° | Parcours exact | Attendu | Observations (dire : perte d'information ? perte de fonctionnalité ?) | Statut |
|---|---|---|---|---|
| G1 | Safari, `alice`, Accueil à 1 280 px de large | défaut connu : tuiles de l'en-tête qui débordent ; noter si un montant ou un libellé devient illisible ou masqué | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| G2 | Safari, Opérations (registre) | défaut connu : libellés tronqués ; noter si un libellé, un montant ou une action devient inaccessible | effectué selon le porteur (2026-12-18) ; rejoué en non-régression sur `cb05623` : conforme (porteur, 2026-12-22) | fait — conforme |
| G3 | Safari, saisie d'une dépense, import (S4), Santé (S5) | chaque action reste possible et chaque message lisible | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| G4 | Firefox, mêmes écrans que G1 à G3 | comme ci-dessus | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |

## H. Essais par des utilisateurs

Prévus depuis UX-00. H1 à H6 signalés comme effectués par le porteur dans son message du 2026-12-18 ; conformité non consignée, date exacte des essais non documentée. Une ou deux personnes du foyer, qui n'ont pas suivi la refonte, sur
l'instance d'essai, sans aide pendant la tâche. Noter, pour chaque tâche : réussie ou non, hésitations, mots
mal compris, durée approximative ; puis la remarque libre de la personne.

| N° | Consigne donnée à la personne (telle quelle) | Attendu | Observations | Statut |
|---|---|---|---|---|
| H1 | « Combien vous reste-t-il à dépenser ce mois-ci ? » | la réponse est trouvée sur l'Accueil sans défiler | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| H2 | « Classez les dépenses chez le cordonnier dans une catégorie de votre choix. » | file « À catégoriser », groupe classé | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| H3 | « Importez ce relevé sur le compte courant d'Alice. » (S4) | la personne comprend pourquoi 5 lignes ne sont pas importées, et décide en connaissance de cause | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| H4 | « Un remboursement de santé n'est pas compté : lequel, et pourquoi ? » (S5) | la dépense et la raison sont trouvées | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| H5 | « Votre patrimoine total est-il complet ? » (S7) | la personne voit qu'il est incomplet et ce qui manque | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |
| H6 | « Bob peut-il voir le compte privé d'Alice ? » (S6, avec `bob`) | la personne constate que non | effectué selon le porteur (message du 2026-12-18) ; conformité, matériel et date à consigner | fait — conformité à consigner |

## I. Corrections de la réception (2026-12-15)

Corrections demandées par le porteur après ses premiers essais (REC-001 à REC-003), faites dans la même PR.
Chacune est à revoir sur le même matériel que la constatation, de préférence Safari sur Mac et un vrai téléphone.

Matériel : ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| I1 | REC-001 — Analyses, en largeur ordinateur, puis tablette, puis téléphone ; passer de « Mois » à « Année » et revenir ; choisir l'autre référence ; « À date égale » puis « Périodes entières » | « Mois » et « Année » à côté de la période ; « Comparer … à » et « Période en cours » regroupés dans un même cadre, alignés ; le choix en cours encadré et en gras ; sur téléphone, chaque groupe sur sa ligne, sans débordement ; un geste par choix, comme avant ; mêmes chiffres | validée par le porteur (message du 2026-12-18) ; matériel et date de l'essai non précisés | validé par le porteur |
| I2 | REC-002 — Santé : lire le bloc « Remboursements à associer » ; « Associer … à cette dépense » d'une proposition ; sur une dépense, « Remboursements », « Remboursement à associer », « Montant associé », « Associer à la dépense » ; puis « Dissocier le remboursement » | vocabulaire compris sans explication ; colonnes « Montant restant à associer » et « Montant associé » ; confirmation « Dissocier le remboursement ? » ; message « Remboursement dissocié : … » ; une dépense dont le remboursement ne compte plus dit « remboursement(s) non pris en compte » ; la page Gestion des comptes garde « Rapprocher » (rapprochement bancaire) | remplacé par J1 et J2 (complément du 2026-12-18 : « Remboursements » s'appelle désormais « Associer un remboursement » ou « Associer ou dissocier ») | à revoir (porteur, 2026-12-18) |
| I3 | REC-003 — Menu latéral : « Organisation », « Gestion des comptes » ; sous le menu, « Accès rapide aux comptes » ; Accueil, « Soldes de mes comptes » ; sur téléphone, « Plus », « Gestion des comptes » | aucune hésitation entre les trois rubriques ; chaque nom de compte mène à ses opérations ; Bob ne voit les comptes privés d'Alice dans aucune des trois | validée par le porteur (message du 2026-12-18) ; matériel et date de l'essai non précisés | validé par le porteur |

## J. Complément de réception (2026-12-18)

Demandé par le porteur (REC-002, REC-004, REC-005), fait dans la même PR. À revoir de préférence dans Safari sur
Mac, sur un vrai téléphone, puis avec VoiceOver.

Matériel : ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| J1 | REC-002 — Santé, ordinateur puis téléphone : lire la page sans rien ouvrir ; puis ouvrir chaque ⓘ (titre « Remboursements à associer », cinq indicateurs, « Dépenses de santé », et dans une dépense ouverte « Montant associé » et « Remboursement encore attendu ») | sans rien ouvrir : tous les montants, le nombre de dépenses, les pastilles d'état, les propositions, « à vérifier », « non pris en compte » et les associations à dissocier sont lisibles ; chaque ⓘ ouvre une bulle lisible, entière, sans débordement de la page, refermée par un clic ailleurs | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |
| J2 | REC-005 — Santé : « Associer … à cette dépense » sur une proposition ; puis « Voir la dépense, et dissocier si besoin » dans le message ; « Dissocier le remboursement », lire la confirmation, confirmer, lire le message ; associer de nouveau, puis changer les dates de la période personnalisée ou les comptes choisis ; enfin rouvrir plus tard la même dépense par « Associer ou dissocier » | la dépense est ouverte après l'association ; le lien mène au détail, visible sous le message ; le bouton de dissociation se voit sans le chercher ; confirmation et message disent que ce n'est pas une annulation et que la catégorie reste ; le lien du message mène à l'opération du remboursement ; la ligne « dissocié le … » reste dans le détail | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |
| J3 | REC-004 — Accueil, Alertes, Catégories, Charges et abonnements, Virements, Foyer, Crédits, Patrimoine, Analyses (« Totaux ») : ouvrir chaque ⓘ à la souris, au toucher, puis au clavier (Tab jusqu'au ⓘ, Entrée, Échap) | une bulle par ⓘ, sous son bouton ou au milieu de l'écran, jamais coupée ; Échap la referme et le focus reste sur le bouton ; les avertissements (estimation des crédits, valeurs inconnues du patrimoine, répartition du foyer) restent écrits sans rien ouvrir | à corriger selon le porteur (réception ciblée de `cb05623`, 2026-12-22) ; observation jointe : trop d'informations dans l'ensemble, le porteur souhaite des textes simples et concis, le détail dans un manuel d'utilisation | fait — écart (à corriger) |
| J4 | REC-004 — VoiceOver (Safari) ou NVDA (Firefox) : atteindre un ⓘ, l'ouvrir, lire la bulle, la refermer | le bouton est annoncé « Explication : … » avec son état (réduit, développé) ; la bulle ouverte est lue après lui ; rien n'est lu deux fois | reporté, comme les autres essais au lecteur d'écran (E, F), par décision du porteur du 2026-12-18 | reporté |

## K. Deuxième complément de réception (2026-12-18)

Demandé par le porteur (REC-006, REC-007, REC-008), fait dans la même PR. Choix soumis S1 à S5 :
`ux-08-arbitrages.md`. À revoir dans Safari sur Mac, Firefox, sur un vrai téléphone et une vraie tablette ;
Chromium est seul mesuré par les scripts.

Matériel : ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| K1 | REC-006 — Safari sur Mac, fenêtre large : Opérations, « Saisir » (formulaire « Nouvelle opération » : type, date, compte, montant, libellé, catégorie), avec la date remplie puis effacée ; Opérations, « Filtres » (listes, dates vides puis remplies, recherche) ; Santé, une dépense ouverte (liste « Remboursement à associer », montant) ; Profil, Sécurité (mots de passe) | champs, listes, dates et recherche de la même hauteur que les boutons voisins (40 px), même bordure, même arrondi, alignés sur leur bord inférieur ; chaque liste montre son chevron ; une date vide a la même hauteur qu'une date remplie | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |
| K2 | REC-006 — Firefox, les mêmes écrans que K1, formulaire « Nouvelle opération » compris (date remplie puis effacée) | comme K1 | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |
| K3 | REC-006 — Vrai téléphone (Safari iOS) : « + » puis le formulaire de saisie ; Opérations, « Filtres » ; toucher chaque champ | 44 px pour tous ; la page ne s'agrandit pas quand un champ prend le focus ; une date vide garde sa hauteur | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |
| K4 | REC-006 — Safari, zoom du texte seul à 200 % (comme G) : formulaire de saisie, « Filtres » | aucun texte de champ ni de liste coupé verticalement ; noter tout écart (Q4 reste ouverte) | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |
| K5 | REC-007 — Alertes (S1, `alice`), à la souris, au toucher puis au clavier : sur une alerte, « Autres actions », lire les entrées, « Vu » ; sur une dépense inhabituelle, « Dépense exceptionnelle » ; sur une proposition, « Refuser » | les réponses à l'alerte restent visibles sans ouvrir le menu ; le menu s'ouvre sous son bouton, entier, chaque entrée avec pictogramme et libellé ; Échap le referme, le focus revient au bouton ; l'action faite, le message de résultat est visible | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |
| K6 | REC-007 — Santé (S5), Gestion des comptes (le compte joint), Administration (`admin`) : ouvrir « Autres actions » d'une ligne et en faire une action (puis `restore`) ; puis, sans menu : Gestion des comptes, un compte privé ; Charges et abonnements (« Suivies ») ; Alertes, une hausse de tarif | même comportement que K5 ; une confirmation existante (archiver, désactiver…) est toujours demandée ; aucune action ne manque par rapport à avant ; une action rare seule reste sur sa ligne, sans menu (compte privé : « Archiver » ; charge suivie : « Arrêter le suivi » ; hausse de tarif : « Vu ») | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |
| K7 | REC-007 — VoiceOver ou NVDA, si le porteur les fait : « Autres actions » d'une alerte | annoncé « Autres actions : <type> du <date> », état réduit ou développé ; les entrées lues avec leur libellé, sans le pictogramme | | reporté (comme E et F) |
| K8 | REC-008 — Accueil, ordinateur et téléphone | « Soldes de mes comptes » sans la ligne « Saisir ou consulter des opérations · Gérer les comptes » ; les comptes restent accessibles par leur nom et le menu | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |
| K9 | REC-008 — Téléphone ou tablette : Opérations, filtrer (un compte, une recherche) ; puis le « + » de la barre du bas ; saisir une dépense | pas de bouton « Saisir » dans l'en-tête du registre ; le « + » ouvre le formulaire sur le registre avec les mêmes filtres, et l'adresse les dit ; après l'ajout, les filtres sont toujours là | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |
| K10 | REC-008 — Ordinateur : Opérations | « Saisir » dans l'en-tête, « Importer » seulement dans le menu latéral | conforme (réception ciblée du porteur sur `cb05623`, 2026-12-22) | fait — conforme |

## L. Réception ciblée des derniers compléments (grille)

Le porteur a demandé de ne pas tout refaire. Pour recevoir J et K, il suffit des **12 essais des
modifications** (J1 à J3, K1 à K6, K8 à K10) et des **8 essais de régression** ci-dessous, soit 20 ; J4 et K7 suivent le report des
lecteurs d'écran. Rien d'autre : les montants (1 700 montants de 47 écrans comparés, `DESIGN.md` §10.8), les
règles financières, les permissions et la catégorisation sont inchangés.

| Essai | Pourquoi | Matériel conseillé | Statut |
|---|---|---|---|
| J1 | REC-002, Santé : explications derrière ⓘ | Safari, téléphone | conforme (2026-12-22) |
| J2 | REC-005, associer puis dissocier ; lien qui disparaît quand les dates ou les comptes changent | Safari | conforme (2026-12-22) |
| J3 | REC-004, les ⓘ des autres pages | Safari, téléphone | à corriger (2026-12-22) |
| K1 | REC-006, hauteurs dans Safari, « Nouvelle opération » et « Filtres » compris | Safari (Mac) | conforme (2026-12-22) |
| K2 | REC-006, mêmes écrans dans Firefox | Firefox | conforme (2026-12-22) |
| K3 | REC-006, téléphone : 44 px, pas d'agrandissement au focus, date vide | téléphone (iOS) | conforme (2026-12-22) |
| K4 | REC-006, texte seul à 200 % | Safari | conforme (2026-12-22) |
| K5 | REC-007, menus des Alertes | Safari, téléphone | conforme (2026-12-22) |
| K6 | REC-007, menus des autres rubriques, actions seules restées sur leur ligne | Safari, téléphone | conforme (2026-12-22) |
| K8 | REC-008, accueil sans liens en double | Safari, téléphone | conforme (2026-12-22) |
| K9 | REC-008, « + » qui garde les filtres du registre | téléphone ou tablette | conforme (2026-12-22) |
| K10 | REC-008, en-tête du registre sur ordinateur | Safari | conforme (2026-12-22) |
| A4 | régression : saisie sur ordinateur (« Saisir », REC-008, et hauteurs, REC-006) | Safari | conforme (2026-12-22) |
| C4 | régression : saisie par le « + » (REC-008) | téléphone | conforme (2026-12-22) |
| A7 | régression : Santé (actions de ligne dans un menu, REC-007) | Safari | conforme (2026-12-22) |
| D2 | régression : Santé sur tablette (REC-007) | tablette | reporté (2026-12-22) |
| B1 | régression : accueil dans Firefox (hauteurs, REC-006) | Firefox | conforme (2026-12-22) |
| B2 | régression : filtres et saisie dans Firefox (REC-006) | Firefox | conforme (2026-12-22) |
| G2 | régression : registre au texte agrandi à 200 % (REC-006, Q4) | Safari | conforme (2026-12-22) |
| C3 | régression : barre du bas et « Plus » (le « + » y est toujours) | téléphone | conforme (2026-12-22) |

## M. Correction de J3 et aides courtes (2026-12-22)

À la suite de la réception ciblée de `cb05623` : J3 « à corriger », et l'observation du porteur (trop
d'informations ; des textes simples et concis, le détail dans un manuel), avec son choix « Aides et ⓘ
seulement ». Défaut trouvé (mesuré dans Chromium) : avec le texte agrandi sur téléphone, une bulle d'ⓘ
pouvait dépasser l'écran, et la fin de son texte devenait illisible. Correction : la bulle ne dépasse plus la
fenêtre et son texte y défile. 24 des 27 ⓘ et 12 aides parmi les plus longues sont raccourcis ; le détail est dans
`MANUEL-UTILISATEUR.md` (`DESIGN.md` §5.2 « Aides courtes » et §10.8). Les pages gardent leurs blocs, et
les montants, états et avertissements ne changent pas. Le 2026-12-23, à la suite de la contre-vérification,
cinq aides sont précisées (Solde initial, Reste à vivre, Équivalent mensuel, Montant associé, « Totaux »).
Le contrôle automatique de J3 (`infos.js`, Chromium) ne mesure que les 22 ⓘ visibles sans rien ouvrir :
ceux du détail d'une dépense de Santé ou d'un crédit, et « Vos crédits », sont à regarder dans M1.

| Essai | Parcours | Attendu | Constat | Statut |
|---|---|---|---|---|
| M1 | J3 refait — téléphone (Safari iOS), puis Safari sur Mac avec le texte seul agrandi à 200 % : ouvrir chaque ⓘ de l'accueil, d'Alertes, Catégories, Charges et abonnements, Virements, Foyer, Crédits (et le détail d'un crédit), Patrimoine, Analyses (« Totaux ») et Santé (« Remboursements à associer », puis le détail d'une dépense) ; le refermer en touchant ailleurs, par un second appui, puis au clavier par Échap | chaque bulle s'ouvre entière dans l'écran, sous son bouton ou au-dessus selon la place ; un texte plus long défile dans la bulle ; elle se referme des trois façons ; rien ne reste ouvert par erreur | | non fait |
| M2 | Aides courtes — ordinateur puis téléphone : lire les ⓘ et les aides des écrans (Accueil, Gestion des comptes, Opérations, Imports, Catégories, Analyses, Charges et abonnements, Santé, Crédits, Patrimoine, Foyer, Alertes, Sécurité, Administration) | chaque aide tient en une ou deux phrases et se comprend seule ; aucun montant, état ou avertissement ne manque ; le détail utile se retrouve dans le manuel | | non fait |

## N. Dernière correction (2026-12-24)

Demandée par le porteur avec sa réception favorable : dans « À catégoriser », titre « Par libellé (du plus
fréquent au plus rare) », paragraphe explicatif déplacé dans un ⓘ à côté du titre, annonces de ce que fera
chaque choix conservées et visibles avant validation (`DESIGN.md` §10.8, « Réception utilisateur et
préparation de la clôture »).

| Essai | Parcours | Attendu | Constat | Statut |
|---|---|---|---|---|
| N1 | « Opérations », « À catégoriser », sur ordinateur puis téléphone : lire le titre, ouvrir et refermer son ⓘ ; choisir une catégorie pour un groupe sans valider | titre « Par libellé (du plus fréquent au plus rare) » ; l'ⓘ dit ce que fait un choix et se referme ; sous le groupe, ce que fera le choix est écrit avant la validation ; aucun paragraphe sous le titre | conforme, selon le porteur (2026-12-24) | fait — conforme |

## Résultat de la réception

À remplir par le porteur une fois les essais faits.

- **2026-12-24, décision du porteur** : réception utilisateur favorable, sous réserve de la dernière correction
  (N1). Réserves maintenues : Q4, VoiceOver (E1 à E6), NVDA (F1, F2). Non déclarés conformes : les essais
  reportés (E1 à E6, F1, F2, J4, K7), I2 (à revoir), J3 (écart corrigé, à recevoir par M1), M1, M2 et N1 (sans constat consigné), et les 26 essais
  effectués sans conformité consignée.
- **2026-12-24, N1 et validation** : N1 conforme, selon le porteur. Le porteur **valide la réception d'UX-08
  avec les réserves déjà consignées** : Q4 (texte seul à 200 %, aucune conformité complète à WCAG 2.2 AA),
  VoiceOver (E1 à E6) et NVDA (F1, F2) reportés, J4 et K7 reportés, I2 à revoir, J3, M1 et M2 sans constat
  consigné après correction, 26 essais effectués sans conformité consignée. Aucun de ces essais n'est déclaré
  conforme par cette validation.

- Essais : 61 (44 initiaux, 4 en J, 10 en K, 2 en M, 1 en N). Au 2026-12-22 : 47 effectués, dont 20 déclarés
  conformes (I1, I3, J1, J2, K1 à K6, K8 à K10, A4, A7, B1, B2, C3, C4, G2), 1 écart (J3, corrigé depuis :
  à recevoir par M1) et 26 sans conformité consignée ; 10 reportés (E1 à E6, F1, F2, J4, K7) ; 1 à revoir
  (I2) ; 2 non faits (M1, M2). Section L : 18 conformes sur 20, J3 à corriger, D2 reporté. Impossibles :
  ___ (lesquels).
- Constats bloquants (perte d'information ou de fonctionnalité), en particulier en G : ______
- Décision du porteur : ☐ refonte reçue ☒ **refonte reçue avec réserves** (ci-dessus) ☐ refonte non reçue —
  date **2026-12-24**

Cette partie est remplie : la refonte est reçue avec réserves, d'après le message du porteur du 2026-12-24.
