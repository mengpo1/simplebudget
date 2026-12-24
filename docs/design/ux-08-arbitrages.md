# UX-08 — dossier d'arbitrages

Dossier unique des points que le lot UX-08 soumet au porteur, avec la PR en brouillon
(`claude/ux-08-finitions`). Les choix pris en autonomie sont dans AD-039 (`docs/DECISIONS.md`) ; les mesures,
l'accessibilité, la procédure manuelle et la matrice de réception sont dans `docs/DESIGN.md` §10.8. Chaque
point donne le constat (fait vérifié, sauf mention d'hypothèse), les options, leurs conséquences et une
recommandation. **Rien n'est appliqué tant que le porteur n'a pas répondu** ; aucun objectif de `DESIGN.md` §7
n'est modifié. Les mesures sont celles de Chromium (Playwright 1.63) du 2026-12-14, sur la base synthétique de
UX-08 ; aucun essai dans Firefox ou Safari, sur appareil réel ou avec un lecteur d'écran n'a été fait. Nature
des écarts : **O** ordinaire, **F** dû à une information financière obligatoire, **V** dû au volume de données
du jeu.

## Décisions du porteur (2026-12-14)

Le porteur a validé, le 2026-12-14, **Q1-A, Q2-A, Q3-A, Q4-A, Q5-A, Q6-A, Q7-B, Q8-A, Q9-A, Q10-A et Q11-A**,
ainsi que les réserves et conditions complémentaires formulées lors de la vérification par ChatGPT. Ces
décisions sont consignées dans AD-039. Les mécanismes concernés ne sont pas modifiés davantage : placement de
l'avis (Q1), règles de catégorisation, `Coverage::uncounted()` (Q5), deux versions d'historique (Q6),
stratégie d'exécution des tests (Q8), formulations de R-19 (Q9).

- **Q4, réserve** : l'anomalie du zoom du texte seul à 200 % **reste ouverte**. Le report de sa correction est
  accepté sous réserve des essais manuels ; si une perte d'information ou de fonction est constatée dans Safari
  ou Firefox, le résultat est soumis au porteur. Aucune conformité complète à WCAG 2.2 AA n'est déclarée.
- **Q7-B, mise en œuvre** : les scripts de mesure, les parcours Playwright, les contrôles axe-core et le
  générateur des données synthétiques sont dans `tests/browser`, avec leur README, leurs versions exactes et un
  manifeste npm verrouillé, limité à ces essais. Ils se lancent à la main ; aucune modification de la CI, du
  harnais ou des hooks, aucun job ajouté.
- **Validation des arbitrages et réception** : valider ces onze points n'est pas recevoir la refonte. La
  réception définitive attend les essais manuels de la fiche `design/ux-08-reception.md`, dont aucun n'est fait
  à ce jour. Les objectifs de `DESIGN.md` §7 restent inchangés.

## Q1 — Avis « Actions récentes vous concernant » (DF-023) sur l'accueil

**Constat.** L'avis, obligatoire (DF-023), est en tête de l'accueil. Avec deux actions d'administration, comme
à l'audit, il pèse 102 / 169 / 304 px (ordinateur / tablette / téléphone) après compactage — 124 / 192 px
avant — et le premier chiffre de l'accueil est à 0,38 / 0,36 / 0,68 écran pour une cible de 0,30 ; cinq
indicateurs sur cinq sur ordinateur et tablette, deux sur cinq sur téléphone. Sans l'avis : 0,24 / 0,19 /
0,30, cinq sur cinq sur ordinateur et tablette, quatre sur cinq sur téléphone (la 5e carte finit à 789 px pour
784 px utiles). L'avis n'existe que s'il y a des actions récentes. Rien n'en est retiré : le conseil et le
lien « Voir tout le journal » sont sur la ligne du titre.

**Options.**

- **A** — Le garder en tête, compacté, et accepter l'écart (F).
- **B** — Le placer sous les indicateurs.
- **C** — Une ligne de résumé en tête, la liste sous les indicateurs.

**Conséquences.**

- A : aucune modification de plus ; l'écart au premier chiffre (0,38 pour 0,30) et au cinquième indicateur sur
  téléphone n'existe que les jours où des actions récentes existent.
- B : retrouve 0,24 / 0,19 / 0,30 (mesuré) ; une information de sécurité qui concerne la personne passe sous
  la lecture financière : c'est un choix qui touche à la sécurité, donc au porteur.
- C : garde une trace en tête ; la hauteur de la ligne n'est pas mesurée, et le texte de la ligne et de la
  liste serait à écrire et à tester.

**Recommandation.** **A** : c'est une information de sécurité qui vous concerne, présente seulement quand des
actions récentes existent ; l'écart est classé F.

## Q2 — T9, l'alerte visée est la 13e sur 16

**Constat.** La tâche la plus coûteuse (traiter l'alerte de hausse visée) demande 2,35 / 1,80 / 4,27 écrans de
défilement pour 1,5 sur ordinateur et 4,0 sur téléphone visés (tablette : 1,80, sans cible propre) : manquée
aux deux tailles visées. L'alerte de hausse visée est la 13e de 16 alertes ouvertes, triées par date ; c'est
le même cas qu'à l'audit (2 126 px). Avant : 7,0 / 18,8.

**Options.**

- **A** — Accepter l'écart (O).
- **B** — Trier autrement les alertes ouvertes, dans un lot ultérieur.

**Conséquences.**

- A : aucun changement ; le résultat dépend de la place de l'alerte dans la liste du jeu synthétique, donc du
  volume (hypothèse, non mesurée : l'objectif serait tenu avec moins d'alertes ouvertes).
- B : un ordre d'affichage à définir (non défini ici) ; aucune règle de détection ni d'alerte ne devrait
  changer, mais un autre tri est un choix de présentation à valider ; mesure à refaire.

**Recommandation.** **A**.

## Q3 — T2 sur téléphone : défilé de 3,2 écrans

**Constat.** Classer dix opérations une à une demande 23 gestes (objectif ≤ 21 : écart de gestes accepté par
le porteur en UX-03, C03) et, sur téléphone, 3,2 écrans de défilement pour ≤ 2,0. Après « Entrée », le focus
ne passe pas à la ligne suivante (les 13 gestes mesurés en UX-03 pour cette tâche ne sont pas reproduits), et
chaque ligne suivante est ramenée au centre de la fenêtre. Faire passer le focus à la ligne suivante
demanderait du JavaScript applicatif, ce que le mandat interdit.

**Options.**

- **A** — Accepter l'écart (O).
- **B** — Autoriser plus tard ce petit comportement en JavaScript.

**Conséquences.**

- A : aucun changement ; sur ordinateur et tablette, le défilé est nul.
- B : du JavaScript applicatif, aujourd'hui exclu, à tester et à garder sous la politique de sécurité de
  contenu ; ne s'applique que par un mandat explicite.

**Recommandation.** **A**.

## Q4 — Zoom du texte seul à 200 % (WCAG 1.4.4)

**Constat.** Le zoom de la page est conforme (0 débordement de 320 à 1 440 px). `html { font-size: 16px }`
fige la racine : avec le texte seul agrandi à 200 %, les tuiles de l'en-tête de l'accueil débordent de 85 px
(Carol : 56 px) à 1 280 px, et les libellés du registre sont tronqués par des points de suspension (voulus ;
le libellé entier est dans le détail). Cette fonction n'existe que dans Firefox (« Zoom du texte seulement »)
et dans Safari, que ce lot n'a pas pu essayer ; la mesure a été faite dans Chromium, en portant à 200 % la taille de
police de la racine du document (ce qui reproduit l'agrandissement du texte seul) : elle ne remplace pas un
essai dans ces navigateurs.

**Options.**

- **A** — Consigner la limite et corriger dans un lot ultérieur (requêtes de conteneur, ou racine à 100 %).
- **B** — Corriger maintenant.

**Conséquences.**

- A : la limite reste inscrite dans `DESIGN.md` §9 ; elle ne touche pas un montant ni une règle.
- B : modifie la feuille de style de tous les écrans (taille de la racine, tailles en `rem`) : toutes les
  mesures de §7 seraient à refaire, et aucun navigateur concerné n'est disponible pour contrôler le résultat.

**Recommandation.** **A**.

## Q5 — Santé « non compté » : validation de `Coverage::uncounted()`

**Constat.** Le détail d'une dépense de santé disait qu'un remboursement rattaché ne compte nulle part
(supprimé, daté dans le futur, entré dans un virement confirmé, plus une somme reçue ou classé hors Santé). La
ligne de la dépense le dit maintenant — « N remboursement(s) non compté(s) : voir « Remboursements » » — et la
dépense reste affichée au-delà des dix premières. La nouvelle lecture, `Coverage::uncounted()`, est le
complément exact de `refunded()` ; elle ne lit aucun montant, aucun calcul n'est changé (totaux, reste à
charge, R-29). Elle a son test négatif de confidentialité (le remboursement privé d'un autre membre n'est
jamais compté) ; elle ajoute une requête groupée, payée aussi par l'accueil (qui ne lit que
`totals.remaining`) et par la liste des candidates. La revue financière indépendante : aucun constat bloquant.

**Options.**

- **A** — Valider la lecture.
- **B** — La retirer (le détail garde son message, la ligne ne le dit plus).

**Conséquences.**

- A : une requête de plus à coût constant ; la dépense à vérifier se retrouve sans ouvrir son détail.
- B : une dépense dont le remboursement ne compte pas reste invisible sur sa ligne ; la requête en moins est
  sans effet financier.

**Recommandation.** **A**.

## Q6 — Doubles versions d'historique pour un seul geste

**Constat.** *Cause exacte* : `Transaction::choose(lines, null)` sur une ligne au choix manuel écrit une
version « rendue aux règles » (catégorie et source vides), puis `Categorizer::recompute(label)` reclasse la
ligne et écrit une seconde version (catégorie apprise ou du dictionnaire). Même transaction, même auteur, deux
instants à quelques millisecondes. Ne concerne que le retour aux règles d'un choix manuel que les règles
reclassent aussitôt (UX-03, C02, a déjà supprimé le cas de la ligne automatique). L'historique est exact :
l'état intermédiaire a existé dans la transaction ; il ne s'est jamais vu hors de la transaction.

**Options.**

- **A** — Garder.
- **B** — Calculer d'abord ce que donnent les règles et n'écrire qu'une version.
- **C** — Fusionner à l'affichage les versions d'un même auteur dans une même seconde.

**Conséquences.**

- A : aucun risque ; l'historique montre deux lignes pour un geste.
- B : touche le moteur de catégorisation, l'ordre des verrous (AD-034) et la journalisation : arbitrage
  obligatoire ; à tester à deux processus.
- C : aucune écriture changée, mais une logique d'affichage nouvelle, qui risque de masquer deux vrais gestes
  rapprochés.

**Recommandation.** **A**.

## Q7 — AD-030, Q6 : essais en navigateur dans le dépôt et la CI

**Constat.** Le dépôt n'a ni Node ni `package.json`. La CI compte trois jobs : `checks` (30 minutes),
`static-analysis` (10), `docker` (15). Les scripts navigateur de UX-01 à UX-08 sont hors dépôt, perdus avec
chaque conteneur : UX-06, UX-07 et UX-08 ont chacun réécrit leurs scripts d'écrans et de parcours. Bug vu
seulement en navigateur : LOT-03 (conflit de nom avec une fonction de Livewire). UX-08 : aucun bug de
l'application, mais quatre défauts du script de mesure lui-même (délai de Livewire, CSP, cibles repliées,
cadres focalisables). Les tests Livewire couvrent les actions côté serveur.

**Options.**

- **A** — Rien ne change.
- **B** — Les scripts d'UX-08, nettoyés, dans le dépôt (par exemple `tests/browser/*.js` et un README), lancés
  à la main avec un Playwright déjà présent ou par `npx` ; pas de CI.
- **C** — B, plus un job de CI minimal (Chromium seul : connexion, saisie d'une opération, import CSV,
  catégorisation, santé, confidentialité d'un compte privé à l'écran, axe-core sur dix écrans).

**Conséquences.**

- A : les scripts sont à réécrire à chaque lot ; les mesures ne sont pas reproductibles par une autre personne
  ; aucune protection contre une régression vue seulement en navigateur.
- B : demande de décider du dossier, et d'un `package.json` (dépendance de développement, licence Apache-2.0)
  ou d'un usage sans manifeste ; aucun JavaScript applicatif (scripts de test seulement) ; coût de maintenance
  des sélecteurs ; données synthétiques seulement, créées par un script du dépôt ; mesures reproductibles.
- C : un job de plus (environ 3 à 5 minutes, dont 1 à 2 pour installer le navigateur), une dépendance npm
  verrouillée, un audit des dépendances JavaScript à ajouter, et une modification de la CI : autorisation du
  harnais requise (règle permanente nº 9).

**Recommandation.** **B** maintenant ; C reporté au premier défaut que seul un navigateur aurait vu, ou avant
les lots BANK si l'interface d'import change. Motif : simplicité — aucun bug de l'application trouvé en
navigateur depuis LOT-03, et les tests Livewire couvrent les actions.

## Q8 — Durée de la suite de tests

**Constat.** Mesure du 2026-12-14 (conteneur à 4 cœurs, sur `2a72258`) : `make check` 3,5 s ; `make
test-harness` 36,8 s ; `php artisan test` 554,9 s pour 1 362 tests et 276 326 assertions ; total d'environ 595
s. CI sur `main` (`862f305`) : étape `checks` 802 s (limite de 30 minutes), `docker` 96 s, `static-analysis` 8
s. Sur `Feature/Health` (46 s) : PHP 59 %, PostgreSQL 28 %, attente 13 %. Médiane 0,12 s ; 45 tests de plus de
2 s font 187 s (34 %). Aucun nom de test dupliqué ; les longs tests couvrent chacun une limite distincte :
rien à retirer sans réduire la couverture. Rien n'est appliqué.

**Options.**

- **A** — Ne rien changer.
- **B** — Exécution en parallèle : dépendance `paratest`, base à isoler par processus.
- **C** — PostgreSQL de test sans `fsync` : fichiers Compose et CI.

**Conséquences.**

- A : la CI reste autour de 13 à 14 minutes (802 s mesurés) sous une limite de 30.
- B : nouvelle dépendance de développement, à auditer ; risque de tests qui partagent une base ou un fichier ;
  gain non mesuré.
- C : modifie la configuration de la pile de test ; touche le harnais et la CI (autorisation requise) ; gain
  non mesuré ; ne doit jamais s'appliquer à une base de production.

**Recommandation.** **A** : ne rien changer tant que la CI reste sous 15 minutes ; B ou C seraient à mesurer
avant tout choix.

## Q9 — Deux formulations validées : « Revenu négatif enregistré » et « revenu diminué »

**Constat.** L'inventaire du vocabulaire (R-19) est cohérent ; une seule formulation a été changée (« ni comme
dépenses ni comme revenus », import). Reste une double formulation, toutes deux validées : la notice de saisie
« Revenu négatif enregistré » (AD-034, 8) et « revenu diminué » (AD-033, Q2 et C03), employé dans le manuel.
La revue qualité a fait rétablir « revenu diminué » dans le manuel, qui l'avait remplacé par « revenu négatif
».

**Options.**

- **A** — Garder les deux.
- **B** — Aligner l'écran sur « revenu diminué ».

**Conséquences.**

- A : aucune décision validée n'est touchée ; deux mots pour une même règle, aux deux endroits où chacun a été
  validé.
- B : modifie une notice d'AD-034 (décision validée, arbitrage du porteur obligatoire) et les tests qui
  vérifient son texte.

**Recommandation.** **A**.

## Q10 — Colonnes des graphiques sous la règle maison de 40 px

**Constat.** Sur téléphone, les colonnes des graphiques mesurent 24 × 77 px (analyses) et 22 × 77 px
(patrimoine), adjacentes : sous la règle maison de 40 px (`DESIGN.md` §5.2). WCAG 2.5.8 (24 px) est tenu par
l'exception « équivalent » : chaque colonne a le même lien, d'au moins 24 px, dans le tableau sous le
graphique (vérifié pour toutes). Même écart depuis UX-07 pour le patrimoine, accepté alors.

**Options.**

- **A** — Accepter l'écart.

**Conséquences.**

- A : un doigt peut manquer une colonne ; le tableau équivalent est toujours à portée. Hypothèse : des
  colonnes plus larges ne tiendraient plus à douze sur la largeur d'un téléphone.

**Recommandation.** **A**.

## Q11 — Longueur de quatre écrans d'ordinateur et de six écrans de téléphone

**Constat.** Objectifs : aucun écran par défaut au-delà de 3,5 écrans d'ordinateur ni de 6 écrans de téléphone
(25 écrans mesurés). Sur ordinateur, quatre dépassent : catégories 3,57 ; analyses 4,29 ; patrimoine 3,71 ;
alertes 3,71 (avant : 7 sur 18 ; rejeu de l'ancien code : 6 sur 25). Sur téléphone, six dépassent : imports
7,73 ; catégories 6,23 ; analyses 11,45 ; charges 7,41 ; patrimoine 7,27 ; alertes 6,24 (avant : 10 sur 18 ;
rejeu : 10 sur 25). Nature : catégories, alertes, imports et charges, V (volume du jeu) ; analyses et
patrimoine, F (tableaux équivalents aux graphiques, mois sans donnée, manquants listés).

**Options.**

- **A** — Accepter les écarts en les classant V et F.

**Conséquences.**

- A : les objectifs restent inscrits dans `DESIGN.md` §7, manqués, et rapportés tels quels ; raccourcir
  davantage ces écrans passerait par masquer des informations obligatoires (F) ou des lignes (V), arbitrage de
  chaque écran.

**Recommandation.** **A**.

## Tests manuels à faire par le porteur

Chromium seul était disponible pour ce lot ; **aucun de ces essais n'a été fait**. La procédure, avec ce qu'il
faut observer et une case « fait / pas fait » par essai, est dans `docs/DESIGN.md` §10.8. Résumé :

- Safari sur macOS : connexion, accueil, saisie d'une dépense, catégorisation d'une ligne, texte seul agrandi
  à 200 %.
- Firefox, si disponible : accueil, graphique des douze mois, texte seul agrandi à 200 %.
- Un vrai téléphone et une vraie tablette : connexion, accueil, saisie d'une dépense, catégorisation d'une
  ligne, import d'un CSV synthétique, rattachement d'un remboursement.
- VoiceOver et NVDA : les mêmes parcours, avec l'annonce des messages de résultat (rôles `status` et `alert`),
  de l'annonce de R-18 avant la validation, des tableaux en pile et de la recherche de catégorie.

La fiche unique de réception, qui remplace ce résumé pour les essais, est `design/ux-08-reception.md`. La
refonte n'est pas déclarée définitivement validée avant ces essais.

## Complément de réception (2026-12-18) — choix soumis (R1 à R3)

**Transcription corrigée (2026-12-19, à la demande du porteur)** : les réponses « Q1-A, Q2-B, Q3-A » du
message du porteur du 2026-12-18 portaient respectivement sur **REC-006, REC-007 et REC-008** (questions de
la vérification externe), et **non sur R1 à R3**. Elles avaient été transcrites à tort comme R1-A, R2-B et
R3-A, et R2-B appliqué (le « ? » de l'accueil rétabli, commit `81c437b`) ; cette application est retirée.
**Décision du porteur (2026-12-24)** : **R1-A, R2-A et R3-A**, l'état réalisé, sans changement.

Demandé par le porteur (REC-002, REC-004, REC-005) et réalisé en autonomie, comme il l'a autorisé ; aucun de
ces choix ne touche une règle financière, une décision validée ni la sécurité. Ils sont regroupés ici pour être
confirmés ou changés d'un mot. Mesures et détails : `DESIGN.md` §10.8, « Complément de réception ».

### R1 — Ce qui passe derrière un ⓘ, et ce qui reste écrit

- **A (réalisé ; choisi par le porteur le 2026-12-24)** : derrière un ⓘ, les seules explications (introductions de page, définitions
  d'indicateurs et de colonnes, aide d'un champ) ; restent écrits les montants, états, avertissements et
  alertes, l'incomplet et l'estimé, ce qu'une action va changer (R-18, R-19), les consignes pour agir, la
  sécurité et les états vides (règle au `DESIGN.md` §5.2). Douze ⓘ hors accueil et Santé. Le 2026-12-24, à la demande du
  porteur, un treizième : « Par libellé », dans « À catégoriser ».
- B : en plus, passer derrière un ⓘ des textes laissés visibles faute de certitude — avis R-18 des opérations
  et de la file, carte « Hausses de prix récentes » (formulations de UX07-C01), aide de l'import et de
  l'échéancier de crédit. Pages plus courtes, mais des avertissements validés deviendraient invisibles sans clic.
- C : revenir aux textes visibles hors Santé (REC-004 réduit au seul composant).

### R2 — Les définitions « ? » de l'accueil deviennent des ⓘ

- **A (réalisé ; choisi par le porteur le 2026-12-24)** : un seul composant et un seul pictogramme pour toute l'application ; le texte
  des cinq définitions est inchangé, il s'ouvre dans une bulle au lieu d'un repli.
- B : garder le « ? » de l'accueil (deux signes pour la même fonction).

### R3 — Associer une dépense hors de la période affichée

Une proposition peut associer un remboursement à une dépense d'une autre période (jusqu'à 180 jours avant
lui), par exemple une dépense de décembre remboursée en janvier, vue depuis l'année en cours.

- **A (réalisé ; choisi par le porteur le 2026-12-24)** : la période affichée ne change pas ; le lien du message affiche le jour de la
  dépense (période personnalisée d'un jour), la dépense ouverte avec sa dissociation.
- B : passer la page entière sur la période de la dépense après l'association (les indicateurs changent
  sous les yeux de la personne).

## Deuxième complément de réception (2026-12-18) — choix soumis (S1 à S5)

**Décisions du porteur** : S1-B le 2026-12-19 ; **S2-A, S3-A, S4-A et S5-A** le 2026-12-24 (l'état réalisé,
sans changement ; S1-B confirmé le même jour).

Demandé par le porteur (REC-006, REC-007, REC-008) et réalisé en autonomie ; aucun de ces choix ne touche une
règle financière, une permission, la catégorisation ni la sécurité. Règles au `DESIGN.md` §5.2, mesures au
§10.8, « Deuxième complément de réception ». Chaque point se confirme ou se change d'un mot (S1-A…).

### S1 — Quelles actions passent dans « Autres actions »

Une ligne garde visibles ses réponses et ses actions fréquentes ; les actions rares passent au menu. Les
choix d'une charge détectée (c'est la décision elle-même) et les deux actions d'une catégorie restent visibles.

- A (livré dans `81c437b`) : toute action rare au menu, même seule : un menu d'une entrée pour un compte non
  joint (« Archiver »), une charge suivie (« Arrêter / Reprendre le suivi ») et une hausse de tarif (« Vu »).
- **B (réalisé le 2026-12-19 ; choisi par le porteur le 2026-12-19)** : le menu ne regroupe que deux
  actions rares ou plus, comme le demande REC-007 (« regrouper les actions multiples ») ; une action rare
  seule reste sur sa ligne. Menus : Alertes de proposition (« Refuser », « Vu ») et de dépense inhabituelle
  (« Dépense exceptionnelle », « Vu ») ; Santé (« Terminer / Rouvrir le suivi », « Voir l'opération ») ;
  compte joint (« Transmettre », « Archiver ») ; Administration (rôle, 2FA, « Désactiver / Réactiver »). Une
  alerte de charge ou d'abonnement ne garde visible que « Décider ».
- C : comme B, et « Terminer / Rouvrir le suivi » visible en Santé ; « Voir l'opération », seule, sans menu.

*Contre-vérification du 2026-12-19* : la règle écrite au `DESIGN.md` §5.2 (« une ligne de deux actions ou moins
n'a pas de menu ») ne disait pas ce que `81c437b` faisait (des menus d'une entrée) ; avec B, règle et
réalisation disent la même chose.

### S2 — « Importer » retiré de l'en-tête du registre

- **A (réalisé ; choisi par le porteur le 2026-12-24)** : à toutes les largeurs, « Importer » est dans le menu (latéral, ou « Plus »
  sous 1 024 px) ; l'en-tête ne le répétait qu'à partir de 1 024 px, à côté du même lien du menu.
- B : le garder comme raccourci de l'en-tête.

### S3 — Le « + » garde les filtres du registre

- **A (réalisé ; choisi par le porteur le 2026-12-24)** : ouvert depuis le registre filtré, le « + » rouvre le registre avec les mêmes
  filtres et le formulaire ouvert, l'adresse disant ces filtres. Le registre lit l'adresse de la page d'où
  l'on vient (en-tête `Referer`), seulement si c'est son propre registre (même hôte, même chemin) ; seuls les
  filtres connus du registre en sont repris, et ils passent par la même lecture que ceux de l'adresse : un
  `Referer` forgé ne peut rien de plus qu'une adresse tapée à la main. Limite : sans `Referer` (navigateur ou
  extension qui le retire), le « + » ouvre le registre sans filtre, comme avant. Sous 1 024 px, le bouton
  « Saisir » du registre disparaît ; à partir de 1 024 px il reste, et ne change pas.
- B : le « + » ouvre toujours un registre sans filtre (comportement d'avant ; le bouton « Saisir » serait
  alors à garder sur téléphone pour saisir dans un registre filtré).

### S4 — Texte des champs à 16 px sous 1 024 px

- **A (réalisé ; choisi par le porteur le 2026-12-24)** : sous 1 024 px, champs et listes écrivent en 16 px au lieu de 15 px : en
  dessous, Safari sur iPhone agrandit la page quand un champ prend le focus, et la page ne tient plus dans
  l'écran.
- B : garder 15 px partout (l'agrandissement d'iOS reste).

### S5 — Bordures des boutons secondaires

- **A (réalisé ; choisi par le porteur le 2026-12-24)** : champs et listes ont une bordure `--control` (contraste de 3:1, critère
  1.4.11 : c'est leur seule limite) ; les boutons secondaires gardent `--line-strong`, plus claire, leur texte
  les désignant. Les lignes de tableau, qui portent maintenant un bouton « Autres actions », restent légères.
- B : bordure `--control` aussi pour les boutons secondaires (un seul trait pour tous les contrôles, des
  pages plus chargées).

