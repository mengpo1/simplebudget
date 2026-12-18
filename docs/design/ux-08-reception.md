# UX-08 — fiche de réception manuelle

Fiche unique des essais manuels qui conditionnent la réception définitive de la refonte UX (AD-039). Valider
les arbitrages Q1 à Q11 (2026-12-14) n'est pas recevoir la refonte : elle est reçue, ou non, par le porteur
une fois ces essais faits et leurs constats examinés.

**État au 2026-12-18 : aucun essai de cette fiche n'est consigné comme fait par la personne qui le fait** ; REC-001 et REC-003 (I1, I3) sont consignées validées par le porteur sur sa déclaration du 2026-12-18. Les premiers constats du porteur (REC-001 à REC-003, 2026-12-15) sont corrigés et ajoutés en section I, ceux du complément de réception (REC-002, REC-004, REC-005, 2026-12-18) en section J. Chaque case reste « non fait » jusqu'à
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
| S5 — remboursement de santé non pris en compte | `alice`, Santé | une dépense dit « 1 remboursement(s) non pris en compte : voir « Remboursements » » sur sa ligne ; le détail dit pourquoi ; les totaux ne le comptent pas |
| S6 — comptes privés et joints | `alice`, `bob`, `carol`, « Gestion des comptes », « Accès rapide aux comptes » et « Soldes de mes comptes » de l'Accueil | Alice voit ses comptes privés, le compte joint et l'épargne commune ; Bob ne voit aucun compte privé d'Alice, ni dans les listes ni dans les totaux ; Carol ne voit rien du foyer Martin |
| S7 — patrimoine incomplet | `alice` puis `bob`, Patrimoine | le compte titres jamais valorisé est listé comme manquant et le total est dit incomplet, jamais compté pour zéro ; chez Bob, le solde d'ouverture inconnu est dit |

## 3. Comment remplir

Pour chaque essai : faire le parcours entièrement, au clavier, au toucher ou au lecteur d'écran selon la
section ; comparer à l'attendu ; noter ce qui diffère, même mineur. Le statut d'un essai est l'un de :
**non fait** (état initial), **fait — conforme**, **fait — écart** (constat à rapporter), **fait — bloquant**
(perte d'information ou de fonctionnalité), **impossible** (matériel absent : dire lequel).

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
| A1 | Ouvrir http://localhost:8090, saisir `alice` et le mot de passe, « Se connecter » ; laisser le gestionnaire de mots de passe proposer l'enregistrement | formulaire lisible ; « Identifiant » et « Mot de passe » reconnus par le gestionnaire ; arrivée sur l'Accueil | | non fait |
| A2 | Accueil (S1, S2) : lire l'avis DF-023 ; parcourir le graphique des douze mois à la touche Tab | avis en tête, complet ; chaque colonne prend un anneau de focus visible ; la colonne du mois en cours est dite partielle | | non fait |
| A3 | Réduire la fenêtre à environ 820 px puis 390 px de large ; ouvrir et fermer « Plus » | aucune barre de défilement horizontale ; le panneau « Plus » s'ouvre et se referme, au clavier comme à la souris | | non fait |
| A4 | Opérations, « Saisir » : saisir une dépense de 12,50 € sur « Compte courant Alice » avec une catégorie, valider | ce qui suivra est annoncé avant la validation (R-18) ; message de résultat visible sans défiler ; l'opération apparaît dans le registre avec 12,50 € | | non fait |
| A5 | Onglet « À catégoriser » (S3) : choisir une catégorie pour le premier groupe, « Classer les N opérations » | le groupe disparaît de la file ; le message dit combien d'opérations sont classées | | non fait |
| A6 | Importer (S4) : « Compte courant Alice », le fichier, « Continuer » ; lire la vérification ; « Voir ces lignes » ; cocher la case, « Confirmer l'import » | 3 à créer, 5 invalides avec leur motif ; rien d'écrit avant la confirmation ; rapport final avec 3 opérations créées | | non fait |
| A7 | Santé (S5), Patrimoine (S7), Analyses (S2) | mentions « non pris en compte », « incomplet » et « mois non terminé » visibles et compréhensibles | | non fait |

## B. Firefox (macOS ou Windows)

Matériel : ______ · Firefox ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| B1 | Connexion `alice`, Accueil (S1, S2) ; Tab sur les colonnes du graphique | anneau de focus de 3 px sur chaque colonne ; colonne partielle à fond pâle et tirets foncés | | non fait |
| B2 | Opérations : filtres, puis « Saisir » une dépense (comme A4) | annonce R-18, message visible, montant exact | | non fait |
| B3 | « À catégoriser » (S3) : rechercher une catégorie par ses trois premières lettres dans le choix de catégorie d'une ligne | la catégorie cherchée est parmi les premiers résultats ; le bouton dit ce que fera le choix | | non fait |
| B4 | Import (S4), comme A6 | comme A6 | | non fait |
| B5 | Fenêtre à 390 px : Accueil, Opérations, Santé, Patrimoine | aucun débordement horizontal ; tableaux en pile lisibles | | non fait |

## C. Un vrai téléphone (environ 390 px de large)

Matériel : ______ · système ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| C1 | Connexion `alice` par l'adresse du Mac sur le réseau local | clavier adapté à chaque champ ; bouton « Se connecter » non caché par le clavier | | non fait |
| C2 | Accueil (S1, S2) en portrait, puis en paysage | avis lisible ; graphique et tableau lisibles ; colonnes du graphique touchables (Q10 : sous 40 px, noter toute touche manquée) | | non fait |
| C3 | Barre du bas : chaque entrée, puis « Plus » et ses entrées | aucune cible masquée ni touche manquée ; rien du contenu caché sous la barre | | non fait |
| C4 | « + » de la barre du bas : saisir une dépense | le clavier ne cache ni le champ saisi ni le bouton de validation ; message de résultat visible | | non fait |
| C5 | « À catégoriser » (S3) : classer un groupe du bout du doigt | choix de catégorie utilisable au doigt ; groupe classé | | non fait |
| C6 | Importer (S4) depuis le téléphone, le fichier transféré par AirDrop ou dossier partagé | étapes lisibles ; résumé chiffré avant confirmation ; rien d'enregistré avant la confirmation | | non fait |
| C7 | Connexion `bob` puis `carol` (S6) : Accueil et « Gestion des comptes » | aucune donnée privée d'Alice chez Bob ; rien du foyer Martin chez Carol | | non fait |

## D. Une vraie tablette (environ 820 px de large)

Matériel : ______ · système ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| D1 | Connexion `alice` ; Accueil en portrait puis en paysage | mise en page adaptée aux deux orientations, aucun débordement | | non fait |
| D2 | « Plus », « Santé » (S5) : repérer la dépense « non pris en compte » ; « Remboursements », « Remboursement à associer », « Associer à la dépense » sur une autre dépense | ligne « non pris en compte » lisible ; association faite, résultat affiché, totaux mis à jour | | non fait |
| D3 | Patrimoine (S7), puis Analyses (S2) | total dit incomplet ; mois partiel dit | | non fait |
| D4 | Import (S4) | comme C6 | | non fait |

## E. VoiceOver (macOS avec Safari, ou iOS)

Matériel : ______ · système ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| E1 | Connexion `alice` au clavier et à la voix | chaque champ annoncé par son nom ; erreur de connexion annoncée | | non fait |
| E2 | Accueil (S1) | lien d'évitement « Aller au contenu » ; avis « Actions récentes vous concernant » lu ; colonnes du graphique annoncées avec leur mois et leur montant ; mois partiel dit | | non fait |
| E3 | Saisie d'une dépense (A4) | l'annonce de R-18 est lue avant le bouton de validation ; le message de résultat est annoncé sans déplacer le focus | | non fait |
| E4 | Catégorisation (S3) : recherche de catégorie d'une ligne | le nombre de résultats et ce que fera le choix sont annoncés | | non fait |
| E5 | Import (S4) | tableau de vérification : chaque valeur lue avec le nom de sa colonne ; lignes invalides et débit de signe contraire annoncés ; case de confirmation nommée | | non fait |
| E6 | Santé (S5) : la dépense « non pris en compte », puis une association | la mention « non pris en compte » est lue avec la dépense ; le résultat de l'association est annoncé | | non fait |

## F. NVDA sous Windows, si disponible (Firefox ou Chrome)

Matériel : ______ · Windows ______ · NVDA ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| F1 | E1 à E3 avec NVDA | mêmes annonces ; avis DF-023 annoncé (rôle `status`) | | non fait |
| F2 | E4 à E6 avec NVDA | mêmes annonces | | non fait |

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
| G1 | Safari, `alice`, Accueil à 1 280 px de large | défaut connu : tuiles de l'en-tête qui débordent ; noter si un montant ou un libellé devient illisible ou masqué | | non fait |
| G2 | Safari, Opérations (registre) | défaut connu : libellés tronqués ; noter si un libellé, un montant ou une action devient inaccessible | | non fait |
| G3 | Safari, saisie d'une dépense, import (S4), Santé (S5) | chaque action reste possible et chaque message lisible | | non fait |
| G4 | Firefox, mêmes écrans que G1 à G3 | comme ci-dessus | | non fait |

## H. Essais par des utilisateurs

Prévus depuis UX-00, jamais faits. Une ou deux personnes du foyer, qui n'ont pas suivi la refonte, sur
l'instance d'essai, sans aide pendant la tâche. Noter, pour chaque tâche : réussie ou non, hésitations, mots
mal compris, durée approximative ; puis la remarque libre de la personne.

| N° | Consigne donnée à la personne (telle quelle) | Attendu | Observations | Statut |
|---|---|---|---|---|
| H1 | « Combien vous reste-t-il à dépenser ce mois-ci ? » | la réponse est trouvée sur l'Accueil sans défiler | | non fait |
| H2 | « Classez les dépenses chez le cordonnier dans une catégorie de votre choix. » | file « À catégoriser », groupe classé | | non fait |
| H3 | « Importez ce relevé sur le compte courant d'Alice. » (S4) | la personne comprend pourquoi 5 lignes ne sont pas importées, et décide en connaissance de cause | | non fait |
| H4 | « Un remboursement de santé n'est pas compté : lequel, et pourquoi ? » (S5) | la dépense et la raison sont trouvées | | non fait |
| H5 | « Votre patrimoine total est-il complet ? » (S7) | la personne voit qu'il est incomplet et ce qui manque | | non fait |
| H6 | « Bob peut-il voir le compte privé d'Alice ? » (S6, avec `bob`) | la personne constate que non | | non fait |

## I. Corrections de la réception (2026-12-15)

Corrections demandées par le porteur après ses premiers essais (REC-001 à REC-003), faites dans la même PR.
Chacune est à revoir sur le même matériel que la constatation, de préférence Safari sur Mac et un vrai téléphone.

Matériel : ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| I1 | REC-001 — Analyses, en largeur ordinateur, puis tablette, puis téléphone ; passer de « Mois » à « Année » et revenir ; choisir l'autre référence ; « À date égale » puis « Périodes entières » | « Mois » et « Année » à côté de la période ; « Comparer … à » et « Période en cours » regroupés dans un même cadre, alignés ; le choix en cours encadré et en gras ; sur téléphone, chaque groupe sur sa ligne, sans débordement ; un geste par choix, comme avant ; mêmes chiffres | validée par le porteur (message du 2026-12-18) ; matériel et date de l'essai non précisés | validé par le porteur |
| I2 | REC-002 — Santé : lire le bloc « Remboursements à associer » ; « Associer … à cette dépense » d'une proposition ; sur une dépense, « Remboursements », « Remboursement à associer », « Montant associé », « Associer à la dépense » ; puis « Dissocier le remboursement » | vocabulaire compris sans explication ; colonnes « Montant restant à associer » et « Montant associé » ; confirmation « Dissocier le remboursement ? » ; message « Remboursement dissocié : … » ; une dépense dont le remboursement ne compte plus dit « remboursement(s) non pris en compte » ; la page Gestion des comptes garde « Rapprocher » (rapprochement bancaire) | remplacé par J1 et J2 (complément du 2026-12-18 : « Remboursements » s'appelle désormais « Associer un remboursement » ou « Associer ou dissocier ») | non fait |
| I3 | REC-003 — Menu latéral : « Organisation », « Gestion des comptes » ; sous le menu, « Accès rapide aux comptes » ; Accueil, « Soldes de mes comptes » ; sur téléphone, « Plus », « Gestion des comptes » | aucune hésitation entre les trois rubriques ; chaque nom de compte mène à ses opérations ; Bob ne voit les comptes privés d'Alice dans aucune des trois | validée par le porteur (message du 2026-12-18) ; matériel et date de l'essai non précisés | validé par le porteur |

## J. Complément de réception (2026-12-18)

Demandé par le porteur (REC-002, REC-004, REC-005), fait dans la même PR. À revoir de préférence dans Safari sur
Mac, sur un vrai téléphone, puis avec VoiceOver.

Matériel : ______ · navigateur ______ · date ______ · personne ______

| N° | Parcours exact | Attendu | Observations | Statut |
|---|---|---|---|---|
| J1 | REC-002 — Santé, ordinateur puis téléphone : lire la page sans rien ouvrir ; puis ouvrir chaque ⓘ (titre « Remboursements à associer », cinq indicateurs, « Dépenses de santé », et dans une dépense ouverte « Montant associé » et « Remboursement encore attendu ») | sans rien ouvrir : tous les montants, le nombre de dépenses, les pastilles d'état, les propositions, « à vérifier », « non pris en compte » et les associations à dissocier sont lisibles ; chaque ⓘ ouvre une bulle lisible, entière, sans débordement de la page, refermée par un clic ailleurs | | non fait |
| J2 | REC-005 — Santé : « Associer … à cette dépense » sur une proposition ; puis « Voir la dépense, et dissocier si besoin » dans le message ; « Dissocier le remboursement », lire la confirmation, confirmer, lire le message ; enfin rouvrir plus tard la même dépense par « Associer ou dissocier » | la dépense est ouverte après l'association ; le lien mène au détail, visible sous le message ; le bouton de dissociation se voit sans le chercher ; confirmation et message disent que ce n'est pas une annulation et que la catégorie reste ; le lien du message mène à l'opération du remboursement ; la ligne « dissocié le … » reste dans le détail | | non fait |
| J3 | REC-004 — Accueil, Alertes, Catégories, Charges et abonnements, Virements, Foyer, Crédits, Patrimoine, Analyses (« Totaux ») : ouvrir chaque ⓘ à la souris, au toucher, puis au clavier (Tab jusqu'au ⓘ, Entrée, Échap) | une bulle par ⓘ, sous son bouton ou au milieu de l'écran, jamais coupée ; Échap la referme et le focus reste sur le bouton ; les avertissements (estimation des crédits, valeurs inconnues du patrimoine, répartition du foyer) restent écrits sans rien ouvrir | | non fait |
| J4 | REC-004 — VoiceOver (Safari) ou NVDA (Firefox) : atteindre un ⓘ, l'ouvrir, lire la bulle, la refermer | le bouton est annoncé « Explication : … » avec son état (réduit, développé) ; la bulle ouverte est lue après lui ; rien n'est lu deux fois | | non fait |

## Résultat de la réception

À remplir par le porteur une fois les essais faits.

- Essais faits : ___ sur 48 (dont I1 et I3 validés par le porteur le 2026-12-18) ; impossibles : ___ (lesquels) ; non faits : ___.
- Constats bloquants (perte d'information ou de fonctionnalité), en particulier en G : ______
- Décision du porteur : ☐ refonte reçue ☐ refonte reçue avec réserves (lesquelles) ☐ refonte non reçue —
  date ______

Tant que cette partie n'est pas remplie, la refonte n'est pas reçue.
