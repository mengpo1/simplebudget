# Manuel utilisateur de SimpleBudget

SimpleBudget sert à comprendre vos finances personnelles réelles : ce qui est entré sur vos comptes, ce qui
en est sorti, ce que vous possédez et ce que vous devez. Il enregistre ce qui s'est passé, jamais ce qui est
prévu. Ce manuel va de la première connexion aux exports ; « Se repérer dans l'application », après le
sommaire, dit où trouver chaque écran. L'installation, les sauvegardes et la création des utilisateurs
relèvent du [manuel administrateur](MANUEL-ADMINISTRATEUR.md).

Les montants sont en euros et se saisissent comme « 1 234,56 » ou « 12.50 » : un montant illisible est
refusé, jamais arrondi ni deviné. Tous les exemples de ce manuel sont inventés.

## Sommaire

1. [Connexion et sécurité du compte](#1-connexion-et-sécurité-du-compte)
2. [Gestion des comptes](#2-gestion-des-comptes)
3. [Saisie et correction des opérations](#3-saisie-et-correction-des-opérations)
4. [Import de relevés CSV et OFX](#4-import-de-relevés-csv-et-ofx)
5. [Catégorisation](#5-catégorisation)
6. [Virements entre comptes](#6-virements-entre-comptes)
7. [Rapprochement bancaire](#7-rapprochement-bancaire)
8. [Accueil et ses indicateurs](#8-accueil-et-ses-indicateurs)
9. [Analyses](#9-analyses)
10. [Charges fixes, abonnements et alertes](#10-charges-fixes-abonnements-et-alertes)
11. [Remboursements de santé](#11-remboursements-de-santé)
12. [Crédits](#12-crédits)
13. [Patrimoine](#13-patrimoine)
14. [Foyer et répartitions](#14-foyer-et-répartitions)
15. [Exports](#15-exports)
16. [Valeurs inconnues, partielles et estimées](#16-valeurs-inconnues-partielles-et-estimées)
17. [Ce que SimpleBudget ne fait pas](#17-ce-que-simplebudget-ne-fait-pas)

## Se repérer dans l'application

- **Sur un écran large** (à partir de 1 024 px), le menu est à gauche : « Accueil », « Opérations »,
  « Importer », « Analyses » ; sous « Suivis », « Charges et abonnements », « Santé », « Crédits »,
  « Patrimoine » ; sous « Organisation », « Gestion des comptes », « Catégories », « Foyer ». Les virements à confirmer
  sont un onglet de l'écran « Opérations ». Sous le menu, « Accès rapide aux comptes » donne le nom de vos
  comptes en service : chaque nom ouvre les opérations du compte. La gestion des comptes eux-mêmes (création,
  modification, rapprochement bancaire, archivage) est sous « Organisation », « Gestion des comptes ».
- **Sur tablette et téléphone**, une barre en bas de l'écran porte « Accueil », « Opérations », le bouton
  « + » pour saisir une opération, « Analyses » et « Plus », qui ouvre le reste du menu.
- **En haut de l'écran** : la recherche d'une opération par son libellé ou son montant (absente sur téléphone ; l'écran
  des opérations a la sienne), la cloche des alertes avec le nombre d'alertes à traiter, et le menu à votre
  nom — « Exports », « Sécurité », « Administration » pour un administrateur, « Se déconnecter ». Sur
  tablette et téléphone, ces liens sont à la fin de « Plus ».
- Le nombre affiché à côté d'« Opérations » est celui de vos opérations à catégoriser.
- Le résultat d'une action s'affiche en haut de la fenêtre, où que vous soyez dans la page ; sa croix le
  ferme.
- Un tableau plus large que l'écran défile dans son cadre, sans déplacer la page. Sur téléphone, chaque
  ligne d'un tableau est écrite en pile : chaque valeur suit le nom de sa colonne.
- Au clavier, le premier arrêt de tabulation de chaque page est « Aller au contenu ».
- **Le bouton ⓘ** à côté d'un titre, d'un indicateur ou d'un champ ouvre son explication : d'un clic, d'un
  toucher, ou au clavier par Entrée ou Espace ; Échap, un clic ailleurs ou un second appui la referment. Seules
  les explications y sont : les montants, les états et les avertissements restent écrits sur la page. Une
  explication, comme une aide sous un champ, tient en une ou deux phrases ; le détail est dans ce manuel. Une
  explication longue, ou agrandie, défile dans sa bulle.
- **« Autres actions »**, au bout d'une ligne, ouvre les actions plus rares de cette ligne quand elle en a
  au moins deux (transmettre ou archiver un compte joint, marquer « Vu »…), chacune avec son libellé ; les
  actions courantes, et une action rare seule, restent visibles sur la ligne. Il
  se referme par Échap ou un clic ailleurs.

## 1. Connexion et sécurité du compte

Il n'y a pas d'inscription : un administrateur crée votre compte et vous remet un identifiant et un mot de
passe provisoire. Les réglages décrits ici se trouvent dans « Sécurité », dans le menu à
votre nom.

- **Se connecter.** Saisissez « Identifiant » et « Mot de passe », puis « Se connecter ». Les essais sont
  limités à cinq par minute.
- **Rester connecté.** La case « Rester connecté sur cet appareil (30 jours au plus) » est facultative :
  ce navigateur rouvre alors votre session sans mot de passe pendant 30 jours au plus. Passé ce délai, ou
  après une déconnexion, reconnectez-vous. Ne la cochez pas sur un appareil partagé. Elle est sans effet
  pour un compte protégé par la double authentification : le code est demandé à chaque connexion.
- **Mot de passe provisoire.** À la première connexion, la page « Sécurité » s'ouvre avec le message
  « Choisissez votre propre mot de passe avant de continuer. » Aucune autre page ne s'ouvre avant.
  Renseignez « Mot de passe actuel » (le provisoire), « Nouveau mot de passe (12 caractères au moins) » et
  « Confirmation », puis « Modifier le mot de passe ».
- **Changement et oubli.** Le même formulaire change votre mot de passe ; vos autres sessions sont alors
  fermées. En cas d'oubli, il n'existe pas de réinitialisation par courriel : l'administrateur vous remet
  un nouveau mot de passe provisoire.
- **Double authentification (facultative).** « Activer », scannez le code avec votre application
  d'authentification, saisissez le « Code à 6 chiffres », puis « Confirmer l'activation ». Chaque connexion
  demande ensuite ce code. À la confirmation, vos sessions ouvertes sur d'autres appareils sont fermées et
  « Rester connecté » cesse de valoir partout : seul le navigateur qui vient de confirmer reste connecté.
- **Codes de secours.** Ils s'affichent une seule fois, à l'activation : conservez-les en lieu sûr. Chacun
  permet une connexion si vous perdez votre appareil. « Générer de nouveaux codes de secours » les
  remplace. Sans appareil ni code, l'administrateur peut retirer la double authentification.
- **Ce que l'administrateur peut faire.** Créer un utilisateur, réinitialiser un mot de passe, retirer la
  double authentification, modifier un foyer ou un rôle, désactiver ou réactiver un compte. Un compte
  désactivé perd ses sessions et son « Rester connecté » ; réactivé, il demande une nouvelle connexion.
- **Ce qu'il ne peut pas faire.** Lire vos comptes, vos opérations, vos soldes ou vos totaux : son rôle ne
  lui ouvre aucune donnée financière. Limite à connaître : après avoir réinitialisé votre mot de passe, il
  pourrait se connecter à votre place. Vous le découvrez, car votre mot de passe ne fonctionne plus et
  l'action est signée dans votre journal.
- **Journal des actions qui vous concernent.** Chaque action de l'administration sur votre compte est
  consignée avec son auteur. Elle s'affiche en tête de l'accueil (« Actions récentes vous
  concernant ») pendant trente jours après son premier affichage, puis reste dans « Sécurité », bloc
  « Actions de l'administration sur votre compte ». Vous seul la lisez ; le journal ne peut être ni modifié
  ni effacé depuis l'application. L'arrivée d'un nouveau membre dans votre foyer y figure aussi.

## 2. Gestion des comptes

Menu « Gestion des comptes ». Un compte représente un compte bancaire réel : il porte ses opérations et son solde.

- **Création.** Bouton « Nouveau compte », qui ouvre le formulaire : « Nom », « Type » (« Compte courant » ou « Épargne »), « Solde
  initial (facultatif) » et sa date « à la fin du », puis « Créer le compte ».
- **Compte privé.** Lui, ses opérations, son solde et tous les totaux qui le contiennent sont invisibles aux
  autres personnes, membres de votre foyer et administrateur compris.
- **Compte joint.** Cochez « Compte joint, visible et utilisable par les membres de mon foyer » à la
  création. Tous les membres du foyer le voient et peuvent y saisir, importer et corriger. Seul le titulaire
  peut le modifier, l'archiver ou le confier à un autre membre (« Transmettre », d'effet immédiat, dans « Autres actions »).
- **Ce choix est définitif** : un compte privé ne devient pas joint, ni l'inverse.
- **Solde initial et sa date.** C'est le solde relevé sur votre banque à la fin d'un jour donné, aujourd'hui
  au plus tard. Seules les opérations datées après ce jour s'y ajoutent ; celles du jour même ou d'avant
  restent dans le registre et dans les revenus et dépenses, sans entrer dans le solde. Sans solde initial,
  le solde est affiché « inconnu », jamais zéro : complétez-le par « Modifier ».
  Seules les opérations ont un historique : un changement de nom ou de solde initial d'un compte n'est
  pas conservé.
- **Comptes « disponibles ».** Leurs soldes forment les liquidités disponibles de l'accueil
  (section 8). À la création, un compte courant en fait partie, un compte d'épargne non. Pour changer :
  « Modifier », case « Compter son solde dans les liquidités disponibles ».
- **Archivage.** « Archiver » (pour un compte joint, dans « Autres actions ») : le compte quitte les listes de l'accueil et ne reçoit plus d'opération
  nouvelle. Il garde ses opérations, corrigeables, son solde et sa place dans tous les totaux. Pour le
  rétablir : « Comptes archivés », puis « Remettre en service ». Un compte ne se supprime pas.

## 3. Saisie et correction des opérations

Menu « Opérations » : c'est le registre, la liste de toutes les opérations des comptes que vous voyez.

- **Onglets.** « Toutes », « À catégoriser », « Virements à confirmer », « Charges fixes », « Datées dans
  le futur » : chacun ouvre la même liste, déjà filtrée, la file des opérations à catégoriser (§5) ou la
  page des virements. « À catégoriser » et « Virements à confirmer » portent le nombre de ce qui attend une
  décision de votre part.
- **Saisie rapide.** Sur ordinateur, bouton « Saisir », en haut de la page ; sur tablette et téléphone, le
  « + » de la barre du bas, qui garde les filtres en cours quand vous êtes dans le registre (si votre
  navigateur transmet la page d'origine, ce qu'il fait par défaut) : il ouvre le bloc « Nouvelle opération » — « Type »
  (« Dépense », « Revenu » ou « Virement »), « Date », « Compte », « Montant », « Libellé », « Catégorie
  (facultative) », puis « Ajouter ». Le montant se saisit sans signe : le sens vient du type. Le bloc reste
  ouvert, avec le type, la date et le compte, pour l'opération suivante ; « Fermer » le replie. Sans
  catégorie, l'opération est classée automatiquement d'après son libellé, quand c'est possible : le message
  d'enregistrement nomme alors la catégorie donnée et d'où elle vient (« auto, d'après vos choix » ou « auto,
  dictionnaire »), et, si elle est de l'autre genre — une somme reçue classée en dépense, par exemple —, ce
  que l'opération est réellement (« Remboursement »). Une
  catégorie choisie ici est un choix fait à la main (§5) : le bloc dit, avant « Ajouter », ce qu'il fera aux
  autres opérations de même libellé — combien « prendront cette catégorie », combien « seront classées
  autrement ou redeviendront non catégorisées » quand vous aviez déjà choisi à la main une autre catégorie
  pour ce libellé (deux choix différents n'enseignent plus rien), et combien « garderont leur catégorie »,
  seule la provenance de leur classement changeant. Rien n'est enregistré qui n'ait été annoncé : si
  l'annonce n'a pas eu le temps de s'afficher, ou si ces opérations ont changé entre-temps — même quand plus
  aucune n'est concernée —, « Ajouter » n'enregistre rien, l'annonce est mise à jour et il faut valider de
  nouveau. Il en va de même si quelqu'un d'autre modifie au même instant ces opérations : rien n'est
  enregistré, et le bloc demande de valider de nouveau. Une catégorie de l'autre genre est permise, et le
  bloc avertit alors, avant « Ajouter », de la façon dont l'opération comptera : de l'argent reçu sous une
  catégorie de dépenses est un « Remboursement », qui diminue les dépenses de cette catégorie ; de l'argent
  dépensé sous une catégorie de revenus diminue les revenus de cette catégorie. Si cet avertissement n'a pas
  été affiché pour la saisie telle qu'elle est validée, « Ajouter » l'affiche et attend une seconde
  validation. Une opération de montant nul ne compte dans aucun total : elle n'est annoncée ni comme un
  remboursement ni comme un revenu diminué.
- **Retrouver.** Le champ de recherche trouve une opération par un mot de son libellé ou par son montant
  exact, avec ou sans signe, avec ou sans « € » (« 45,90 »). Les flèches autour du mois font défiler les
  mois un à un.
  « Filtres » ouvre les autres critères — compte, type, catégorie, dates, montants, charges fixes,
  répartition — et le tri ; chaque filtre en vigueur est une pastille, que sa croix retire, et « Tout
  effacer » les retire tous. Une borne de montant illisible ne filtre rien : sa pastille le dit (« illisible,
  ignoré »). Le nombre d'opérations trouvées est écrit en tête de liste.
- **Lire une ligne.** La date, le libellé, la catégorie, le compte et le montant ; une pastille dit ce que
  le signe ne dit pas — « Remboursement », « Revenu », « Charge fixe », « Exceptionnelle », « non
  répartie ». Une ligne sans catégorie possible dit ce qu'elle est : « Virement interne », « Entrée de
  fonds », « Sortie de fonds », « Ajustement ». Sur téléphone, la ligne tient sur deux lignes : le libellé
  et le montant, puis la date, la catégorie et le compte.
- **Détail d'une ligne.** Le bouton « … » ouvre sous la ligne son libellé en entier, sa nature, sa
  catégorie et qui l'a choisie, sa répartition entre les membres du foyer, son origine — le relevé importé
  qui l'a créée (même annulé depuis, si l'opération lui a survécu), ceux qui l'ont retrouvée, et le libellé
  donné par la banque, ou la saisie dans l'application — et ses actions : « Modifier », « Charge fixe »,
  « Suivre », « Exceptionnelle », « Corriger la répartition », « Supprimer ».
- **Plusieurs lignes à la fois.** Cochez-les (sur téléphone, le bouton « Sélectionner des opérations »
  montre les cases) : une barre propose de les catégoriser, et « Autres actions » de les marquer ou de les
  exporter.
- **Correction.** « Modifier », dans le détail de la ligne : type, date, compte, montant, libellé, puis « Enregistrer ».
  Une opération ne se déplace qu'entre deux comptes vus par les mêmes personnes (deux de vos comptes
  privés, ou deux comptes joints) ; sinon, supprimez-la ici et saisissez-la là. Sur une ligne d'un virement
  confirmé, seuls la date et le libellé se modifient.
- **Suppression et restauration.** « Supprimer » retire l'opération des soldes et des totaux sans
  l'effacer. Pour la reprendre : filtre « Type », choix « Opérations supprimées », puis « Restaurer » ; une
  opération supprimée y est écrite avec son libellé en entier.
- **Historique.** Sous le formulaire de modification, le tableau « Historique » liste chaque création,
  modification, suppression et restauration, avec sa date et son auteur.
- **Dates futures.** Une date postérieure à aujourd'hui est refusée : SimpleBudget suit les opérations
  réelles, pas les prévisions. Une opération déjà datée dans le futur est conservée et signalée « datée
  dans le futur · non comptée avant le … » : elle n'entre dans aucun solde ni total avant son jour.

## 4. Import de relevés CSV et OFX

Menu « Importer ». Un import ajoute au registre, en quatre étapes, les opérations d'un relevé bancaire.

> **Formats bancaires non validés.** Les formats des banques réelles n'ont pas encore été validés par des
> essais réels : les essais ont porté sur des fichiers synthétiques, et aucune banque n'est déclarée
> compatible. Vérifiez les nombres et les lignes avant de confirmer ; dans le doute, « Abandonner » n'écrit rien.

Une frise en haut de la page nomme les quatre étapes — « Fichier », « Colonnes et réglages », « Vérification »,
« Rapport » — et dit laquelle est en cours et lesquelles sont faites ; pour un OFX, l'étape 2 est dite sans objet.

1. **Fichier.** Choisissez le « Compte » et les « Fichiers du relevé », puis « Continuer » : 5 Mo au plus
   par fichier, dix fichiers au plus. Un fichier ne doit contenir que les opérations du compte choisi.
2. **Colonnes et réglages** (CSV seulement ; un OFX passe à l'étape 3). Indiquez le séparateur, l'encodage,
   les colonnes et les montants. Les valeurs proposées viennent du fichier, ou de votre dernier import (voir
   la lecture directe, ci-dessous) : contrôlez-les sur le tableau « Début du fichier, lu ainsi », puis « Prévisualiser ».
3. **Vérification.** Rien n'est encore écrit dans le registre : les nombres affichés disent ce que fera la
   confirmation. Chaque ligne est comparée au registre et peut être décidée une à une. Un avertissement annonce
   les lignes qui ne peuvent pas être importées. « Confirmer l'import » écrit tout, ou rien.
4. **Rapport.** Ce qui a été créé, rapproché d'une opération existante, reconnu comme doublon certain,
   ignoré par choix ou laissé de côté comme invalide ; à relire dans « Historique », « Détail ».

- **Lecture directe, avec les réglages de votre dernier import.** Quand vous avez déjà confirmé, vous, un import
  CSV sur ce compte, ses réglages sont repris et le fichier est lu avec eux dès l'envoi : vous arrivez à
  l'étape 3. L'écran dit d'où viennent les réglages (« Fichier lu avec les réglages de votre import confirmé le
  … ») ; « Modifier la lecture du fichier » ramène à l'étape 2. Sont repris seulement les réglages de votre
  dernier import **confirmé** sur ce compte : pas ceux d'un autre membre du foyer, même sur un compte joint, ni
  d'un autre compte, d'un brouillon ou d'un import que vous avez annulé depuis. Si deux imports confirmés dans la
  même seconde ont des réglages différents, aucun n'est repris. La lecture directe ne se fait pas quand le
  fichier contredit ces réglages — montants qui semblent écrits avec un autre séparateur décimal ou de milliers,
  colonne renommée ou absente : l'étape 2 s'affiche alors avec les réglages repris (« Réglages repris de votre
  import confirmé le … Vérifiez-les : tous restent modifiables. »), et un message nomme le séparateur que
  montre le fichier, sans rien modifier à votre place. Elle ne détecte pas un autre format de date (jour et mois
  permutés), une autre convention de signe, ni des colonnes permutées dans un fichier sans en-tête : lisez les
  totaux et les nombres de la vérification. Un profil enregistré n'est jamais réécrit sans votre demande.
- **Ce que montre la vérification.** En tête, des tuiles chiffrées : « À créer » (avec les entrées et les
  sorties), « Déjà dans le registre, à rapprocher », « Doublons certains », « À ignorer » (dont les lignes
  « supprimées précédemment », sinon « par choix »), « Invalides » et « À trancher », qui mène à la section
  « Lignes à trancher (N) » : les lignes ambiguës y sont réunies, et chacune demande votre décision. Suivent la
  ligne de totaux (lignes lues, période, entrées et sorties du fichier, hors lignes invalides). Le tableau
  « Comparaison avec le registre, ligne par ligne » et la liste « Lignes du relevé » sont repliés : « Afficher
  les N ligne(s) » ouvre la liste, et « Voir ces lignes » (lignes invalides) l'ouvre aussi.
- **Catégories prévues.** À titre d'information, chaque opération à créer montre la catégorie qu'elle recevra
  d'après les règles actuelles (colonne « Catégorie prévue ») : « d'après vos choix » (une règle apprise de vos
  catégorisations), « d'après le dictionnaire », ou « à catégoriser ». Une ligne rapprochée n'est pas modifiée :
  aucune catégorie ne lui est proposée. Vous ne choisissez rien pendant l'import et rien n'est appris avant la
  confirmation ; les choix appris sur un compte privé ne sont jamais proposés pour un compte joint.
- **Catégorie périmée.** Si une règle a changé entre l'affichage de la vérification et la confirmation (règle
  apprise entre-temps, catégorie archivée ou remplacée), l'import est confirmé quand même, et le message dit
  que certaines opérations ont reçu une autre catégorie que celle qui était prévue ; la liste des lignes du
  relevé s'ouvre et montre la catégorie reçue par chacune.
- **Imports à terminer.** Un import commencé et non confirmé reste en tête de la page « Importer », dans
  « Imports à terminer » (le compteur de l'accueil y mène), pour vous seul : date de réception, compte, fichier,
  où il en est (« Colonnes à indiquer » ou « Prévisualisation à confirmer », avec les décisions conservées) et
  date d'effacement. « Reprendre » le rouvre à son étape ; « Abandonner » efface son fichier. Rien n'est jamais
  confirmé automatiquement. Il est conservé sept jours après sa réception, puis effacé.

- **Profil de colonnes.** À l'étape 2, vous désignez les colonnes « Date de l'opération », « Libellé » et,
  au besoin, « Référence bancaire », le « Format des dates », puis les montants : « Une colonne, avec un
  signe » ou « Deux colonnes : débit et crédit ». Cochez « Enregistrer ces réglages comme profil, pour les
  prochains relevés de cette banque » et nommez-le : il sera proposé dans « Profil enregistré » au relevé
  suivant. Un profil du même nom est remplacé ; il vous est personnel.
- **Doublons.** La colonne « Comparaison avec le registre » classe chaque ligne, et « Décision » propose
  un choix que vous pouvez changer :
  - « Nouvelle » : elle sera créée, sauf si vous choisissez « Ignorer » ;
  - « Déjà présente (probable) » : une opération du registre lui correspond, et rien n'est créé. Choisissez
    « C'est une autre opération : créer » si ce sont bien deux opérations ;
  - « À trancher » : plusieurs opérations peuvent correspondre. L'import ne se confirme pas sans vous ;
  - « Supprimée précédemment » : une opération supprimée lui correspond ; par défaut, « Ne pas recréer » ;
  - « Doublon certain » : même identifiant d'opération, même jour et même montant qu'une ligne déjà
    importée. Elle est écartée sans choix possible ;
  - « Ligne invalide » : sa date ou son montant ne se lit pas comme déclaré, ou elle est datée après
    aujourd'hui. Elle n'est jamais importée : saisissez-la à la main après vérification.
- **Annuler un import.** « Historique », « Détail », « Annuler cet import… » : l'écran annonce les
  conséquences avant « Confirmer l'annulation ». Seules les opérations créées par cet import vont dans les
  opérations supprimées, d'où chacune se restaure. Sont conservées celles qui existaient avant, celles
  corrigées à la main depuis, celles d'un virement confirmé et celles qu'un autre import a retrouvées.
- **Pièges.** Un doublon n'est « certain » qu'avec un OFX, ou un CSV dont vous déclarez la référence « Un
  identifiant unique par opération, jamais répété » : dans le doute, laissez « Une référence quelconque ».
  Avec deux colonnes, l'« Écriture des débits » se déclare et n'est jamais devinée. Le solde indiqué par
  un relevé est comparé au solde calculé, sans rien ajuster (section 7).
- **Séparateur de milliers.** À l'étape 2, le « Séparateur décimal » et le « Séparateur de milliers » sont
  proposés d'après tous les montants du fichier : « Espace (1 234) » si votre banque écrit « 2 790,00 »,
  « Aucun (1234) » si aucun montant n'en porte. L'espace peut être ordinaire, insécable ou fine. Vérifiez-les
  sur le tableau « Début du fichier, lu ainsi ». Quand les montants ne permettent pas de trancher — « 1.234 »
  peut valoir mille deux cent trente-quatre euros, ou un euro et des millièmes —, le champ affiche
  « Choisir… » et « Prévisualiser » attend votre choix : rien n'est supposé à votre place. Un profil
  enregistré s'applique tel que vous l'avez enregistré ; si le fichier écrit ses milliers avec un autre
  séparateur, un message le signale sous les réglages, sans rien modifier. Un fichier dont aucun montant
  n'atteint mille euros ne dit rien contre votre profil : gardez-le.
- **Lignes qui ne peuvent pas être importées.** Si une date ou un montant ne se lit pas, la vérification
  l'annonce dans un encadré : le nombre de lignes concernées, leurs motifs (« Montant illisible », « Date
  illisible », « Datée dans le futur »…), « Voir ces lignes » et, pour un CSV, « Modifier la lecture du
  fichier », qui ramène à l'étape 2 avec vos réglages. Ces lignes ne sont ni des lignes ignorées par choix,
  ni des doublons ; les totaux et la période affichés ne les comptent pas. Un motif « Montant illisible »
  sur les montants de mille euros ou plus vient presque toujours du séparateur de milliers ; « Date
  illisible » sur toutes les lignes, du format des dates. Corrigez le réglage et prévisualisez de nouveau.
- **Importer sans les lignes invalides.** Si elles ne peuvent pas être lues — une ligne abîmée, une
  opération datée après aujourd'hui, qui s'importera à partir de son jour —, cochez « J'importe ce relevé sans
  ses … ligne(s) invalide(s) » : « Confirmer l'import » n'est disponible qu'ensuite. La case n'est jamais
  cochée d'avance, et elle se décoche dès que la vérification change (une ligne décidée, le fichier relu,
  même dans une autre fenêtre). Les lignes valides sont alors
  importées ; les autres restent à saisir à la main après vérification, et le rapport comme l'historique
  rappellent leur nombre. Un relevé dont aucune ligne ne se lit ne se confirme pas : modifiez sa lecture, ou
  abandonnez-le.
- **Résultat d'un import.** Le rapport (« Historique », « Détail ») et l'historique comptent à part cinq
  résultats : « … créée(s), … rapprochée(s), … doublon(s) certain(s), … ignorée(s), … invalide(s) ».
  « Créée » : une nouvelle opération du registre. « Rapprochée » : la ligne est rattachée à une opération qui
  existait, laissée telle quelle. « Doublon certain » : même identifiant d'opération qu'une ligne déjà
  importée, rien n'est créé. « Ignorée » : laissée de côté par votre choix, ou supprimée précédemment et non
  recréée — y compris quand vous la rattachez vous-même, parmi plusieurs propositions, à une opération marquée
  « (supprimée : ne pas recréer) » : l'opération reste supprimée, et le détail garde le rattachement
  (« ↔ … (supprimée) »). Si cette opération est supprimée ou restaurée entre la vérification et la confirmation,
  rien n'est écrit : la vérification se met à jour et vous la confirmez de nouveau. « Invalide » : non importée, faute d'avoir pu être lue. La colonne « Résultat » du détail donne
  celui de chaque ligne.
- **Relevé sans opération.** Un fichier OFX qui ne contient aucune opération mais donne le solde du compte
  avec sa date s'importe : rien n'est écrit dans le registre, et ce solde est comparé au solde calculé
  (section 7). S'il ne donne ni opération ni solde daté, il est refusé dès l'envoi : il n'y a rien à importer.
- **Après un import.** Un solde qui ne correspond pas à celui de la banque et des montants absents du
  registre : ouvrez « Historique », « Détail » ; si des lignes y sont dites invalides, annulez l'import et
  refaites-le avec les bons réglages, ou saisissez ces lignes à la main.

## 5. Catégorisation

Menu « Catégories » pour gérer la liste ; le classement des opérations se fait dans « Opérations ».

- **Catégories et sous-catégories.** Deux niveaux, pas plus ; chaque catégorie est de « Dépenses » ou de
  « Revenus ». Une opération porte une seule catégorie, ou aucune : elle est alors « Non catégorisée ».
  Une liste de départ est fournie. L'écran « Catégories » les liste par genre, chaque catégorie suivie de
  ses sous-catégories, avec une pastille « Commune » ou « Privée ». Vous pouvez créer (« Nouvelle
  catégorie », qui déplie le formulaire), « Renommer » et « Archiver » : une catégorie archivée n'est plus
  proposée, et les opérations qui la portent la gardent ; « Montrer aussi les catégories archivées » les
  montre, avec « Remettre en service ». Une catégorie ne se supprime pas.
- **Privées et communes.** Une catégorie « Commune au foyer » est vue et modifiable par tous les membres :
  c'est la seule utilisable sur un compte joint. Une catégorie « Privée » n'est vue que de vous et ne sert
  que sur vos comptes privés.
- **Choix à la main, depuis une ligne.** Cliquez (ou touchez) la catégorie de la ligne — ou « À
  catégoriser » : un champ de recherche s'ouvre. Tapez quelques lettres : la première catégorie trouvée est
  proposée par un bouton « Classer en « … » », avec ce que ce choix fera aux autres opérations de même
  libellé ; cliquez-le, ou appuyez sur « Entrée ». Les autres catégories trouvées suivent ; sans rien taper,
  « Entrée » ouvre toute la liste, catégories et sous-catégories. Le détail d'une ligne (bouton « … ») porte
  la même recherche. Seules les catégories utilisables sur le compte de la ligne sont proposées.
- **Plusieurs lignes.** Cochez-les, choisissez la catégorie dans la barre de sélection, puis
  « Catégoriser » : chaque opération cochée devient un choix fait à la main. Une catégorie choisie à la
  saisie d'une opération est aussi un choix fait à la main. Un choix fait à la main n'est jamais remplacé
  automatiquement.
- **File « À catégoriser ».** L'onglet « À catégoriser » regroupe vos opérations sans catégorie par libellé
  et par sens — les sorties et les entrées d'argent d'un même libellé forment deux groupes —, du groupe le
  plus nombreux au plus rare. Chaque groupe donne son nombre d'opérations, leur montant total, leurs dates et
  leurs comptes ; « voir » les liste. Choisissez la catégorie du groupe, puis « Classer les N opérations » :
  chacune devient un choix fait à la main. Une catégorie privée ne va qu'aux opérations de vos comptes
  privés : celles d'un compte joint sont laissées, et le message le dit. Une catégorie n'est proposée
  d'avance que dans un cas — vous l'avez déjà choisie pour ce libellé sur l'un de vos comptes privés — ;
  elle n'est proposée qu'à vous, et rien n'est classé tant que vous ne validez pas. « Voir ces opérations
  une à une » rouvre la liste du registre.
  L'ⓘ du titre « Par libellé (du plus fréquent au plus rare) » rappelle ce que fait un choix ; ce que fera
  le vôtre est écrit sous le groupe, avant la validation.
- **Annonce et résultat.** Avant d'enregistrer, l'écran dit ce que votre choix fera aux autres opérations
  de même libellé, en trois cas jamais additionnés : celles qui « prendront cette catégorie », celles qui
  « seront classées autrement ou redeviendront non catégorisées » (deux choix différents faits à la main
  pour un même libellé n'enseignent plus rien) et celles qui « garderont leur catégorie », seule la
  provenance de leur classement changeant. Rien n'est enregistré qui n'ait été annoncé : si ces opérations
  ont changé entre-temps, rien n'est écrit, l'annonce est mise à jour et il faut valider de nouveau. Il en
  va de même si quelqu'un d'autre modifie au même instant ces opérations ou leur compte : rien n'est écrit,
  et l'écran vous demande de valider de nouveau ; dans la file, un groupe qu'une autre personne vient de
  classer n'est pas classé une seconde fois. Après l'enregistrement, le message donne les mêmes trois
  nombres, et « Voir les N opération(s) modifiée(s) » liste les opérations que ce choix a changées.
- **Catégorie de l'autre genre.** Vous pouvez classer une somme reçue sous une catégorie de dépenses, ou une
  somme payée sous une catégorie de revenus — depuis une ligne, pour des lignes cochées ou pour un groupe de
  la file. Avant d'enregistrer, un avertissement placé sous la catégorie choisie dit combien d'opérations
  sont concernées et ce qu'elles deviennent : une entrée d'argent sous une catégorie de dépenses « compte
  comme un remboursement », qui diminue les dépenses de la catégorie et n'est pas un revenu ; une sortie
  d'argent sous une catégorie de revenus « diminue les revenus de la catégorie » et n'est pas comptée dans
  les dépenses ; une opération de montant nul « ne compte dans aucun total ». Seules les opérations
  concernées sont comptées : si vous cochez des entrées et des sorties, chaque phrase donne son propre
  nombre. Si l'avertissement n'a pas encore été affiché — vous cliquez une catégorie dans la liste entière —
  ou ne vaut plus, rien n'est enregistré : il s'affiche, et vous validez de nouveau. Le message d'après
  reprend les mêmes phrases.
- **Catégorie archivée.** Une opération garde la catégorie archivée qu'elle porte. « Classer automatiquement
  » ne la lui retire pas ; il ne la remplace que si vos choix ou le dictionnaire désignent une catégorie en
  service. Rendre aux règles (« Automatique ») des opérations qu'elles classaient déjà ne leur retire pas
  non plus leur catégorie archivée. Si vous retirez un choix fait à la main sous une catégorie archivée,
  l'écran vous prévient d'abord : ce choix retiré, cette catégorie ne pourra plus être donnée à l'opération
  tant qu'elle n'est pas remise en service (écran « Catégories ») ; l'opération prend alors ce que les
  règles désignent, ou reste « Non catégorisée ».
- **Règles automatiques.** Vous n'écrivez pas de règles. Classer une opération ou une sélection ne classe que ces opérations. Pour transmettre volontairement un choix aux autres opérations de même libellé et de même sens, cochez l’option d’apprentissage avant de valider, ou classez par groupes. Les autres choix manuels restent intacts. À défaut de choix enseignant les règles, un dictionnaire de mots-clés intégré propose une catégorie. Tout est calculé
  sur place, sans service externe. Si rien n'est sûr, l'opération reste « Non catégorisée ». Une catégorie
  automatique porte la mention « auto » ; choisir « Automatique » rend le choix aux règles.
- **« Classer automatiquement ».** Ce bouton du registre applique de nouveau le dictionnaire et vos choix
  aux opérations que personne n'a classées à la main. Aucun choix manuel n'est touché.
- **Remboursements.** Un choix fait pour une dépense n'enseigne rien aux sommes reçues de même libellé.
  C'est vous qui classez, une première fois, une somme reçue dans une catégorie de dépense : elle prend la
  nature « Remboursement », diminue les dépenses de cette catégorie et n'est pas un revenu.
- **Piège.** Un choix fait sur un compte privé n'enseigne rien aux comptes joints ni aux autres personnes.

## 6. Virements entre comptes

Un virement n'est ni un revenu ni une dépense : il relie une sortie d'un compte à une entrée sur un autre.

- **Saisir un virement.** Dans « Opérations », type « Virement », avec « Depuis le compte » et « Vers le
  compte ». Les deux lignes sont créées ensemble.
- **Relier deux opérations déjà présentes.** « Modifier » l'une d'elles, lien « La rattacher à un
  virement ». L'onglet « Virements à confirmer » liste « Son autre moitié est peut-être » : choisissez « C'est le même
  virement ». Si l'autre compte n'est pas dans SimpleBudget : « L'autre compte n'est pas suivi ici ».
- **Confirmer une proposition.** Après un import, deux opérations de montants opposés, à cinq jours près,
  sur le compte importé et un de vos comptes privés sont proposées dans « Virements supposés ». Répondez « C'est un
  virement » ou « Ce n'est pas un virement ». Tant que vous n'avez pas confirmé, elles comptent comme une
  dépense et un revenu ordinaires.
- **Ce que cela change dans les totaux.** Confirmé, le virement ne compte plus ni en revenus ni en
  dépenses. Si ses deux comptes sont dans le périmètre regardé, c'est un « Virement interne », compté nulle
  part. Si l'autre compte est hors du périmètre, non suivi ou invisible pour vous, c'est une « Entrée de
  fonds » ou une « Sortie de fonds », présentée à part et comptée dans le solde des flux.
- **Exemple.** Alice vire 800 € de son compte privé vers le compte joint. Pour Alice, qui voit les deux
  comptes, le virement est interne. Pour Bob, qui ne voit que le compte joint, c'est une entrée de fonds.
- **Corriger.** Seul l'auteur d'un virement peut le modifier (« Modifier le virement »), le défaire
  (« Dissocier les deux lignes ») ou le supprimer (« Supprimer le virement », les deux lignes ensemble).
- **Piège.** Un virement importé et jamais confirmé gonfle à la fois vos revenus et vos dépenses.

## 7. Rapprochement bancaire

Le rapprochement vérifie que le solde calculé par SimpleBudget est bien celui de votre banque.

1. Menu « Gestion des comptes », action « Rapprocher » sur la ligne du compte.
2. Saisissez la « Date » et le « Solde constaté à la banque », puis « Comparer ».
3. Lisez le « Solde calculé » à la fin de ce jour et l'« Écart (constaté − calculé) ». Rien n'est écrit.

- **Sans écart**, le compte est rapproché à cette date.
- **Avec un écart**, cherchez d'abord l'opération manquante, en trop ou mal saisie. S'il reste inexpliqué,
  saisissez un « Motif de l'ajustement », puis « Enregistrer un ajustement de … ».
- **L'ajustement** est une ligne à part, ni revenu ni dépense, datée du jour comparé. L'accueil la
  compte à part, sous le solde des flux. Elle ne se modifie pas : supprimez-la et refaites le rapprochement.
- **Pièges.** La comparaison n'est possible qu'après la date du solde initial, jamais pour un jour à
  venir. Un ajustement masque une erreur sans la corriger : gardez-le pour les écarts vraiment inexpliqués.

## 8. Accueil et ses indicateurs

L'accueil est la première page après la connexion. En tête, le mois affiché (« Décembre 2026 ») figure entre
deux flèches, « Mois précédent » et « Mois suivant » ; il n'y a pas de flèche au-delà du mois en cours, ni
pour une année ou une période personnalisée. « Période et comptes », replié, s'ouvre d'un clic : choisissez la
« Période » (mois en cours, mois précédent, année en cours, année précédente, période personnalisée) et cochez
les « Comptes » à prendre en compte ; aucun coché, tous vos comptes le sont. L'avis « Période incomplète. »
reste au-dessus des chiffres (section 16).

Cinq indicateurs se suivent, sur une rangée sur ordinateur, par deux puis trois sur tablette, par deux, deux
puis un sur téléphone. Le bouton ⓘ à côté de chaque nom ouvre sa définition :

- **Revenus encaissés**, puis **Dépenses effectuées** (remboursements déduits).
- **Solde des flux** = revenus − dépenses + entrées de fonds − sorties de fonds. Il mesure ce qui est entré
  moins ce qui est sorti sur la période. Les virements internes et les ajustements n'y entrent pas. Ce
  n'est ni un solde de compte, ni un reste à dépenser. Dessous figurent les « Entrées de fonds », les
  « Sorties de fonds » et les « Ajustements, comptés à part ».
- **Reste à vivre après charges fixes** = revenus encaissés − charges fixes payées dans la période. Seules
  comptent les charges confirmées ou marquées (section 10) : s'il en manque, ce reste est surestimé. Chacune
  compte le mois où elle est payée : un paiement annuel n'est pas réparti sur douze mois. Il
  ignore les autres dépenses et les soldes, et ne prévoit rien. Dessous : le nombre de charges fixes payées
  et leur total, puis les récurrences détectées qui attendent votre décision. Sans charge fixe, la tuile
  affiche « incomplet ».
- **Liquidités disponibles** au JJ/MM/AAAA = somme des soldes des comptes retenus comme disponibles (section
  2), au dernier jour de la période, ou aujourd'hui si elle n'est pas finie. C'est un état à une date : il
  dépend de tout l'historique, pas de la seule période. L'épargne mise à part n'y figure pas. Un solde
  inconnu n'est pas compté pour zéro : le total est alors « partiel ».

Le solde des flux, les liquidités et le reste à vivre répondent à trois questions : ils restent séparés.

**Écarts.** Pour un mois terminé seulement, sous les revenus et sous les dépenses (remboursements déduits),
une ligne compare le mois au mois précédent, une autre au même mois un an plus tôt : l'écart en euros (le mois
affiché moins l'autre, avec son signe), puis la variation en pourcentage entre parenthèses, « par rapport à » ce
mois-là et son montant, suivi de « — période incomplète » quand les données de ce mois de référence le sont.
Par exemple : « +760,50 € (+1521,0 %) par rapport à févr. 2025 (50,00 €) ». Ce sont les chiffres des analyses
(section 9). Quand l'autre mois vaut 0, seul l'écart en euros est donné : aucun pourcentage n'est inventé.
Pendant le mois en cours, ou pour une année ou une période personnalisée, aucun écart n'est donné : une phrase
le dit et renvoie à « comparer dans les analyses ».

**À traiter.** Six nombres, chacun un lien vers sa page : opérations à catégoriser, alertes ouvertes,
virements supposés, imports à terminer, dépenses récurrentes proposées, remboursements de santé à associer.
Chacun compte ce que sa page liste : tous les comptes que vous voyez, quels que soient les comptes cochés.
Les comptes cochés ne valent que pour les montants de l'accueil — indicateurs, écarts, graphique, catégories,
suivis, sauf le patrimoine net et la quote-part du foyer, qui le disent — et pour le nombre de récurrences proposées affiché sous le reste à vivre ; l'écran le rappelle dès que
des comptes sont cochés. La cloche des alertes compte, elle aussi, sur tous les comptes que vous voyez.

**Exemple (inventé).** En mars, Alice a un compte courant et un livret non retenu comme disponible.

| Mars | Compte courant | Livret |
|---|---|---|
| Solde au 28 février | 1 000 € | 5 000 € |
| Salaire EXEMPLE | + 2 000 € | |
| Loyer EXEMPLE (charge fixe) | − 700 € | |
| Électricité EXEMPLE (charge fixe) | − 100 € | |
| Courses et autres dépenses | − 600 € | |
| Virement confirmé vers le livret | − 300 € | + 300 € |
| Solde au 31 mars | 1 300 € | 5 300 € |

Revenus encaissés : 2 000 €. Dépenses effectuées : 1 400 €. Sur les deux comptes, en mars :

- solde des flux : 2 000 − 1 400 = **600 €** ; le virement, interne, n'est compté nulle part ;
- liquidités disponibles au 31 mars : **1 300 €**, le solde du compte courant ;
- reste à vivre après charges fixes : 2 000 − 800 = **1 200 €**.

**En quoi ils diffèrent.** Le premier est un mouvement sur une période, le deuxième un état à une date, le
troisième une soustraction partielle. Si Alice ne coche que le compte courant, le virement devient une
sortie de fonds : le solde des flux tombe à 300 €, et les deux autres ne bougent pas.

**Pourquoi ils ne s'additionnent pas.** Le salaire de mars est dans les trois : les additionner le
compterait trois fois. 600 + 1 300 + 1 200 = 3 100 € ne correspond à rien.

**Dépenses sur douze mois.** Les douze mois qui finissent par le mois affiché (le dernier mois de la
période) sont en foncé, à côté des mêmes mois un an plus tôt, en clair. Un mois non terminé, ou antérieur aux
premières données d'un compte, est « partiel » : son contour est en pointillés. Un mois sans aucune donnée n'a
pas de barre, et le tableau dit « aucune donnée » : ce n'est pas zéro dépense. Chaque barre mène aux dépenses
du mois ; « Voir les chiffres » ouvre le tableau des deux séries, avec un lien par montant.

Le reste de la page est donné à part : « Où va l'argent » (les catégories), « Soldes de mes comptes » (le solde
d'aujourd'hui) puis « Suivis » : abonnements payés, dépenses exceptionnelles, reste à charge santé, capital
restant dû, patrimoine net et, pour un membre d'un foyer, « Ma quote-part des dépenses communes ». Piège :
l'encadré « Période incomplète. » signale des données manquantes (section 16).

## 9. Analyses

Menu « Analyses ». La page compare deux périodes, catégorie par catégorie, et montre douze mois d'évolution.

- **Choisir la période.** En haut de la page, la période étudiée (un mois ou une année) est encadrée de deux
  flèches : « Mois précédent » et « Mois suivant » (« Année précédente » et « Année suivante » par année).
  La flèche suivante s'arrête à la période en cours, et on ne remonte pas avant 1900. Les boutons « Mois » et
  « Année », à côté de la période, changent d'unité et reviennent à la période en cours. Chaque lien ne change qu'une chose.
- **Choisir la référence.** Sous la période, un cadre regroupe les réglages de la comparaison. Le groupe
  « Comparer {période} à » propose des boutons ; le choix en cours est encadré et en gras : la période précédente
  (« Novembre 2026 » pour décembre 2026) et, pour un mois, le même mois l'an passé ; si vous en avez choisi une
  autre, elle s'ajoute. Le titre dit toujours ce qui est comparé à quoi, par exemple « Décembre 2026 comparé à
  novembre 2026 ». Les flèches gardent « le même mois l'an passé » en passant d'un mois à l'autre ; elles ne
  gardent pas une autre référence que vous auriez choisie.
- **Autres périodes et comptes.** Le volet replié « Autres périodes et comptes » garde les listes « Mois
  étudié » (ou « Année étudiée ») et « Comparé à », pour atteindre n'importe quelle période, et les cases
  « Comptes ». Il s'ouvre de lui-même quand des comptes sont cochés ou qu'une référence choisie à la main est
  affichée.
- **Période en cours.** Quand la période étudiée n'est pas finie, le même cadre ajoute le groupe « Période en cours »,
  à deux boutons : « Périodes entières » (choix de départ) et « À date égale, jusqu'au jj/mm ». À date égale, seuls
  les jours terminés, jusqu'à hier, sont comptés, face aux mêmes jours de l'autre période ; les dates
  comparées sont toujours écrites (« Du … au … comparé à … »).
- **Périmètre de comptes.** Les cases « Comptes » limitent l'analyse aux comptes cochés ; aucun coché, tous
  vos comptes comptent. Une analyse ne dépasse jamais ce que vous voyez.
- **Lire le tableau.** « Totaux » donne chaque montant pour les deux périodes : d'abord la référence, puis la
  période étudiée. L'« Écart » est la période étudiée moins la référence, en euros, avec un « + » quand elle
  est plus haute ; la « Variation » est cet écart en pourcentage de la référence. Quand la référence vaut
  zéro, la variation affiche « — » : un pourcentage depuis zéro n'a pas de sens. Quand l'écart est si grand
  que l'application ne peut plus le calculer exactement en nombres entiers, la case dit « non calculable »
  et une phrase l'explique sous le tableau ; les deux montants, eux, restent exacts.
- **Trouver ce qui a changé.** « Dépenses par catégorie » et « Revenus par catégorie » sont triés par écart :
  la plus forte hausse en haut, la plus forte baisse en bas, les sous-catégories de même sous leur
  catégorie ; à écart égal, par ordre alphabétique. Un écart non calculable se range selon son signe, en
  haut pour une hausse et en bas pour une baisse. Suivent la répartition des dépenses, puis les dépenses et
  les revenus mois par mois. Chaque montant ouvre ses opérations ; la case « Écart » n'est pas un lien.
- **Mois par mois.** Un mois non terminé, ou antérieur aux premières données d'un compte, est montré en
  couleur atténuée, avec la mention « mois non terminé » ou « données incomplètes » : son montant est
  partiel. Un mois sans aucune donnée (« aucune donnée ») ou encore à venir (« à venir ») n'a ni colonne ni
  montant : ce n'est pas un montant nul, et il n'est jamais écrit 0,00 €. Seul un mois qui a des données et
  où rien n'a été dépensé est un vrai zéro. Ce sont les mêmes états que sur le graphique de l'accueil.
  Si un montant est trop grand pour être dessiné exactement, le graphique dit « Graphique indisponible » ;
  les chiffres restent dans le tableau « Voir les chiffres ».
- **Remboursements.** Les dépenses sont données remboursements déduits : un remboursement diminue les
  dépenses de sa catégorie, le mois où il est encaissé, et n'est pas un revenu.
- **Opérations non catégorisées.** Elles forment la ligne « Non catégorisé » et comptent selon leur signe :
  dépense si l'argent sort, revenu s'il entre. Les classer rend les analyses plus parlantes.
- **Pièges.** Une période non terminée, ou qui commence avant les premières données d'un compte, est
  marquée « (incomplète) » : une absence de données n'est pas une absence de dépenses. Un mois postérieur
  à votre dernier relevé importé n'est pas signalé. La variation n'est pas calculée quand la première
  période vaut zéro, ni quand l'écart est trop grand pour être calculé exactement : la case affiche « — ».

## 10. Charges fixes, abonnements et alertes

Menu « Charges et abonnements ». Une dépense récurrente revient à une fréquence identifiable. C'est vous
qui dites ce qu'elle est : une charge fixe, un abonnement (qui est aussi une charge fixe), ou une simple récurrence.

- **Détection.** L'application repère, compte par compte, les paiements d'un même libellé qui reviennent
  plusieurs fois de suite chaque semaine, mois, trimestre, semestre ou année. Elle les propose dans le bloc
  « À confirmer ». Tant que vous n'avez rien décidé, ils ne comptent nulle part.
- **Confirmation ou refus.** « Charge fixe » (ses paiements comptent dans le reste à vivre), « Abonnement » (également compté dans les charges fixes), ou « Simple récurrence ». « Refuser » écarte la proposition, qui ne reviendra plus.
- **Suivi à la main.** Pour une dépense non détectée : « Opérations », détail de la ligne (bouton « … »), « Suivre ».
- **En tête de page.** Ce qui attend une décision vient d'abord : le bloc « À confirmer », puis « Hausses de
  prix récentes » — pour chaque dépense suivie, la dernière hausse qui n'est pas ponctuelle (durable, ou
  encore à suivre : aucun paiement suivant au même montant), datant de 90 jours au plus, tant que le dernier
  paiement reste au-dessus de l'ancien prix. La carte montre ce qui est constaté ; vous répondez aux alertes
  de hausse dans « Alertes ». Elle est calculée à chaque affichage, les alertes à la dernière détection : une
  dépense que vous venez de confirmer y figure avant son alerte, et une alerte non traitée reste ouverte
  après 90 jours, quand la hausse a quitté la carte. Les onglets « Tout ce qui est suivi », « Charges fixes »,
  « Abonnements »… filtrent la liste ; pour chaque ligne, le dernier montant payé, le total payé sur
  douze mois et l'équivalent estimé sont dans des colonnes distinctes.
- **Ensuite.** « Paiements » montre les paiements et les variations de montant ; « Corriger » change le
  nom, la fréquence ou la nature ; « Arrêter le suivi » conserve l'historique. L'état « incertain »
  signale qu'aucun paiement n'est venu depuis plus longtemps qu'attendu : rien ne dit qu'elle est résiliée.
- **Marque « charge fixe ».** Une opération isolée se marque dans « Opérations » : « Charge fixe », dans le
  détail de la ligne, ou « Marquer charges fixes », dans « Autres actions », pour les lignes cochées. Ce que vous dites d'une ligne l'emporte sur la
  récurrence qui la porte. Aucune dépense n'est une charge fixe d'office, ni par sa catégorie, ni parce
  qu'elle se répète.
- **Dépense exceptionnelle.** « Exceptionnelle », ou « Marquer exceptionnelles » pour les lignes cochées.
  Elle reste comptée dans vos dépenses ; elle est seulement montrée à part, dans la tuile « Dépenses
  exceptionnelles » et la ligne « dont dépenses exceptionnelles » des analyses.
- **Alertes.** La cloche, en haut de l'écran : nouvelle récurrence, abonnement potentiel, hausse de tarif potentielle,
  dépense inhabituelle, hausse inhabituelle d'une catégorie. La page « Alertes » montre d'abord celles à
  traiter ; l'onglet « Toutes les alertes, traitées comprises » ajoute l'historique en dessous. Chacune donne ses chiffres et le lien « Voir
  les opérations concernées ». Vous répondez, par exemple « Inhabituelle, en effet », « Rien
  d'inhabituel » ; « Dépense exceptionnelle » ou « Refuser » (une proposition), avec « Vu », sont dans
  « Autres actions » ; pour une hausse de tarif ou la hausse d'une catégorie, « Vu » est sur la ligne.
- **Dépense inhabituelle.** C'est une proposition à vérifier, jamais une accusation. Un paiement est
  signalé quand il dépasse chacun des paiements précédents du même libellé (cinq au moins sur un an) et
  vaut au moins le double de leur médiane. Inhabituel ne veut pas dire anormal : une alerte est une
  question, jamais le signe d'une fraude ou d'une erreur.
- **Pièges.** Les « équivalents » mensuel et annuel sont des estimations tirées du dernier montant payé :
  ni un paiement, ni une prévision. Rien n'est jamais prévu ni écrit dans le registre. Les alertes restent
  dans l'application : ni courriel, ni message. Un paiement toutes les deux semaines n'est pas détecté
  (suivez-le à la main) ; un paiement toutes les quatre semaines est lu comme mensuel, et son équivalent
  annuel compte donc douze paiements au lieu de treize.

## 11. Remboursements de santé

Menu « Santé ». La page suit ce que vos soins vous coûtent une fois les remboursements reçus.

- **Ce qui apparaît.** Une dépense figure ici dès qu'elle est classée en « Santé » ou dans une de ses
  sous-catégories. Les cotisations de mutuelle sont des primes d'assurance, pas des soins : elles ne sont
  pas suivies ici. Les explications de la page (ce qui attend d'être associé, chaque indicateur, le montant
  proposé, l'attendu) sont derrière les boutons ⓘ, en une ou deux phrases ; montants, états et alertes
  restent affichés.
- **Remboursements à associer.** Ce bloc liste, quelle que soit la période, les sommes reçues classées en
  « Santé », celles auxquelles un organisme est donné, et celles que personne n'a classées dont le libellé
  désigne l'assurance maladie ou une mutuelle, tant qu'une part n'en est associée à aucune dépense. Une
  proposition n'est jamais appliquée seule : c'est vous qui associez.
- **Associer un remboursement à une dépense.** Associer relie deux opérations déjà présentes : rien n'est
  créé, aucun montant ni aucune date ne change. Depuis le bloc « Remboursements à associer », quand une seule
  dépense convient, la colonne « Proposition » offre « Associer … à cette dépense » ; la colonne « Montant
  restant à associer » dit ce qui reste du remboursement. Depuis la dépense : « Associer un remboursement »
  (« Associer ou dissocier » quand un remboursement lui est déjà associé), liste « Remboursement à associer »,
  « Montant associé » (proposé : le plus petit de ce qui reste du remboursement et de la dépense ; pour un
  remboursement déjà associé à cette dépense, le montant saisi remplace l'ancien), puis « Associer à la dépense ». Après une association, la dépense reste ouverte et le
  message offre « Voir la dépense, et dissocier si besoin » ; si la dépense est hors de la période affichée,
  ce lien affiche son jour.
- **Dissocier un remboursement.** Dans la dépense ouverte, le bouton « Dissocier le remboursement », sur la
  ligne du remboursement, retire le lien après confirmation, à tout moment : le montant associé redevient à
  associer. Ce n'est pas une annulation : les deux opérations gardent leur montant, leur date et leur
  catégorie — un remboursement classé en Santé lors de l'association le reste. Le message mène à l'opération
  (« Changer sa catégorie dans les opérations ») si ce classement ne convient plus. La ligne dissociée reste
  visible dans la dépense (« dissocié le … »).
- **Listes raccourcies.** Les cinq premiers remboursements à associer et les dix dépenses les plus récentes
  sont affichés ; « Afficher les N autres… » donne le reste. Un remboursement dont l'association n'est plus
  sûre, une dépense dont le remboursement dépasse le montant payé (« à vérifier ») et une dépense dont un
  remboursement associé ne compte plus (« N remboursement(s) non pris en compte » : supprimé, daté dans le
  futur, entré dans un virement confirmé ou classé hors Santé) sont toujours affichés. Ouvrez alors ses
  « Associer ou dissocier » pour dissocier ou vérifier : rien n'est changé à votre place.
- **Plusieurs remboursements.** Une dépense peut en recevoir plusieurs (assurance maladie, puis mutuelle),
  et un remboursement peut couvrir plusieurs dépenses. « Organisme » précise qui a remboursé.
- **Reste à charge.** C'est le montant payé moins les remboursements associés, tels que vous les voyez ; il
  n'est jamais négatif (un excédent est signalé « à vérifier »). Exemple : 100 € payés en
  janvier, 70 € remboursés en février. Les analyses comptent chaque opération à sa date : 100 € de dépense
  de santé en janvier, 70 € de moins en février. Le suivi donne le coût net : reste à charge 30 €.
- **Suivi.** Pour chaque dépense : « Remboursement encore attendu », puis « Noter » (facultatif : ni une
  recette, ni une opération) ; « Terminer le suivi » quand plus rien n'est attendu, « Rouvrir le suivi »
  pour y revenir ; ces deux actions et « Voir l'opération » sont dans « Autres actions ». L'état est « non remboursée », « partiellement remboursée », « remboursée » ou « suivi
  terminé ».
- **Pièges.** Une somme reçue associée à une dépense est classée en Santé : elle diminue les dépenses de santé du mois
  où elle est encaissée et n'est pas un revenu. Une dépense d'un compte privé ne s'associe pas à un
  remboursement reçu sur un compte joint. Aucun taux de remboursement n'est calculé, et aucune donnée
  médicale n'est demandée.

## 12. Crédits

Menu « Crédits ». Chaque mensualité reste une seule opération bancaire, comptée une fois dans vos dépenses.
Un crédit n'ajoute aucune opération et ne change aucun total : il décrit la part de capital, d'intérêts,
d'assurance et de frais de chaque échéance.

- **Création.** « Ajouter un crédit » : nom, « Compte de prélèvement », « Capital emprunté », « Taux annuel
  fixe (%) », « Nombre d'échéances », « Périodicité », assurance, frais de dossier, « Date du prêt » et
  « Première échéance », puis « Créer le crédit et calculer son échéancier ». Pour un crédit ancien, « Suivi
  à partir du » répute payées les échéances antérieures, sans exiger leur historique bancaire.
- **Échéancier.** « Détail » ouvre le « Tableau d'amortissement ». Le calcul ne couvre que les prêts à taux
  fixe et à échéances constantes, et c'est une estimation, jamais l'échéancier de votre banque. Ne sont pas
  calculés : taux variable ou révisable, différé, prêt in fine, paliers, lissage, assurance calculée sur le
  capital restant dû, première échéance majorée d'intérêts intercalaires. Pour les
  chiffres exacts, ou pour un autre type de prêt, importez celui du prêteur (bloc « Échéancier du
  prêteur », fichier CSV) ou corrigez une échéance (« Corriger »). La colonne « Origine » dit d'où vient
  chaque échéance : « calculée (estimation) », « fournie par le prêteur » ou « corrigée à la main ».
- **À rapprocher.** En tête de page, les crédits dont une échéance passée n'a pas encore de paiement, avec
  « Voir l'échéancier ». Un échéancier de plus de 24 échéances est raccourci : il montre les échéances à
  rapprocher ou à vérifier et les six qui entourent la prochaine ; « Afficher les N échéances » donne tout.
- **Rattachement des paiements.** Une échéance n'est « payée » que rapprochée d'une opération réelle du
  compte de prélèvement. Si une seule opération du montant exact existe autour de sa date, elle est
  proposée : « Rapprocher ce paiement ». Sinon, « Choisir un paiement ». « Détacher » défait le lien.
- **Capital restant dû.** Quatre valeurs sont toujours nommées. « Théorique » : ce que l'échéancier laisse
  après la dernière échéance échue, payée ou non. « D'après les paiements » : le capital emprunté moins
  celui des échéances payées, ou réputées payées avant le suivi ; une échéance partiellement payée ne le
  diminue pas. « Dernier constat » : le montant donné par
  le prêteur à une date. « Retenu » : le dernier constat, diminué du capital des échéances payées depuis ;
  sans constat, la valeur d'après les paiements. L'accueil et le patrimoine reprennent le retenu.
- **Constat du prêteur.** Bloc « Constats du capital restant dû » : « Date du constat », « Capital restant
  dû à la fin de ce jour », puis « Ajouter le constat ». Recopiez un relevé, un tableau d'amortissement à
  jour ou une attestation : c'est le moyen le plus sûr d'obtenir un chiffre exact. Ce qui a été payé ce
  jour-là ou avant est déjà dans le montant constaté : seules les échéances dont le paiement est daté par la
  banque après lui en sont déduites, jamais une échéance réputée payée. Un constat ne crée aucune opération ;
  il se corrige et se retire.
- **Pièges.** « Recalculer l'échéancier » remplace toutes les échéances, même importées ou corrigées ; il
  est refusé tant qu'un paiement est rapproché d'une échéance à remplacer : détachez-le d'abord. Un
  crédit ne se supprime pas et ne change pas de compte : « Terminer le crédit » le sort du capital restant
  dû. Les mentions « Estimation », « Historique incomplet » et « Incohérence » sont en section 16.

## 13. Patrimoine

Menu « Patrimoine ». C'est un état à une date : le « Patrimoine brut » (ce qui est possédé), les « Dettes »
(ce qui est dû) et le « Patrimoine net » (brut moins dettes). Il est recalculé à chaque lecture et ne crée
aucune opération.

- **Périmètre et date.** « Date » choisit le jour, aujourd'hui au plus tard. Pour un membre d'un foyer,
  « Périmètre » propose « Accessible » (tout ce que vous voyez), « Privé » et « Commun » (comptes joints et
  actifs communs, identique pour chaque membre).
- **Comptes et crédits.** Ils entrent d'eux-mêmes : un compte par son solde (un découvert compte en
  dette), un crédit par son capital restant dû retenu. Ne les saisissez pas une seconde fois comme actifs.
- **Actifs valorisés à la main.** « Ajouter un actif » : « Nom », « Nature » (placement financier,
  assurance-vie, portefeuille de titres, immobilier, autre), « Appartenance » (privé ou commun au foyer,
  choix définitif) et « Suivi à partir du », puis « Suivre cet actif ». Un actif vendu ou clôturé
  s'archive (« Archiver l'actif ») : il ne se supprime pas.
- **Valorisations datées.** « Valorisations et historique » : « Date de la valorisation », « Valeur à la
  fin de ce jour », puis « Ajouter la valorisation ». À une date donnée, la valeur retenue est la dernière
  valorisation de ce jour ou d'avant. Rien n'est coté ni revalorisé automatiquement.
- **Évolution.** « Comparer avec une autre date », puis « Comparer avec le », choisit la date de référence (par défaut, la fin du mois précédent).
  Suivent le patrimoine net à la fin de chaque mois et de chaque année, puis le bloc « Épargne » :
  soldes, versements, retraits, intérêts réellement perçus et ajustements. Les tableaux de chiffres secondaires
  (chaque mois, chaque année, mouvements de l'épargne) sont repliés : leur titre les ouvre.
- **Pièges.** Une variation mêle versements, retraits, remboursements et changements de valeur saisis :
  aucune performance n'est calculée. Le passé est recalculé avec ce qui est connu aujourd'hui. Le
  périmètre accessible est ce que vous voyez, pas ce que vous détenez juridiquement.

## 14. Foyer et répartitions

Menu « Foyer ». Un foyer réunit des personnes qui partagent des comptes joints ; chacun appartient à un
foyer au plus.

- **Membres.** La page les liste. C'est l'administrateur qui crée le foyer et y place les personnes.
- **Comptes joints.** Tout membre les voit et peut y écrire (section 2). Rien de privé n'est partagé.
- **Clé de répartition.** Les dépenses des comptes joints se répartissent entre les membres selon la clé
  en vigueur à la date de chaque opération. « Définir une clé de répartition » : « Date d'effet »
  (aujourd'hui au plus tard) et la part de chaque membre, puis « Enregistrer la clé ». Les parts
  totalisent exactement 100 % ; un membre peut avoir 0 %. Tout membre peut définir une clé. Si elle change
  la répartition d'opérations existantes, l'écran en montre les conséquences avant « Confirmer et
  enregistrer la clé ». Une clé est remplacée, jamais effacée : voir « Historique des clés ».
- **Répartition corrigée d'une dépense.** Dans « Opérations », dans le détail d'une dépense d'un compte joint :
  « Corriger la répartition », puis « Enregistrer la répartition ». Elle remplace la clé pour cette
  opération seulement ; « Revenir à la clé » la retire.
- **Lecture.** « Dépenses communes sur une période » donne « Mes dépenses privées » (vous seul lisez ce
  chiffre), « Dépenses communes entières », « Ma quote-part des dépenses communes », « Total individuel
  des dépenses réparties » et « Dépenses communes non réparties », puis la part de chaque membre.
- **Ce qu'une répartition n'est pas.** Ni un virement, ni une dette. Aucune opération n'est créée, aucun
  solde ne change, et personne ne doit rien à personne du fait de ce calcul. Les indicateurs de
  l'accueil n'en tiennent aucun compte.
- **Arrivée d'un membre.** Elle passe par l'administrateur. La personne voit tout l'historique des comptes
  joints, et rien de privé des autres. Les membres en sont avertis par leur journal (section 1).
- **Départ d'un membre.** La personne transmet d'abord les comptes joints dont elle est titulaire : sinon
  le changement est refusé. Elle perd aussitôt l'accès aux comptes joints, et garde ses comptes privés.
- **Après une arrivée ou un départ**, la clé en vigueur est close. Les dépenses communes datées de ce jour
  ou après restent « non réparties » jusqu'à ce qu'un membre définisse une nouvelle clé. Les clés passées
  gardent leurs membres, la personne partie portant la mention « (ancien membre) ».
- **Pièges.** Une dépense « non répartie » n'est dans la part de personne : ce n'est pas une part de zéro.
  Seules les dépenses des comptes joints sont réparties, pas une dépense commune payée d'un compte privé.

## 15. Exports

Un export vous remet un fichier de vos données, à ouvrir dans un tableur ou un autre programme.

- **Depuis le registre.** En bas de « Opérations », bouton « Exporter » : « Exporter toutes les opérations
  filtrées », toutes pages confondues. Pour des lignes cochées : « Autres actions », dans la barre de
  sélection, « Exporter les opérations cochées ». Chaque choix existe en « CSV », pour un tableur, et en
  « JSON ». Le fichier reprend ce que la page montre, dans le même ordre.
- **Toutes vos données.** « Exports », dans le menu à votre nom, bouton « Télécharger toutes mes données financières (JSON) » :
  comptes, catégories, opérations et leur historique, virements, remboursements de santé, charges
  récurrentes, alertes, crédits, actifs et clés de répartition. Le fichier contient exactement ce que les
  pages vous montrent : ni les comptes privés d'autrui, ni la ligne d'un virement que vous ne voyez pas.
- **Le fichier CSV.** Une ligne par opération, colonnes séparées par des points-virgules. Les dates
  s'écrivent `AAAA-MM-JJ` et les montants `-1234,56`.
- **L'apostrophe devant certains libellés.** Dans le CSV, un texte qui commence par « = », « + », « - » ou
  « @ » est précédé d'une apostrophe : `'=EXEMPLE` au lieu de `=EXEMPLE`. Cela empêche un tableur de
  l'exécuter comme une formule. Ce n'est pas une erreur : votre libellé n'est pas modifié dans
  SimpleBudget, les montants ne sont jamais touchés, et le JSON contient le texte exact.
- **Refaire un total depuis un fichier.** La colonne « nature » vaut pour l'ensemble de vos comptes, comme
  au registre : un virement entre deux de vos comptes reste « Virement interne » même si vous n'exportez
  que l'un d'eux. Une opération datée après le jour de l'export y figure, alors qu'elle n'est encore
  comptée dans aucun total à l'écran : la colonne « datee_dans_le_futur » du CSV dit « oui » pour elle
  (`future_dated` dans le JSON). Écartez ces lignes, comme les lignes supprimées, pour retrouver les
  totaux de l'écran.
- **Ce qu'un export n'est pas.** Ce n'est pas une sauvegarde. Il ne contient ni les imports, ni les comptes
  d'utilisateurs, ni les données des autres personnes, ni les chiffres calculés, et il ne se réimporte
  pas. La sauvegarde et sa restauration relèvent de l'administrateur
  ([manuel administrateur](MANUEL-ADMINISTRATEUR.md)).
- **Piège.** Ces fichiers contiennent vos données bancaires en clair : conservez-les en lieu sûr.

## 16. Valeurs inconnues, partielles et estimées

SimpleBudget préfère ne pas afficher un chiffre plutôt qu'afficher un chiffre faux. Ce qui n'est pas connu
n'est jamais compté pour zéro : un solde manquant affiché 0,00 € fausserait tous les totaux sans que rien
le signale. L'écran dit donc ce qui manque, en toutes lettres.

- « inconnu » : la donnée de départ manque. Pour un compte, aucun solde initial n'est renseigné, ou la date
  regardée le précède : « Gestion des comptes », « Modifier ». Pour un actif, ajoutez une valorisation.
- « partiel » (liquidités disponibles, épargne, capital restant dû) : le total n'additionne que les
  éléments connus. Complétez les soldes inconnus.
- « incomplet » : pour le patrimoine, l'encadré « Patrimoine incomplet. » liste chaque élément sans valeur
  connue, avec sa raison. Pour le reste à vivre, aucune charge fixe payée sur la période n'est confirmée
  ni marquée : confirmez-en dans « Charges et abonnements ».
- « Non calculé » (patrimoine net) : rien n'est connu de tout un côté, ce qui est possédé ou ce qui est
  dû. La différence ne peut pas être faite ; le côté connu garde sa propre somme.
- « aucun compte », « aucun élément », « aucune dette connue », « — » : il n'y a rien à additionner, ou
  rien de connu. L'écran le dit au lieu d'afficher zéro.
- « Période incomplète. », « (incomplète) », « mois non terminé », « données incomplètes » : la période
  n'est pas finie, ou commence avant les premières données d'un compte. Importez l'historique manquant.
- « non répartie », « Non catégorisée » : aucune clé ne couvre la dépense commune (section 14) ; aucune
  catégorie n'est choisie (section 5).
- « datée dans le futur · non comptée avant le … » : l'opération existe, mais ne compte pas encore.
- « calculée (estimation) », « Estimation » (crédits) : un échéancier calculé ici, ou une échéance réputée
  payée avant le suivi, entre dans le chiffre. Importez l'échéancier du prêteur ou saisissez un constat.
- « Historique incomplet » (crédits) : des échéances échues n'ont pas de paiement rapproché ; la dette est
  peut-être surestimée. Rapprochez les paiements.
- « Incohérence » (crédits) : aucune valeur n'est retenue, et rien n'est compté pour zéro. Corrigez le
  constat, l'échéancier ou les rapprochements.
- « Équivalent mensuel », « Équivalent annuel » : une estimation tirée du dernier montant payé et de la
  fréquence ; ni un paiement, ni une prévision.
- « auto », « à vérifier » : une catégorie attribuée automatiquement, que vous pouvez corriger ; une
  proposition ou une anomalie possible, jamais une certitude.

## 17. Ce que SimpleBudget ne fait pas

- Pas de synchronisation bancaire : les opérations viennent de vos fichiers CSV ou OFX, ou de la saisie.
- Pas de budget prévisionnel, d'enveloppes ni d'opérations à venir : seules les opérations réelles comptent.
- Pas de suivi des espèces, pas d'autre devise que l'euro, pas de pièces justificatives jointes.
- Pas de ventilation d'une opération entre plusieurs catégories, pas de règles automatiques à écrire.
- Pas de dettes entre membres (« qui doit combien à qui »), ni de quotes-parts de propriété du patrimoine.
- Pas de courriels ni de notifications externes, pas de cotation automatique des placements.
