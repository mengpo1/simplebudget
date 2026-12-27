# Sécurité

## 1. Modèle de menaces compact

Biens à protéger : données financières et de santé des utilisateurs, secrets bancaires (jetons, clés
d'agrégateur), comptes utilisateurs, sauvegardes, intégrité des montants.

| Menace | Mesure prévue | Lot |
|---|---|---|
| Un membre du foyer voit un compte privé d'un autre (liste, agrégat, recherche, export, alerte, cache, tâche asynchrone, code HTTP révélateur) | Filtrage d'accès en un point unique (scope global + policies), réponses identiques pour « inexistant » et « interdit », tests négatifs pour chaque lecture | LOT-01, puis chaque lot |
| L'administrateur applicatif consulte des finances privées | Le rôle d'administration gère les utilisateurs, sans accès direct aux données financières ; les actions qui ouvrent un accès indirect sont journalisées et signalées à la personne concernée (AD-007 ; limites en §3) | LOT-01 |
| Prise de contrôle d'un compte | Hachage natif des mots de passe, limitation des tentatives, 2FA facultative, sessions sécurisées, pas d'inscription publique | LOT-01 |
| Injection, XSS, CSRF | Eloquent et requêtes préparées, échappement Blade, jeton CSRF, validation côté serveur | chaque lot |
| Fichier importé malveillant (taille, encodage, XML à entités externes, contenu piégé) | Taille limitée, analyse sans entités externes, stockage privé, aucun contenu exécuté | LOT-03 |
| Injection de formules dans un export CSV | Échappement des cellules (`league/csv`) | LOT-08 |
| Fuite de secrets bancaires | Chiffrement en base (clé applicative), jamais dans les journaux ni le dépôt, callbacks vérifiés | BANK-02 |
| Fuite par les journaux ou les rapports | Aucun montant, libellé ni identifiant bancaire réel dans les journaux partagés | chaque lot |
| Sauvegarde volée ou inutilisable | Sauvegardes protégées, clé de restauration séparée, restauration testée | LOT-08 |
| Dépendance compromise ou sous licence incompatible | Dépendances verrouillées, `composer audit` en CI, licences vérifiées en revue | LOT-01 |
| Données réelles dans les tests, les prompts ou le dépôt | Données synthétiques uniquement ; `real-data/` ignoré par Git et interdit aux agents ; détection des IBAN | LOT-00 |
| Erreur d'un agent de développement (push forcé, fusion, base de production, accès bancaire) | Protections du harnais ci-dessous | LOT-00 |

Limite assumée : l'administrateur **du serveur** (accès à la base, aux fichiers, à la clé applicative) peut
techniquement lire toutes les données. La confidentialité entre membres est garantie par l'application, pas
contre l'hébergeur. À détailler dans la documentation de déploiement (LOT-08).

## 1 bis. Mesures en place dans l'application (LOT-01 à LOT-08)

| Mesure | Mise en œuvre | Tests |
|---|---|---|
| Aucune inscription publique ; pas de réinitialisation en libre-service | Fonctions Fortify non activées : les routes n'existent pas | `SignInTest` |
| Utilisateurs créés, désactivés, réinitialisés par un administrateur | Composant `Admin\Users` ; chaque action vérifie le rôle côté serveur ; mot de passe provisoire affiché une fois, à remplacer à la première connexion | `UserAdministrationTest` |
| Aucun privilège financier **direct** pour l'administrateur | Le rôle n'apparaît dans aucune règle d'accès aux comptes. Les accès indirects sont tracés par les trois mesures suivantes ; ce qu'elles n'empêchent pas est en §3 | `AccountVisibilityTest`, `HomePageTest`, `UserAdministrationTest` |
| Journal des actions administratives sensibles (AD-007) | Table `admin_actions` : auteur, personne concernée, nature, date, précision strictement nécessaire (noms des foyers, identifiant du nouveau membre) ; aucun secret, aucun montant. Une ligne par réinitialisation de mot de passe, retrait de la double authentification, changement de foyer, de rôle, désactivation, réactivation et création d'utilisateur, écrite dans la même transaction que l'action ; rien pour une action refusée ou sans effet. Un nom de foyer ne peut pas contenir les signes « » → qui structurent une précision ; l'auteur est affiché avec son identifiant et son rôle, ce qu'aucun nom ne peut imiter pour se faire passer pour la ligne de commande. Ajout seul : un déclencheur PostgreSQL refuse toute requête de modification, de suppression ou de vidage — seule exception, noter une fois, à une date postérieure à l'action, le premier affichage d'une ligne — et l'application n'en propose aucune | `AdminJournalTest` |
| Alerte et consultation par la personne concernée | Page d'accueil : les actions la concernant, pendant 30 jours à compter de la première réponse de cette page à une session de la personne — le délai ne court donc pas tant qu'elle ne s'est pas connectée — et sans possibilité de les masquer. Page « Sécurité » : toutes ses lignes, avec l'auteur ; elle reste accessible quand un mot de passe provisoire doit être remplacé. Les membres d'un foyer sont avertis de l'arrivée d'un nouveau membre, qui verra leurs comptes joints. Seule la personne concernée lit une ligne : aucune page ne les présente à un tiers, administrateur compris | `AdminJournalTest` |
| Pas d'auto-affectation à un foyer | `Admin\Users::assignHousehold` refuse qu'un administrateur modifie son propre foyer : un autre administrateur le fait, sous son nom. À l'installation, `app:create-admin --household=…` rattache le premier administrateur depuis le serveur ; l'action est journalisée avec pour auteur la ligne de commande | `AdminJournalTest` |
| Isolation des comptes privés, agrégats compris | Filtre unique `VisibleToCurrentUser` sur comptes, transactions et virements ; rien n'est visible sans utilisateur authentifié ; un compte inaccessible répond comme un compte inexistant ; un périmètre d'analyse ne dépasse jamais ce que voit son lecteur ; dans le registre, un filtre ou une recherche visant le compte, le montant ou le libellé d'autrui ne trouve rien et ne signale rien | `AccountVisibilityTest`, `TransferTest`, `RegisterTest` |
| Identifiants aléatoires, sans valeur d'autorisation (AD-009) | UUID v4 tirés au hasard pour comptes, transactions, virements et imports (jusqu'au LOT-03 ils commençaient par l'instant de création, ce que le cadriciel fait par défaut : les identifiants créés avant restent ordonnés dans le temps). Chaque écran retrouve ses objets à travers le filtre d'accès : un identifiant mal formé, inconnu ou hors d'atteinte reçoit la même réponse « introuvable » ; les droits (titulaire pour gérer un compte, membre pour y saisir, auteur pour un virement) sont vérifiés à chaque action, y compris quand le navigateur force un état du formulaire | `TransfersPageTest`, `AccountsPageTest`, `RegisterTest` |
| Corrections tracées (AD-011) | Suppression logique et réversible ; chaque création, modification, suppression et restauration d'une ligne laisse une version avec son auteur, écrite dans la même transaction. Une ligne ne se déplace qu'entre deux comptes vus par les mêmes personnes : son historique ne révèle donc jamais un compte privé, et elle ne quitte jamais le registre d'un membre sans y laisser de trace. Les règles qui protègent une ligne (virement confirmé, ajustement, compte archivé, déplacement) sont dans le modèle, pas dans les formulaires | `RegisterTest`, `TransferTest` |
| Contrepartie privée d'un virement jamais révélée (AD-008) | L'enregistrement d'un virement n'est visible que de son auteur, seul à pouvoir le confirmer ou le défaire. Pour les autres, la ligne visible a le même classement, les mêmes réponses et les mêmes refus que l'autre ligne soit cachée, non suivie ou inconnue ; l'identifiant du virement n'est ni affiché ni sérialisé ; lier une ligne ne change pas ses dates ; aucun libellé n'est dérivé de l'autre compte ; une hypothèse de virement ne verrouille rien. Lignes d'un virement confirmé non modifiables, y compris par une copie de la ligne chargée avant le lien ; aucune ligne ne se crée déjà liée. Ce qui subsiste est en §3 | `TransferPrivacyTest`, `TransferTest` |
| Catégories cloisonnées (AD-018, R-17) | Une catégorie est commune à un foyer ou privée à une personne ; le filtre unique `VisibleToCurrentUser` s'y applique. Une ligne ne prend qu'une catégorie que voient tous ceux qui voient son compte : jamais une catégorie privée sur un compte joint. Une catégorie hors de portée répond « introuvable » ; pour qui ne la voit pas, la ligne est non catégorisée et compte selon son signe | `CategorizationTest`, `CategoryPagesTest`, `AnalysisTest` |
| Catégorisation sans fuite (AD-019, R-18) | Locale : aucun appel réseau, aucun service externe. Rien n'est stocké de ce qui est « appris » : la catégorie d'une ligne se lit dans les choix manuels des comptes que voient **tous** les lecteurs de son compte, choisis d'après le compte et jamais d'après la personne qui agit. Un choix fait sur un compte privé n'enseigne donc rien à un compte joint ni à quelqu'un d'autre, et n'y écrit rien : le recalcul qui suit un choix se limite aux comptes que ce choix enseigne, si bien qu'aucune version signée n'apparaît sur une ligne du compte joint à la suite d'un choix fait ailleurs (constat de la revue du LOT-04, corrigé). Un recalcul n'écrit que dans les lignes que voit son auteur | `CategorizationTest`, `ImportCategoriesTest` |
| Synthèses bornées à ce que voit le lecteur (INV-18) | Tableau de bord, analyses, graphiques et comparaisons lisent le registre à travers le même filtre d'accès ; le choix de comptes n'est retenu que parmi les comptes visibles — un identifiant étranger placé dans l'adresse ne coche rien et ne change aucune réponse ; un administrateur n'y voit que ses propres comptes. Les paramètres d'adresse mal formés sont lus comme une absence de choix ; les formulaires forgés (cases qui ne sont pas des identifiants, champs absents) sont refusés comme des formulaires vides ; un montant à la limite de ce qui se saisit n'empêche l'affichage d'aucune page | `AnalysisTest`, `SynthesisPagesTest` |
| Récurrences et alertes cloisonnées par compte (AD-021, R-22, R-26, R-27 ; DF-016) | Une récurrence, ses paiements, une alerte appartiennent à **un compte** et passent par le filtre unique `VisibleToCurrentUser` : les voit qui voit le compte. La détection d'un compte ne lit que les lignes de ce compte, sans égard pour la personne qui la déclenche : rien d'un compte privé n'entre dans une proposition, une alerte ou un total d'un compte joint ou d'une autre personne, et inversement ; aucune donnée n'est mise en commun entre comptes. Une récurrence ou une alerte hors de portée répond « introuvable », comme un identifiant inconnu ou mal formé ; seul qui peut écrire sur le compte décide. Totaux des charges fixes, des abonnements et des dépenses exceptionnelles : calculés sur le périmètre visible du lecteur. Tout est local : aucun courriel, aucun SMS, aucun service externe (DF-023). | `DetectorTest`, `FixedChargesTest`, `RecurringPagesTest` |
| Décisions tracées sur les récurrences, les alertes et les marques (INV-17) | Confirmer, refuser, corriger, arrêter ou reprendre une récurrence ajoute à son historique l'action, son moment et son auteur ; répondre à une alerte garde l'auteur et le moment ; marquer une ligne charge fixe ou exceptionnelle laisse une version de la ligne (R-13). Sur un compte joint, chaque membre lit qui a décidé quoi. | `RecurringPagesTest`, `FixedChargesTest` |
| Remboursements de santé cloisonnés (AD-022, R-29 ; DF-016) | Une relation entre une dépense et un remboursement n'est visible que de qui voit **les deux** lignes (filtre unique `VisibleToCurrentUser`) ; le reste à charge, les totaux, les états, les compteurs et les propositions sont calculés dans ce que voit le lecteur. Seules trois combinaisons de comptes se rapprochent — deux comptes privés du même titulaire, deux comptes joints du même foyer, une dépense commune avec un remboursement privé de la personne qui agit —, de sorte que toutes les imputations d'un remboursement sont visibles de quiconque peut agir sur lui : le contrôle du montant disponible ne révèle rien. Aucun contrôle côté dépense ne dépend d'une relation que l'acteur ne voit pas ; le refus d'une dépense privée avec un remboursement commun est le même pour tous. Aucune donnée médicale : ni diagnostic, ni pathologie, ni numéro de sécurité sociale, ni document ; aucun service externe, aucune connexion à un organisme. | `HealthPrivacyTest`, `ReimbursementTest`, `HealthPagesTest` |
| Crédits cloisonnés par compte (AD-022, R-30 à R-32, R-34) | Un crédit appartient à son compte de prélèvement : le voit qui voit le compte, avec son échéancier, ses paiements et ses décisions ; hors de portée, un crédit, une échéance ou une ligne répond « introuvable », comme un identifiant inconnu ou mal formé ; seul qui peut écrire sur le compte crée, corrige, importe ou rapproche. Une échéance ne se paie que par une ligne du compte du crédit. L'échéancier importé est lu comme un relevé (texte, taille bornée, jamais conservé). | `LoanPrivacyTest`, `LoanPagesTest`, `LoanImportTest` |
| Changement de foyer sans révélation (AD-024, R-33 ; DF-016) | Le dénouement des relations devenues inaccessibles s'exécute pour l'administrateur sans rien lui montrer : même réponse d'écran et mêmes lignes de journal qu'il y ait eu ou non quelque chose à dénouer ; aucun compteur, aucune version, aucun identifiant séquentiel nouveau ; aucune ligne, version, catégorie, suivi ni agrégat commun modifié ; pour le foyer, un virement scindé est indiscernable d'un virement qui n'a jamais eu qu'une ligne. Il est écrit par requêtes directes sous verrou, hors des gardes des actions d'une personne, pour ne pas pouvoir échouer sur une donnée privée — un échec serait un signal. L'administrateur n'y gagne aucun droit financier. Une écriture simultanée de la personne sur ses comptes privés — ligne corrigée, import — ne fait pas échouer le changement : comptes tenus en verrou partagé, puis lignes, écriture sur les comptes en dernier ; abandonné par la base pour concurrence, il est rejoué entier, sans double ligne au journal. | `HouseholdPrivacyTest`, `DepartureTransfersTest`, `DepartureHealthTest`, `CategoryCarryOverTest`, `ConcurrentPrivateLineTest` |
| Foyer vidé non réattribuable (AD-024, A3 ; AD-025, 7 ; R-33 ; DF-016) | Un foyer quitté par son dernier membre retient cette personne (`households.vacated_by`) et n'accueille plus qu'elle : un administrateur ne peut ni y placer ni y créer quelqu'un d'autre, à l'écran comme par `app:create-admin` — ce qui est commun au foyer (actifs, clés, parts, noms) n'est ainsi lu par personne d'autre. Le refus ne dépend que de l'appartenance, que l'administrateur connaît déjà : même message, mot pour mot, que le foyer porte ou non des actifs, des clés ou des catégories ; rien n'est écrit — ni personne, ni ligne de journal. Décidé sous le verrou du foyer, dans la transaction du changement. | `VacatedHouseholdTest`, `MigrationsPreserveDataTest` |
| Transmission d'un compte joint (AD-024, R-11) | Réservée au titulaire, vers un membre actif du même foyer ; tout autre cas — compte privé, soi-même, membre désactivé, autre foyer, identifiant inconnu ou forgé — reçoit la même réponse « introuvable » ; consignée au journal de la personne qui reçoit. Transmission et changement de foyer verrouillent d'abord la ligne de la personne concernée, puis le compte, et relisent leurs conditions sous verrou : un compte joint n'a jamais de titulaire hors de son foyer. | `JointAccountHandoverTest`, `ConcurrentHouseholdChangeTest` |
| Patrimoine cloisonné (AD-024, C ; R-35 ; DF-016) | Un actif privé n'est visible que de son détenteur ; un actif commun, des membres actuels de son foyer ; ses valorisations et son historique le suivent (filtre d'accès unique). Les trois périmètres ne lisent que ce que le lecteur voit : le commun est identique pour chaque membre, l'accessible est le privé du lecteur plus le commun — aucune soustraction de totaux ne donne le patrimoine privé d'un autre membre, et aucune consolidation de patrimoines privés n'existe. Un identifiant d'actif ou de valorisation hors de portée répond comme un identifiant inexistant (404, même message). L'administrateur ne voit que son propre patrimoine. Le nom d'un actif refuse les caractères de contrôle (un caractère NUL provoquait une erreur 500). Limite : l'historique d'un actif commun garde le nom de chaque auteur, ancien membre compris, lisible par les membres actuels. | `WealthPrivacyTest`, `AssetTest`, `WealthPagesTest` |
| Répartitions cloisonnées par foyer (AD-024, A3 et D ; R-36 ; DF-016) | Une clé et ses parts ne sont lues que par les membres **actuels** de son foyer — un ancien membre ne lit plus rien, un nouveau lit tout l'historique ; une correction individuelle suit sa ligne, donc son compte joint (filtre d'accès unique, quatre branches). Toute lecture passe par une seule règle (`Sharing::among`) limitée aux comptes joints du foyer du lecteur : une ligne privée n'entre dans aucune répartition, aucun compteur, aucun message, même par identifiant forgé (404, même réponse que pour une ligne inconnue). Les chiffres « dépenses privées » et « total individuel » ne sont calculés que pour le lecteur lui-même et n'entrent dans aucun chiffre commun ; les parts de chaque membre ne portent que sur les comptes joints, que tous les membres voient déjà. La clôture d'une clé au changement de composition est écrite dans la transaction du changement, sans message, sans entrée au journal d'administration et sans différence observable pour l'administrateur. Limites : les noms des anciens membres restent lisibles dans les clés et les parts passées, y compris par un nouvel arrivant ; l'entrée de clôture apprend aux membres qu'une arrivée ou un départ a eu lieu ce jour-là. | `SplitPrivacyTest`, `SplitPagesTest`, `SplitCompositionTest` |
| Limitation des tentatives | 5 par minute pour un identifiant depuis une adresse, et pour le code de double authentification | `SignInTest` |
| Proxies de confiance déclarés (LOT-08, audit C-01) | Aucun reverse proxy n'est cru par défaut. `TRUSTED_PROXIES` (adresse du proxy ou de son réseau ; `config/trustedproxy.php`) désigne les seuls dont les en-têtes `X-Forwarded-*` fixent le schéma, l'hôte et l'adresse cliente ; sans lui, ces en-têtes sont ignorés d'où qu'ils viennent. La limitation des tentatives ne se contourne donc plus en annonçant une autre adresse : 429 au sixième essai. Ce qu'il faut régler derrière un proxy, et ce qui se passe sinon, est en §3 | `TrustedProxiesTest` |
| Compte désactivé | Refusé comme un mot de passe faux ; tout échec dure une seconde, quel qu'en soit le motif ; sessions supprimées, jeton « rester connecté » révoqué et session courante fermée à la requête suivante ; la réactivation ne rend aucun accès antérieur | `SignInTest`, `UserAdministrationTest`, `PersistentAccessTest` |
| « Rester connecté » (arbitrage de clôture du LOT-08, AD-028) | 30 jours au plus : durée du cookie (`config/auth.php`) et âge maximal du jeton, daté à l'émission et refusé par le serveur au-delà (`User::getRememberToken()`). Aucun pour un compte protégé par un second facteur : le choix est abandonné quand le code est demandé, et un jeton resté sur un tel compte est refusé. Révoqué avec les sessions (`User::revokeAccess()`) à la désactivation, à la réactivation, au mot de passe posé par un administrateur et à la confirmation d'un second facteur (hors session en cours) ; oublié à la déconnexion. Une connexion en attente du code du second facteur, que ces révocations ne peuvent pas supprimer (sa session n'appartient encore à personne), est abandonnée dès que les accès du compte ont été révoqués, ou que son mot de passe ou son second facteur a changé, depuis la saisie du mot de passe : elle garde l'empreinte de la génération des accès du compte — identifiant aléatoire renouvelé à chaque révocation (`users.auth_generation`, AD-029) —, de son mot de passe et de son second facteur (`User::signInStamp()`, `EnsureAccountIsUsable`) ; aucune horloge n'intervient | `PersistentAccessTest` (cookies réels, sessions en base ; horloge figée) |
| Sessions | En base, cookie `HttpOnly` et `SameSite=Lax`, identifiant régénéré à la connexion ; un changement de mot de passe ferme toutes les autres sessions. Cookies marqués `Secure` dès que la requête est vue en HTTPS — par un proxy déclaré — sans réglage (LOT-08, audit C-03 : `SESSION_SECURE_COOKIE` n'est plus forcé à `false`) ; `compose.production.yaml` l'impose à toute requête (`true`) | `SignInTest`, `SecureCookiesTest` |
| Double authentification facultative | TOTP et codes de secours (Fortify), activation après nouvelle saisie du mot de passe ; secrets chiffrés en base | `TwoFactorTest` |
| Base de test dédiée | Avant toute remise à zéro, `tests/TestCase.php` refuse une base dont le nom ne finit pas par `_test`, un autre moteur que PostgreSQL et une configuration mise en cache | `TestDatabaseGuardTest` |
| Conteneur | Toujours en mode production sans page de débogage ; n'écoute que sur la machine (`127.0.0.1`) sauf réglage explicite ; refuse de démarrer sans clé d'application. Depuis le LOT-08 (audit C-09, C-10, C-14) : n'annonce ni la version de PHP ni celle d'Apache ; `robots.txt` demande de ne rien indexer ; journaux des deux services bornés dans `compose.production.yaml` (cinq fichiers de 10 Mo) ; l'image n'embarque ni les fichiers laissés par un essai d'import sur le poste (`storage/app`), ni cache de configuration, ni résultats de tests | job `docker` de la CI, `DeploymentFilesTest` |
| En-têtes de sécurité (LOT-08, audit C-05) | Sur toute réponse de l'application — page, redirection, erreur, export, `/up` — : `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: same-origin` et une `Content-Security-Policy` qui n'admet que les fichiers de l'application, aucun script écrit dans la page ni texte évalué comme du code (`script-src 'self'`), aucun cadre, aucun formulaire vers l'extérieur. Livewire est servi dans sa variante sans évaluation de texte (`config/livewire.php`, `csp_safe`), ce qui contraint les vues : expressions simples, pas d'objet global. Vérifié dans un navigateur réel sur toutes les pages, sans violation. Pas de `Strict-Transport-Security` : il relève du reverse proxy. Limites en §3 | `SecurityHeadersTest` |
| État de formulaire forgé (LOT-08, audit C-06) | Un écouteur unique (`AppServiceProvider`) répond « introuvable » à une requête Livewire qui laisserait sans valeur une propriété d'écran qui en porte toujours une : rien à la place d'un texte, d'un interrupteur ou d'une liste, texte vide à la place d'une liste. Une liste à la place d'un texte est refusée par le cadriciel (« page expirée », 419). Ni erreur 500 ni ligne au journal technique. Ce qui répond encore 500 est en §3 | `ForgedLivewireStateTest` |
| Exports bornés à ce que voit le lecteur (LOT-08 ; DF-016, DF-033, AD-026) | Requêtes `POST` authentifiées avec jeton CSRF, servies en flux sans fichier temporaire ni cache, sans adresse `GET`, signée ou permanente. Toute lecture passe par les modèles filtrés (`VisibleToCurrentUser`) dans un instantané de lecture ; les filtres sont ceux de l'écran (`RegisterFilter`). Une ressource liée invisible n'apparaît ni par identifiant, ni par compteur, ni par structure, ni par montant ; aucun secret d'authentification, ni import, ni journal administratif ; un administrateur n'exporte que ce qu'il voit. CSV : cellules de texte protégées contre l'exécution de formules (`League\Csv\EscapeFormula`), montants intacts (`EXPORTS.md`) | `tests/Feature/Exports/` |
| Sauvegarde technique chiffrée (LOT-08 ; REQ-24, AD-026) | `docker/backup.sh`, lancé par l'hôte : `pg_dump` dans le conteneur de la base, archive vérifiée lisible, chiffrée par OpenPGP pour une **clé publique** (le serveur ne peut pas relire ses sauvegardes), somme SHA-256, dossier `0700` et fichiers `0600`, écriture en `.partial` puis renommage, verrou, rotation, journal sans secret. Ni `APP_KEY`, ni mot de passe de la base, ni clé privée dans la sauvegarde ou à côté. Aucune sauvegarde depuis l'application : ce n'est pas un droit de l'administrateur applicatif | essai `docker/backup-restore-test.sh` (hors CI) ; restauration réelle du lot |
| Restauration en ligne de commande, en deux temps (LOT-08 ; AD-026) | `docker/restore.sh` : vérification (somme, déchiffrement, archive, versions), chargement dans une base d'attente marquée, puis bascule par renommage après affichage de la cible et confirmation explicite (`<projet>/<base>`) ; la base remplacée est conservée, `rollback` la rétablit. La base en service n'est jamais écrite avant la confirmation ; une sauvegarde plus récente que l'application est refusée. Clé `APP_KEY` (arbitrage de clôture du LOT-08, AD-028) : `load` et `switch` disent si elle est vérifiée, différente ou non vérifiable ; constatée **différente** de celle de la sauvegarde, elle fait refuser la bascule (code 18) avant toute confirmation et tout arrêt, la sauvegarde restant consultable dans la base d'attente ; seule l'option `--allow-different-key`, distincte de la confirmation et réservée aux essais isolés, lève ce refus ; une clé non vérifiable est annoncée comme telle, sans refus. Un verrou `flock` propre à l'installation visée (dossier `/tmp/simplebudget-restore-<identifiant du conteneur de la base>.lock`) refuse toute seconde commande lancée depuis le même hôte (code 19). Aucun écran de restauration | même essai ; restauration réelle du lot |
| Déploiement de production (LOT-08 ; AD-026) | `compose.production.yaml` : `APP_KEY`, `APP_URL` et `DB_PASSWORD` obligatoires, sans valeur par défaut ; PostgreSQL jamais publié ; application sur `127.0.0.1` sauf réglage ; cookies `Secure` ; journaux bornés. `compose.yaml` reste le fichier de développement et de la CI, avec ses valeurs par défaut publiques | `DeploymentFilesTest` ; job `docker` de la CI (fichier de développement) |
| Dépendances | Versions verrouillées ; `composer audit` en CI ; licences vérifiées en revue (MIT, BSD, Apache-2.0) | job `checks` de la CI |
| Fichiers importés (AD-015) | 5 Mo et 20 000 lignes au plus par fichier, dix fichiers par envoi ; seul un texte lisible dans un encodage connu, ou un relevé OFX, est accepté ; le nom du fichier n'est qu'un libellé, jamais un chemin. La copie envoyée, et la note que Livewire tient à côté (nom, taille), sont effacées à la soumission, que le fichier soit accepté, refusé ou arrêté par une validation. Un fichier trop large (plus de 50 colonnes) ou aux cellules démesurées n'est pas lu. Le fichier d'un import en attente est gardé en base, visible de son seul auteur, puis effacé : à la confirmation, à l'abandon, ou au bout de sept jours | `ImportPagesTest`, `ImportEngineTest` |
| OFX lu sans analyseur XML | Lecture par balises, sans libxml : ni DTD, ni entité externe, ni inclusion ; seules les cinq entités prédéfinies et les références numériques sont décodées | `OfxReaderTest` |
| Imports cloisonnés (INV-18) | Un import en attente n'existe que pour son auteur ; un import confirmé ou annulé, pour ceux qui voient le compte ; un profil, pour son auteur. Tout passe par le filtre d'accès ; la même réponse « introuvable » couvre l'inconnu, le mal formé et l'inaccessible. Les propositions de virement ne regardent que les lignes visibles de la personne qui importe. Ce qu'un import retient des références répétées, et garde une fois annulé, est lu par le même filtre et ne sert qu'aux imports du même compte | `ImportEngineTest`, `ImportPagesTest`, `TransfersPageTest` |
| Libellés bancaires traités comme du texte | Échappés à l'affichage, partout ; jamais repris dans un message d'erreur de lecture | `ImportPagesTest`, `CsvReaderTest`, `OfxReaderTest` |
| Aucune donnée bancaire dans les journaux techniques | L'application n'écrit aucune ligne de journal sur un import. Une erreur de base de données, même enveloppée dans une autre erreur (affichage d'une page), est journalisée avec le texte de la requête et son code, sans ses valeurs ni le message de la base, qui les cite | `NoBankDataInLogsTest` |

## 2. Protections du harnais

Trois niveaux : garde-fou Claude Code (`harness/scripts/guard.py`, hook `PreToolUse`), hooks Git
(`harness/hooks/`, utilisables sans Claude Code), contrôles `make check` rejoués en CI.

| Protection | Mécanisme | Autotest |
|---|---|---|
| Pas de push ni de commit direct sur `main` | garde-fou + `pre-commit` + `pre-push` | `test_guard`, `test_git_hooks` |
| Pas de force-push | garde-fou + `pre-push` (historique distant non inclus) | `test_guard`, `test_git_hooks` |
| Pas de fusion par un agent (`gh pr merge` avec ou sans options, API REST et GraphQL, y compris dans une substitution de commande) | garde-fou (seul filet local : la protection de branche GitHub reste à activer) | `test_guard` |
| Push, création de PR et modification des contrôles (`harness/`, `.claude/settings*.json`, `.github/workflows/`) soumis à confirmation humaine | règles `ask` de `.claude/settings.json` | vérifié à la main au LOT-00 (refus en mode non interactif) ; pas d'autotest. En mode de permission `auto` (sessions cloud), aucune invite n'est apparue : la décision y revient au classifieur de Claude Code |
| Pas de contournement des hooks (`--no-verify` et abréviations, `core.hooksPath`, `git config --edit`, accès direct à `.git/config` et `.git/hooks`) | garde-fou | `test_guard` |
| Contrôles non modifiables par les formes courantes du shell : redirection, `rm`, `mv`, `cp`, `tee`, `chmod` (sauf `+x`), `sed -i`, `perl -i` visant `harness/`, `.git/`, `.claude/settings*.json` ou `.claude` | garde-fou | `test_guard` |
| Détection des secrets et des IBAN réels | `scan_secrets.py` (`pre-commit` et `make check`) | `test_scan_secrets`, `test_git_hooks` |
| Données bancaires réelles et `.env` hors de portée | `real-data/` et `.env` ignorés par Git ; lecture, écriture, recherche et commandes shell les visant refusées par le garde-fou | `test_guard`, `test_scan_secrets` |
| Pas d'accès bancaire réel | garde-fou : hôtes d'API des agrégateurs refusés sans `SIMPLEBUDGET_ALLOW_REAL_BANK=1` posé par le porteur au lancement | `test_guard` |
| Bases de production | garde-fou : `dropdb`, `DROP DATABASE`, `pg_restore --clean` limités aux bases `*_test` ; `artisan migrate`/`db:` forcés ou visant la production refusés. Aucun agent ne reçoit d'identifiants de production | `test_guard` |
| Modifications hors périmètre | garde-fou : écriture hors du projet refusée (dépôts upstream, configuration globale de Claude Code, `.git/`) ; `make upstream` désactive le push | `test_guard` |
| Tests désactivés ou affaiblis | `check_tests.py` (fichier supprimé, marqueur de désactivation, cas ou assertions en moins, test commenté ou neutralisé par un `return`) ; dérogation par fichier, visible dans le commit : `Tests-Weakened: <chemin> <raison>` | `test_check_tests` |
| Affirmations d'absence qui ne peuvent plus échouer | `check_absent_texts.py` (`make check`) : un texte littéral qu'un test affirme absent d'une page (`assertDontSee`, `assertDontSeeText`, `assertDontSeeHtml`) doit exister dans ce que l'application affiche ou dans les données que les tests créent ; sinon, après un libellé renommé par exemple, l'affirmation passerait toujours. Dérogation par ligne, motivée, écrite en commentaire dans le test et valable pour un seul texte introuvable : `harness:absent-on-purpose <raison>` ; une dérogation sans objet est refusée, comme une ligne dérogée qui porte plusieurs textes introuvables (AD-030, Q6 ; AD-032) | `test_check_absent_texts` |
| Contrôles du harnais | les autotests échouent si une protection est affaiblie (vérifié par des mutations manuelles à chaque modification du harnais ; ces mutations ne sont pas automatisées) ; affaiblir les autotests est signalé par `check_tests.py` | `test_exit_codes`, ensemble des autotests |
| Agents de revue en lecture seule | liste `tools` restreinte dans leur définition | `check_harness.py` |

## 3. Limites connues

- Le garde-fou analyse le texte des commandes : c'est un filet contre les erreurs, pas une frontière de
  sécurité, et il n'interprète pas le shell. Lui échappent notamment :
  - un script intermédiaire ou un interpréteur (fichier écrit puis exécuté, `python3 -c`, `php -r`, `artisan tinker`) ;
  - les commandes Git qui réécrivent des fichiers suivis (`git checkout <réf> -- harness`, `git restore`,
    `git stash`, `git apply`, `git reset --hard`) ;
  - une suppression ou une écriture indirecte (`find … -delete`, `… | xargs rm`, boucle sur une variable, motif
    comme `rm .claude/*.json` ou `cat */*`) ;
  - les programmes hors de la liste surveillée (`truncate`, `ln`, `dd`, `unlink`, `install`, `rsync`, `tar`) et
    un programme précédé d'un autre mot que `sudo` (`env`, `command`, `time`, `nohup`, `sudo -u …`) ;
  - un changement de répertoire qu'il ne suit pas (`pushd`, `cd` dans `{ … }` ou dans une condition, chemin
    contenant une variable, commande placée dans une substitution après un `cd`) ;
  - les alias Git ou `gh`, et un heredoc entre apostrophes qui alimente un shell non nommé sur sa ligne d'ouverture ;
  - `.github/workflows/` et le `Makefile`, sans protection côté shell.
- Faux positifs connus et parades : citer `.git/config` ou `.git/hooks`, même en lecture (utiliser
  `git config --get`) ; écrire ou supprimer, après un `cd`, un chemin relatif homonyme d'un chemin protégé
  (chemin absolu) ; `git commit` ou `git push` après un `cd` vers un autre dépôt quand le répertoire de départ
  est sur `main` (`git -C`) ; `chmod` numérique sur `harness/` (`chmod +x`) ; texte citant une commande
  interdite ou comptant plus de 200 substitutions ou accents graves (le passer par un heredoc entre apostrophes,
  `<<'EOF'`, sur une ligne qui ne nomme pas de shell : son corps n'est pas analysé, alors qu'un heredoc sans
  apostrophes est lu comme des commandes).
- Le plus sûr reste de conserver les relevés réels hors du dépôt ; `real-data/` n'est qu'une commodité.
- **Administrateur applicatif** : le journal et l'alerte (AD-007) rendent ses actions visibles ; ils ne les
  empêchent pas. Ce n'est pas une protection absolue contre un administrateur malveillant :
  - il peut toujours réinitialiser un mot de passe, retirer la double authentification, puis se connecter à la
    place de la personne et lire ses comptes : c'est inhérent à une récupération d'accès sans courriel (DF-025).
    La personne le découvre — son mot de passe ne fonctionne plus, l'action est datée et signée dans son
    journal — mais après coup ;
  - il peut créer un utilisateur dans un foyer, ou y rattacher un compte qu'il contrôle (un second
    administrateur créé par lui peut aussi le rattacher lui-même), et voir ainsi les comptes joints : les
    membres du foyer en sont avertis, sous le nom de l'auteur, sans que cela soit empêché ;
  - le journal consigne les actions d'administration, pas les consultations : ce qu'une personne connectée à
    la place d'une autre a lu n'est pas tracé ;
  - l'alerte n'est vue qu'à la connexion suivante de la personne concernée ; il n'y a pas de courriel (DF-023).
    Elle reste 30 jours à compter de la première réponse de la page d'accueil à une session de la personne,
    même si cette réponse n'a pas été lue (requête sans affichage) : si c'est quelqu'un connecté à sa place
    qui ouvre la page d'accueil, c'est lui qui déclenche ce délai. Le journal de la page « Sécurité », lui, ne
    s'efface pas ;
  - seule la personne concernée lit ses lignes : les administrateurs ne se contrôlent pas entre eux par le
    journal, et une personne qui ne consulte jamais l'application n'apprend rien ;
  - une action lancée en ligne de commande est attribuée « au serveur », sans identité ; un nom de foyer peut
    encore imiter les signes d'une précision par des caractères voisins, les vrais signes encadrant toujours
    le nom ;
  - le déclencheur protège le journal contre les requêtes de l'application, pas contre qui écrit du SQL à sa
    place : le rôle de base de données de l'application est super-utilisateur de PostgreSQL (celui que crée
    l'image de la base) et pourrait désactiver le déclencheur, comme lire ou réécrire toute la base. Aucun
    écran ne le permet ; c'est la limite de l'administrateur du serveur (§1), étendue à tout processus de la
    machine qui atteint la base avec son mot de passe.
- **Imports** (AD-015) :
  - un fichier envoyé mais jamais soumis (page quittée avant « Continuer ») reste dans le stockage privé
    temporaire de Livewire jusqu'à son nettoyage : au prochain envoi, passé vingt-quatre heures ;
  - une ligne placée sous le virement supposé d'un autre membre se comporte, pour qui ne voit pas cette
    hypothèse, comme une ligne libre : même écran, mêmes candidates, mêmes réponses (`TransfersPageTest`).
    Une proposition automatique après un import ne prend jamais pour autre moitié une ligne d'un compte
    joint, qu'elle soit tenue ou non — seulement une ligne d'un compte privé de la personne qui importe : elle
    ne révèle donc rien, et ne déplace l'hypothèse de personne (`ImportEngineTest`). Conséquence : importer le
    compte privé après le compte joint ne propose rien, l'ordre inverse si ; le rattachement reste possible à
    la main.
    Reste la règle validée au LOT-01 (R-06, `FINANCE.md` §5) : si un membre rattache lui-même une ligne jointe
    tenue par l'hypothèse d'un autre, cette hypothèse cède, et son auteur, la voyant disparaître, peut en
    déduire qu'une opération de ce montant existe ailleurs. Tant qu'une ligne ne porte qu'un lien, fermer
    cette déduction rouvrirait l'autre ; à réévaluer avec l'usage des comptes joints ;
  - un relevé de 20 000 lignes se lit en 2 à 3 s, se confirme en 4 à 8 s et s'annule en 1 à 2 s ; sa mémoire
    monte jusqu'à 260 Mo au-dessus du socle de l'application (315 Mo en tout) quand le même relevé est relu,
    dont 35 Mo viennent du rapprochement rendu indépendant des identifiants (AD-017) ; une contre-vérification
    indépendante a relevé jusqu'à 400 Mo sur un historique plus chargé (mesures en ligne de commande, pas
    sous Apache). L'image Docker porte les limites de PHP à 512 Mo et 120 s : la marge est réduite pour les
    très gros relevés, et un autre hébergement doit prévoir au moins autant ;
  - un état de formulaire forgé d'un type inattendu sur les champs typés des écrans ne donne plus d'erreur
    500 : une liste à la place d'un texte reçoit « page expirée » (419, par le cadriciel ; en mode débogage
    seulement, une erreur), une valeur absente « introuvable » (404, LOT-08) ; les actions qui prennent un
    numéro de ligne ou un choix les refusent proprement. Ce qui répond encore 500 est sous « Santé et
    crédits » ;
  - le fichier d'un import en attente est en base, en clair comme le reste des données : il relève de la
    protection de la base et de ses sauvegardes. Un import abandonné sans retour de quiconque sur l'écran des
    imports n'est effacé qu'à la prochaine ouverture de cet écran, par n'importe quel utilisateur, passé sept jours ;
  - sur un compte joint, l'autre membre voit l'import confirmé — nom du fichier, nom du profil, auteur, lignes —
    et peut l'annuler : c'est l'historique du compte. Il ne voit ni l'import en attente ni les profils de l'autre ;
  - une ligne supprimée avec un virement dit, à qui tente de la restaurer seule, qu'elle appartenait à un
    virement : il le savait déjà par sa nature (entrée ou sortie de fonds) ;
  - les limites de taille reposent aussi sur la configuration de PHP (`upload_max_filesize`, `post_max_size`) :
    l'image Docker fournie les règle à 6 Mo par fichier et 64 Mo par envoi, juste au-dessus des limites de
    l'application (5 Mo, dix fichiers) ; un autre hébergement doit faire de même, sans quoi PHP refuse un
    fichier avant que l'application ne puisse en donner la raison ;
  - aucun format bancaire n'est déclaré compatible : les profils sont définis par l'utilisateur à partir de
    son propre fichier, et les fichiers de test sont synthétiques.
- **Virements** (AD-008) : un membre du foyer apprend qu'une ligne du compte joint est une entrée ou une sortie
  de fonds déclarée par quelqu'un d'autre, ce qui est la règle voulue, mais pas d'où viennent les fonds.
  **Identifiants** : comptes, transactions et virements ont des identifiants aléatoires (AD-009), qui ne disent
  plus rien du nombre ni de l'ordre des autres. Les tables techniques (utilisateurs, foyers, journal, historique
  des lignes) gardent des numéros qui se suivent ; aucun écran ne les affiche, mais le code source des pages
  porte le numéro de ses propres profils d'import (formulaire de celui qui les a créés) et le numéro
  d'utilisateur de chaque membre de son foyer (transmission d'un compte joint, clé de répartition, correction
  d'une répartition) : aucun droit n'en découle. Un identifiant n'est pas un
  secret : il figure dans les adresses et l'historique du navigateur, et ne donne aucun droit. L'identifiant du
  virement d'une ligne, masqué à l'affichage et à la sérialisation, reste lisible par le code.
  **Registre** : le nom de l'auteur d'une modification est visible de qui voit la ligne ; l'historique d'un
  compte lui-même (nom, solde initial) n'est pas conservé. Une ligne supprimée n'est jamais effacée : son
  contenu reste en base tant que le compte existe. Le verrou des lignes d'un virement confirmé est une garde applicative, qui relit le lien
  en base sous verrou à chaque écriture d'une ligne par son modèle ; il n'y a pas de contrainte en base : une
  écriture qui contourne les événements du modèle — requête directe, ou méthode « silencieuse » du modèle —
  lui échapperait (l'application n'en fait aucune sur un montant ou un compte), et rien n'y borne un virement
  à deux lignes. Seul son auteur défait un virement ; s'il perd
  l'accès à l'une des lignes par un changement de foyer, le virement est scindé ou confié dans la même
  transaction (R-33). Sur un compte joint, le premier membre qui
  confirme un virement sur une ligne en décide : un autre membre ne peut ni le défaire ni y substituer le sien,
  et doit le lui demander.
- **Catégories et synthèses** (LOT-04) :
  - sur un compte joint, chaque membre voit la catégorie choisie par un autre, le nom de son auteur dans
    l'historique de la ligne, et la marque « charge fixe » : c'est la règle voulue pour un compte commun ;
  - une catégorie commune se renomme et s'archive par tout membre du foyer, sans validation des autres ; ces
    changements ne sont pas journalisés (seul le classement des lignes a un historique) ;
  - le nom d'une catégorie privée n'apparaît jamais à autrui ; une personne qui change de foyer garde le
    classement de ses lignes privées, repris par code de nomenclature ou par copie privée (R-33) : la copie
    porte le nom que le foyer donnait à sa catégorie au moment du changement, que la personne connaissait
    donc déjà ; seule la reprise par migration des départs antérieurs au LOT-07 copie le nom actuel,
    éventuellement donné après le départ ;
  - le dictionnaire local est une liste de mots-clés générale : il se trompe sur des enseignes homonymes, et
    une correction manuelle prime toujours. Il ne contient aucune donnée personnelle ;
  - la règle « une ligne ne prend qu'une catégorie visible de tous les lecteurs du compte » est une garde
    applicative, vérifiée à chaque choix ; la base ne l'impose pas (elle impose seulement qu'une catégorie
    référencée existe et ne se supprime pas) ;
  - demander « Classer automatiquement » recalcule aussi les lignes automatiques des comptes joints, et y laisse
    une version au nom de qui l'a demandé : cela ne dit rien d'un compte privé, les lignes d'un compte joint
    n'apprenant que des comptes joints ;
  - une sous-catégorie privée reste en service quand un autre membre archive la catégorie commune qui la
    porte : sa propriétaire la retrouve sous cette catégorie, affichée comme archivée ;
  - les graphiques n'exécutent aucun script : ce sont du HTML, du CSS et du SVG produits par le serveur, où
    libellés et noms de catégories sont échappés comme partout.
- **Récurrences et alertes** (LOT-05) :
  - sur un compte joint, chaque membre voit les récurrences et les alertes du compte, peut les confirmer, les
    refuser ou y répondre sans validation des autres, et lit le nom de l'auteur de chaque décision : c'est la
    règle voulue pour un compte commun. Une récurrence confirmée comme charge fixe par un membre compte dans
    le reste à vivre de tous les lecteurs du compte ;
  - l'historique d'une récurrence garde le nom de l'auteur tel qu'il était au moment de la décision ; il n'est
    visible que des lecteurs du compte ;
  - les détections sont déclenchées par l'ouverture d'une page par un lecteur du compte : leur résultat est le
    même quel que soit ce lecteur, mais l'instant où une alerte apparaît dépend de qui ouvre l'application le
    premier. Le compteur d'alertes du menu est celui du dernier chargement de page : une décision prise
    dans la page ne le met à jour qu'à la page suivante ;
  - une alerte de catégorie porte le nom d'une catégorie commune du foyer ou privée du titulaire ; une
    catégorie que le lecteur ne voit pas n'est pas nommée ;
  - « inhabituelle » n'est jamais un jugement de fraude ou d'erreur, et l'application ne recommande ni
    résiliation ni changement de fournisseur ;
  - les seuils de détection sont publics et fixes : ils ne protègent rien, et rien de sensible n'en dépend ;
  - la règle « seul qui peut écrire sur le compte décide » est une garde applicative (policy du compte), comme
    « un paiement relève d'une seule récurrence suivie » et « une réponse se donne une fois » ; la base impose
    l'unicité d'une alerte par fait, d'une récurrence par libellé et montant, les états permis et l'existence
    du compte ;
  - une écriture au registre pendant qu'un compte est recalculé attend la fin du recalcul (verrou partagé sur
    la ligne du compte), puis le rend de nouveau à recalculer : rien n'est manqué, au prix d'une courte attente ;
  - un montant à la limite de ce qui se saisit n'empêche l'affichage d'aucune de ces pages : tolérances et
    équivalents se calculent en nombres entiers sans dépasser leur capacité ;
  - la page « Charges et abonnements » lit les paiements de chaque récurrence par une requête, et l'accueil
    ceux de chaque abonnement suivi : sans effet pour quelques dizaines de récurrences, à regrouper si un
    foyer en suit des centaines.
- **Santé et crédits** (LOT-06) :
  - sur un compte joint, chaque membre voit les rapprochements entre lignes communes, l'auteur de chacun, le
    remboursement attendu et la fin du suivi d'une dépense commune — même saisis par le membre qui a un
    remboursement privé : c'est la règle voulue pour un compte commun ;
  - le reste à charge d'une dépense commune dépend du lecteur : un membre qui ne voit pas le remboursement
    privé d'un autre la voit « non remboursée », et peut y imputer un remboursement commun ; l'excédent n'est
    alors signalé qu'à qui voit les deux remboursements ;
  - quand le titulaire d'un remboursement privé rapproché d'une dépense commune change de foyer, la relation
    est défaite dans la même transaction (R-33), sans auteur et sans rien montrer à l'administrateur ni aux
    membres ; la trace reste en base, visible de qui verrait de nouveau les deux lignes ;
  - rapprocher un remboursement privé d'une dépense commune n'écrit rien sur la ligne commune — ni version,
    ni catégorie fixée — : un autre membre n'observe aucun effet de ce rapprochement ;
  - les règles « jamais au-delà du montant reçu », « une ligne paie une échéance » et les combinaisons de
    comptes sont des gardes applicatives, sous verrou des lignes ; la base impose l'unicité d'une relation en
    vigueur par paire, celle du paiement d'une échéance, les états permis et les montants positifs ;
  - aucune contrainte en base n'interdit une date future écrite hors de l'application : une telle ligne serait
    traitée comme une ligne future déjà présente, signalée et non comptée (R-28) ;
  - pendant l'import d'un échéancier, le fichier reste dans le stockage temporaire de Livewire entre les
    étapes ; il est effacé à la confirmation, à l'abandon et à tout refus ; une session abandonnée en cours
    d'import le laisse jusqu'à la purge de ce stockage ;
  - le tableau d'amortissement est rendu d'un bloc (environ 1 Mo pour 600 échéances), sans pagination ;
  - une requête forgée qui met `null` dans une propriété d'écran qui porte toujours une valeur répond
    « introuvable » sur tous les écrans depuis le LOT-08 (avant : erreur 500 sur l'accueil, le registre, les
    virements, les analyses, les charges et les alertes). Répondent encore 500, pour un membre connecté
    seulement et sans rien révéler (corps `{"message": "Server Error"}`) : une propriété inconnue et l'appel
    direct de `mount`, sur chaque écran ; la saisie du registre (`entry`) envoyée sous une forme inattendue ;
    `paginators` mis à un nombre (registre, imports). Chacune écrit au journal technique une entrée d'environ
    18 Ko — pile d'appels, numéro d'utilisateur, nom de la propriété forgée, aucune donnée bancaire — : un
    membre qui rejoue la requête en boucle remplit le journal, que seule sa rotation borne (ci-dessous).
- **Patrimoine et foyer** (LOT-07) :
  - **canal indirect de divulgation, réduit au LOT-08 et non supprimé** (arbitrage de clôture A2 du
    2026-12-03, AD-025 ; étude du LOT-08, AD-027) : la durée d'un changement de foyer croît avec le nombre
    de lignes privées de la personne classées dans des catégories communes du foyer quitté. Elle divulgue
    donc indirectement un ordre de grandeur de ce nombre à un administrateur qui chronomètre la réponse.
    Mesures du LOT-08 (médianes, conteneur de développement, volumes synthétiques), avant : 27 ms pour
    aucune ligne, 255 ms pour 1 000, 464 ms pour 5 000, 1 143 ms pour 20 000, 2 578 ms pour 50 000 ; 91 %
    du temps dans les écritures de PostgreSQL, dont une marche d'environ 170 ms due à cinq instructions par
    catégorie reportée. Correction retenue : report des catégories en une instruction par table (179
    instructions ramenées à 32), résultat strictement identique. Après : 39 ms pour 100 lignes, 89 ms pour
    1 000, 248 ms pour 5 000, 842 ms pour 20 000, 2 071 ms pour 50 000. Le canal subsiste donc à partir de
    quelques centaines de lignes (environ 40 ms par millier). L'atomicité du changement est conservée
    (AD-024, A1) ; aucun délai artificiel n'est ajouté — il ne garantirait rien et allongerait un verrou.
    Supprimer le canal demanderait de ne plus reclasser ces lignes dans la transaction du changement,
    c'est-à-dire de modifier R-17, R-33 et AD-018 : décision du porteur. Le dénouement des virements
    (`untieTransfers`) n'a pas été mesuré à part ;
  - un foyer quitté par son dernier membre reste fermé à toute autre personne (R-33), avec ses actifs
    communs et ses clés que plus personne ne lit ; un foyer vidé avant cette règle, ou par écriture directe
    en base, ne retient personne : ses catégories personnalisées restent lisibles par son prochain membre ;
  - une création refusée dans un foyer vidé consomme des identifiants séquentiels (`users.id`,
    `admin_actions.id`) : un trou dans la suite, sans ligne ;
  - le rejeu d'un changement de foyer abandonné pour concurrence repose sur la reconnaissance de ces erreurs
    par Laravel (SQLSTATE 40001 ou message « deadlock detected ») : avec des messages serveur non anglais,
    un interblocage ne serait pas reconnu ; après trois passes abandonnées, l'administrateur reçoit une
    erreur ;
  - constat de lecture, non testé et antérieur au lot : deux écritures simultanées de membres peuvent
    s'interbloquer entre elles (annulation d'import : compte puis lignes ; ligne corrigée : ligne puis
    compte) ; l'une échoue et se relance ;
  - les noms des anciens membres restent lisibles dans les clés, les parts et l'historique des actifs
    communs, y compris par un nouvel arrivant ; la trace d'une transmission de compte joint n'est lisible
    que par la personne qui reçoit ;
  - la migration `2026_12_06` appelle le code de l'application et n'a pas de retour arrière.
- **Déploiement, exports, sauvegarde et restauration** (LOT-08) :
  - **rien n'a été éprouvé sur une installation réelle** : installation, sauvegarde, restauration, mise à
    jour, Portainer et reverse proxy (nginx, Caddy) l'ont été sur des installations d'essai et des données
    synthétiques. Portainer en mode Swarm ou Kubernetes, un dépôt privé et les mises à jour automatiques
    n'ont pas été essayés ;
  - **qui a la main sur l'hôte lit tout** : les données ne sont pas chiffrées dans PostgreSQL, le rôle de
    l'application est super-utilisateur de sa base (image officielle), et `docker exec` suffit. Les
    protections de ce document ne valent que contre les utilisateurs de l'application ;
  - images Docker référencées par étiquette de version majeure et non par empreinte, pour recevoir les
    correctifs à chaque reconstruction : une construction n'est reproductible à l'octet qu'en épinglant
    les empreintes relevées dans `NOTES-DE-VERSION.md`. Aucune image n'est publiée : chaque installation
    construit la sienne depuis le dépôt ;
  - une mise à jour applique les opérations de schéma au démarrage et ne se défait pas en reprenant une
    ancienne image : le retour arrière est la restauration de la sauvegarde préalable, qui perd ce qui a
    été saisi depuis. Le LOT-08 n'apporte aucune opération de schéma : le retour d'une ancienne image sur
    un schéma modifié n'a pas pu être observé ;
  - export : un fichier téléchargé sort du contrôle de l'application (dossier de téléchargements,
    tableur, sauvegardes du poste) ; l'apostrophe de protection des formules reste visible dans certains
    tableurs ; les exports ne se réimportent pas ; l'export d'une sélection est borné à environ 10 800
    lignes cochées (au-delà : exporter les lignes filtrées) ; une ligne datée dans le futur sort sans la
    mention de l'écran et la nature exportée vaut pour l'ensemble des comptes du lecteur (`EXPORTS.md`) ;
    un envoi interrompu laisse un fichier incomplet (cas non essayé) ;
  - sauvegarde : un échec ne prévient personne de lui-même (code de sortie et `backup.log` à surveiller
    par l'hôte) ; `BACKUP_UNENCRYPTED=yes` écrit une sauvegarde en clair ; la copie hors de la machine
    est à la charge de l'administrateur du serveur ; perdre la clé privée rend les sauvegardes chiffrées
    définitivement illisibles ;
  - restauration : pendant `verify` et `load`, l'archive déchiffrée existe dans le conteneur de la base
    (`/tmp/simplebudget-restore.dump`, à son seul propriétaire, mode 0600) ; sur l'hôte, un dossier privé
    (mode 0700) ne reçoit que le compte rendu de gpg, aucune donnée. Le script efface l'une et l'autre en
    sortant, mais tué brutalement (`kill -9`, coupure) il les laisse : l'archive, jusqu'à la commande
    `restore.sh` suivante sur cette installation, quelle qu'elle soit, qui la supprime sous le verrou et le
    dit ; le dossier de l'hôte, jusqu'à ce qu'on le supprime à la main (manuel administrateur §10). Les
    bases remplacées
    (`<base>_replaced_<date>`) s'accumulent dans PostgreSQL tant que l'administrateur ne les supprime
    pas. La vérification de la clé `APP_KEY` n'est possible que si la sauvegarde contient au moins un
    secret de double authentification et si l'application répond : sinon la clé est dite « non
    vérifiable » et la bascule n'est pas refusée — à l'administrateur de comparer les clés. La dérogation
    `--allow-different-key` met en service une base dont les seconds facteurs sont illisibles : elle est
    faite pour un essai isolé, et reste le seul recours quand la clé d'origine est définitivement perdue
    — usage de dernier recours validé par le porteur (AD-029).
    Une bascule interrompue par un signal relance l'application et dit l'état des bases ; tuée
    brutalement, elle peut la laisser arrêtée (`dc up -d`). Le verrou des restaurations ne vaut que
    depuis un même hôte et protège des maladresses, non d'un compte local malveillant, qui peut au pire
    faire refuser une restauration ; il n'exclut pas une sauvegarde lancée en même temps ;
  - `compose.yaml` garde des valeurs par défaut publiques (mot de passe de la base, port de la base
    publié sur la machine) : il sert au développement et à la CI, jamais à des données réelles.
- **Accès, reverse proxy et journaux** (LOT-08, audit de sécurité indépendant) :
  - un reverse proxy en place mais **non déclaré** (`TRUSTED_PROXIES` vide) : l'application ignore ce qu'il
    transmet. Elle écrit alors des adresses `http://` (feuille de style, script, formulaires, redirections) ;
    sur une page servie en HTTPS, un navigateur ne charge ni cette feuille de style ni ce script (contenu
    mixte) : déclarer le proxy est une étape obligatoire de l'installation, y compris pour une installation
    antérieure au LOT-08, où les réseaux privés étaient crus d'office. Tous les visiteurs partagent alors
    l'adresse du proxy : la limitation des tentatives ne porte plus que sur l'identifiant (qui connaît un
    identifiant peut en retarder la connexion, cinq essais par minute) ;
  - un proxy **déclaré** choisit l'adresse cliente que l'application croit : publier en plus le port sur le
    réseau (`APP_BIND=0.0.0.0`) laisserait un visiteur direct, vu sous une adresse de confiance, annoncer
    l'adresse de son choix. Une plage déclarée trop large a le même effet ;
  - verrou de Livewire par adresse (comportement de la bibliothèque, sans réglage) : dix états à la somme de
    contrôle fausse en dix minutes depuis une adresse, sans session ni jeton, et toute action Livewire de
    cette adresse reçoit 429 pendant dix minutes — les pages s'affichent, plus aucune action n'aboutit, rien
    n'est journalisé. Derrière un proxy déclaré qui transmet l'adresse cliente, un visiteur ne bloque que
    lui-même ; sinon, tous ceux qui partagent son adresse ;
  - l'hôte de la requête n'est pas contrôlé par l'application : une redirection reprend un en-tête `Host`
    forgé. Aucun courriel n'est envoyé et aucune page n'est mise en cache : seul le demandeur reçoit cette
    réponse. Au proxy d'imposer l'hôte ;
  - cookies : en accès direct sans HTTPS (essai sur la machine), ils voyagent sans `Secure` — c'est voulu ;
    `SESSION_SECURE_COOKIE=false` reste possible et ne convient pas à des données réelles ;
  - « rester connecté » (arbitrage de clôture du LOT-08, AD-028) : 30 jours au plus (30 × 24 heures) — durée
    du cookie, et âge au-delà duquel le serveur refuse le jeton lui-même, daté à son émission ; un jeton écrit par une
    version antérieure, sans date, est refusé. Il n'existe pas pour un compte protégé par un second
    facteur : rien n'est émis à sa connexion, et un jeton resté sur un tel compte ne rouvre rien. Il est
    révoqué, avec les sessions, par la désactivation du compte (la réactivation ne rend aucun accès), par
    un mot de passe posé par un administrateur et par la confirmation d'un second facteur, qui ne garde que
    la session en cours. Une connexion restée entre le mot de passe et le code du second facteur n'est pas
    une session du compte : elle garde l'empreinte de ce pour quoi elle a été accordée — la génération des
    accès du compte (identifiant aléatoire, renouvelé à chaque révocation ; AD-029), son mot de passe et
    son second facteur — et est abandonnée dès que l'un des trois a changé : désactivation, réactivation,
    mot de passe posé par un administrateur ou changé par la personne, second facteur confirmé ou retiré,
    mais non une simple déconnexion, ni une modification sans rapport avec l'authentification (nom, foyer,
    rôle), ni la régénération ou l'usage d'un code de secours ailleurs (les codes sont relus à chaque
    présentation) ; la personne redonne son mot de passe. Aucune horloge n'intervient : la première version
    comparait la date de modification du compte, à la seconde, et laissait passer une désactivation suivie
    d'une réactivation survenues dans la seconde même du mot de passe — ce cas est fermé. Limite qui
    reste, par construction : la vérification se fait au début de la requête, et une révocation survenue
    pendant les quelques millisecondes du traitement de la requête qui présente le code n'est pas vue par
    elle (il en va de même d'un mot de passe en cours de vérification). Autres limites : pendant ces 30 jours, sur un compte sans second facteur,
    l'appareil rouvre l'accès sans mot de passe ; le jeton est unique par compte, donc partagé par ses
    appareils — un second appareil qui coche la case reçoit la durée restante du jeton, pas 30 jours
    neufs ; « Se déconnecter » ferme l'appareil utilisé et invalide « rester connecté » sur tous les
    appareils, mais une autre session ouverte reste valide jusqu'à 120 minutes d'inactivité : seuls un
    changement de mot de passe ou la confirmation d'un second facteur ferment les autres sessions ; les
    révocations suppriment des lignes de la table `sessions` et supposent donc `SESSION_DRIVER=database`,
    que fixent les deux fichiers Compose ; il n'y a pas d'écran listant les sessions d'un compte ;
  - un mot de passe provisoire n'a pas de date d'expiration : il reste valable tant que la personne ne s'est
    pas connectée. Le compte d'un administrateur n'est pas tenu d'avoir un second facteur, alors qu'il ouvre
    indirectement tous les autres ;
  - les filtres du registre sont dans l'adresse des pages (clé de libellé bancaire, texte cherché, bornes de
    montant, identifiant de compte) : ils s'écrivent dans le journal d'accès d'Apache, dans celui du reverse
    proxy et dans l'historique du navigateur. « Aucune donnée bancaire dans les journaux » (§1) vaut pour le
    journal de l'application, pas pour les journaux d'accès : ne jamais en transmettre un sans l'avoir relu.
    `Referrer-Policy: same-origin` empêche qu'une telle adresse parte vers un autre site ;
  - catégorisation (UX-03, AD-034) : la file « À catégoriser » (`/transactions/a-categoriser`) lit les
    opérations à travers le même filtre de visibilité que le registre — nombres, totaux, dates et comptes
    d'un groupe ne portent que sur ce que voit son lecteur (`UncategorisedQueueTest`). Après un choix, la
    session garde les identifiants des opérations qu'il a modifiées (5 000 au plus, jusqu'au choix suivant ;
    ni montant ni libellé), relus à travers ce filtre : un identifiant glissé là ne montre rien de plus. Ce
    qu'une page a annoncé d'un choix est un état verrouillé, que le navigateur ne peut pas écrire
    (`ForgedLivewireStateTest`). Les nombres des avertissements d'une catégorie de l'autre genre (R-19) et
    des catégories archivées perdues, annoncés avant un choix puis redits après, ne comptent que les
    opérations que voit la personne ; les opérations privées d'un autre membre n'y entrent pas et ne sont
    pas écrites (`CrossingWarningsTest`). Limites : chaque annonce fait le choix dans une transaction annulée, et en
    prend les verrous le temps de l'essai, un quart de seconde d'attente au plus ; un membre peut ainsi
    retarder d'autant, ou faire refuser, le choix d'un autre sur les opérations qu'ils voient tous deux ;
    comme les actions d'avant le lot, une action de ces écrans appelée sans ses arguments répond par une
    erreur 500, pour un membre connecté seulement et sans rien révéler ;
  - accueil (UX-04, AD-035) : les six compteurs de « À traiter » lisent à travers la même portée de
    visibilité que les pages où ils mènent — aucun compte privé d'un autre membre n'y entre, agrégats compris
    (tests négatifs dans `SynthesisPagesTest`, `ImportPagesTest`, `HealthPrivacyTest` et
    `RecurringPagesTest`). Le graphique « Dépenses sur douze mois » et les écarts reprennent les calculs des
    analyses sur les comptes que la personne voit. Le paramètre d'adresse `periode` accepte désormais un mois
    `AAAA-MM` (année de 1900 à 2199) ; une valeur invalide revient au mois en cours ;
  - journaux : bornés dans `compose.production.yaml` seulement ; `compose.yaml` (développement, CI) garde le
    comportement de Docker, sans rotation ;
  - en-têtes de sécurité : posés par l'application, donc absents des fichiers que le serveur web sert
    lui-même (feuille de style, `robots.txt`) ; la politique garde `style-src 'unsafe-inline'`, que Livewire,
    les graphiques et, depuis UX-01, les en-têtes de colonne écrits devant les cellules sur téléphone exigent
    (`x-table` ; un en-tête n'y écrit que son texte, AD-032) ; pas de `Strict-Transport-Security` sans réglage
    du proxy ;
  - image : `COPY . .` embarque tout ce que `.dockerignore` n'écarte pas — un fichier déposé à la racine du
    dépôt part dans l'image ;
  - restauration : les secrets de double authentification sont chiffrés avec la clé d'application. Une base
    restaurée sans la **même** clé les rend illisibles — les personnes concernées ne se connectent plus tant
    qu'un administrateur n'a pas retiré leur second facteur — et invalide sessions et cookies : la clé se
    sauvegarde à part de la base. `restore.sh load` le signale, `switch` refuse alors la bascule (code 18), et
    si elle est faite quand même par dérogation la personne lit à la connexion une
    phrase qui le dit au lieu d'une erreur du serveur ; rien d'autre ne l'annonce au démarrage.
- `main` local : `git rebase`, `reset`, `pull` et `branch -f` ne sont pas filtrés ; seul le push l'est.
- Le garde-fou refuse toute fusion par un agent et n'a pas de mécanisme d'autorisation ponctuelle. La fusion
  de la PR du LOT-00, demandée par le porteur, est passée par un script que le garde-fou n'inspecte pas ;
  depuis, sur instruction du porteur, un agent ne contourne plus un refus du harnais par un script
  intermédiaire : il signale le blocage, et la fusion appartient au porteur.
- Les hooks Git sont locaux : ils exigent `make bootstrap` et peuvent être désactivés par quiconque contrôle le
  poste. La protection réelle de `main` passe par les règles de branche GitHub, **non configurées** (à activer
  par le porteur : PR obligatoire, force-push et suppression interdits, contrôle `ci` requis).
- La détection de secrets repose sur des motifs et ne lit que l'arbre courant, pas l'historique Git : un
  secret sans forme reconnaissable passe. Un outil dédié (gitleaks) pourra s'y ajouter en CI.
- `check_tests.py` ne voit pas un test réécrit avec autant de cas et d'assertions mais moins exigeants, ni un
  test désactivé par une condition (`if (false)`), un `return null;`, un `return` placé sur la ligne de
  l'accolade, un bloc `/** … */` détourné, une méthode rendue `private` ou, en Python, des triples guillemets.
  À l'inverse, un `/* … */` d'une ligne ou un `return;` nu ajouté dans un fichier de test est signalé et demande
  une dérogation. La revue indépendante reste nécessaire.
- `check_absent_texts.py` est un filet de sécurité, jamais une preuve de confidentialité : il dit qu'un texte
  affirmé absent existe quelque part dans les sources ou dans les données des tests, pas qu'il pourrait
  s'afficher sur la page testée ni que la donnée appartient au même test ; un texte court est presque toujours
  retrouvé. Il ne vérifie pas les arguments calculés (appel, propriété, variable reçue en paramètre) et ne lit
  ni `assertStringNotContainsString` ni les fonctions d'appui du projet ; PHP et Blade sont lus comme du texte,
  sans être exécutés : un texte qui ne figure que dans un commentaire HTML ou dans la valeur d'un attribut
  d'une vue est tenu pour présent (un commentaire Blade ou PHP ne compte pas). Une dérogation vaut pour sa
  ligne, pas pour un texte nommé : si le texte dérogé réapparaît pendant qu'un autre texte de la même ligne
  disparaît, la ligne garde un seul texte introuvable et passe. Aucun autotest ne vérifie que `make check`
  appelle ce contrôle. Les tests de confidentialité gardent leurs vérifications positives et négatives.
- Les agents de revue conservent l'outil Bash pour exécuter les tests ; leur lecture seule porte sur les outils
  d'édition.
- Réseau pendant les tests applicatifs : le client HTTP de Laravel refuse toute requête non simulée
  (`Http::preventStrayRequests()` dans `tests/TestCase.php`) ; cURL et Guzzle sont dirigés vers un port local
  fermé par `phpunit.xml`. Non couvert : un code qui ouvrirait lui-même une socket ou un flux PHP ; il n'en
  existe pas, et la revue y veille (`NetworkIsolationTest`).
- Sans `shellcheck`, le lint shell se limite à la syntaxe et l'indique ; les scripts passent `shellcheck` 0.11
  (vérifié hors CI le 2026-11-30).

## 4. Constats de la revue indépendante du LOT-00

Revues menées par `qa-security-reviewer` (jamais l'auteur du code) : une revue complète (« non prêt », corrigée),
une contre-vérification (« prêt » sous réserve de N1 à N8), puis des contre-vérifications ciblées des correctifs
de N1 à N3, autorisés par le porteur. La première a trouvé deux régressions introduites par ces correctifs
(R1, R2) et des équivalents ordinaires non couverts (R3) ; ils ont été corrigés et la suivante conclut « prêt »,
sans constat bloquant ni important. « Corrigé » signifie : sur les formes signalées, avec tests de régression ;
les formes qui échappent encore sont listées en §3.

| ID | Constat | Gravité | Traitement |
|---|---|---|---|
| N1 | Fusion ou push non vus sous trois formes : option entre `pr` et `merge`, commande entre accents graves, `$(…)` contenant une parenthèse | important | **Corrigé** : la sous-commande de `gh pr` est cherchée après ses options ; le contenu des substitutions de commande est analysé où qu'il se trouve |
| N2 | Test mis en commentaire ou neutralisé par un `return` non signalé | important | **Corrigé** : les lignes commentées ne comptent plus ; un commentaire de bloc ou un `return` nu (suivi ou non d'un commentaire) ajouté dans un test est signalé |
| N3 | Hooks ou garde-fou désactivables par le shell | important | **Corrigé** : règle `core.hooksPath` évaluée commande par commande ; `git config --edit` et `--remove-section` refusés ; écriture, suppression ou retrait de droits par les formes courantes du shell (redirection, `rm`, `mv`, `cp`, `tee`, `chmod`, `sed -i`, `perl -i`) refusés dans `harness/`, `.git/`, `.claude/settings*.json` et sur `.claude` |
| R1 | Régression de N1 : corps de heredoc écartés trop largement (heredoc sans apostrophes, shell nommé par son chemin) | important | **Corrigé** : seul le corps d'un heredoc entre apostrophes est écarté, sauf si sa ligne d'ouverture nomme un shell |
| R2 | Régression de N3 : après un `cd`, le répertoire de départ n'était plus contrôlé (sous-shell, `cd` raté) | important | **Corrigé** : un `cd` ajoute un répertoire candidat ; chaque règle est évaluée sur tous les candidats et la plus stricte l'emporte |
| R3 | Équivalents ordinaires de N3 non couverts (`chmod -x`, `sed -i ''`, suppression de `.claude`, accès à `.git/`) | important | **Corrigé** pour ces formes. Les programmes plus rares (`truncate`, `ln`, `dd`, `unlink`) et les préfixes autres que `sudo`, un temps couverts sans test, ont été retirés plutôt que testés : limite listée en §3, à rétablir sur décision du porteur |
| N4 | Faux positifs du garde-fou | mineur | Accepté. Un agent ne touche jamais `.env` (sa création sera faite par `make bootstrap` au LOT-01) ; supprimer une branche distante revient au porteur ; une commande dont le texte cite `real-data`, `.git/config` ou `.git/hooks` est refusée même si elle n'y accède pas. Parades en §3 |
| N5 | Formes d'IBAN non détectées (précédé d'un mot de type « AB12 », séparé par des points ou tabulations, pays hors table) | mineur | Accepté ; à réévaluer au LOT-03 avec les formats réels d'export |
| N6 | Autres contournements : alias Git ou `gh`, refspec à caractère générique, approbation de PR, appel direct de l'API par `curl` | mineur | Accepté (limite « commande obscurcie ») ; la parade est la protection de branche GitHub, à activer par le porteur |
| N7 | `check_tests.py --base <réf inexistante>` répondait « NON EXÉCUTÉ » avec le code 0 | mineur | **Corrigé** au LOT-01 : erreur avec le code 2 |
| N8 | Le `Makefile` n'était pas soumis à confirmation | mineur | **Corrigé** au LOT-01 : ajouté aux règles `ask` |

## 5. Constats importants de la revue indépendante du LOT-01

Revue menée par `qa-security-reviewer` : aucun constat bloquant, cinq importants. I-4 et I-5 ont été soumis au
porteur, qui a rendu les arbitrages AD-007 et AD-008. Une contre-vérification indépendante des cinq constats,
et une revue financière de la règle de périmètre, ont ensuite relevé les écarts notés « puis » ci-dessous.

| ID | Constat | Traitement | Tests |
|---|---|---|---|
| I-1 | Le contrôle « base de test dédiée » agissait après la remise à zéro de la base, et une configuration en cache annulait le réglage forcé de `phpunit.xml` | **Corrigé** : contrôle fait avant tout accès à la base ; une configuration en cache est refusée. Puis : un test protège l'ordre des deux opérations | `TestDatabaseGuardTest` |
| I-2 | L'installation documentée tournait en mode débogage et écoutait sur toutes les interfaces | **Corrigé** : conteneur toujours en mode production sans débogage, à l'écoute sur `127.0.0.1` par défaut. Puis : après une saisie de connexion mal formée, la page de connexion répondait encore par une erreur 500, de même qu'un changement de mot de passe mal formé ; corrigé | `SignInTest`, job `docker` de la CI |
| I-3 | Changer son mot de passe ne fermait pas les autres sessions | **Corrigé** : middleware natif `AuthenticateSession` | `SignInTest`, `AdminJournalTest` |
| I-4 | Deux accès indirects de l'administrateur (se rattacher à un foyer ; réinitialiser un mot de passe puis se connecter), sans trace | **Traité** selon AD-007 : journal, alerte, interdiction de modifier son propre foyer. Puis : l'alerte pouvait expirer sans avoir été vue (délai désormais compté depuis son premier affichage) ; les administrateurs lisaient toutes les lignes (retiré) ; un nom de foyer pouvait rendre une ligne ambiguë (refusé). Limites résiduelles en §3 | `AdminJournalTest` |
| I-5 | Le refus de défaire un virement révélait l'existence d'une ligne cachée | **Corrigé** selon AD-008 : classement par périmètre, virement visible de son seul auteur, réponses identiques que la contrepartie soit cachée, non suivie ou inconnue. Puis : lier une ligne modifiait sa date de mise à jour (corrigé) ; le verrou d'un virement confirmé se fiait à la copie de la ligne en mémoire (il relit la base) ; une ligne pouvait être créée déjà liée (refusé). Reste l'indice des identifiants séquentiels, en §3 | `TransferPrivacyTest`, `TransferTest` |

**Imports OFX multicomptes (2026-12-27).** Le fichier temporaire privé reste disponible pendant l'association des comptes ; seuls les identifiants masqués et le nombre de lignes sont présentés. Son empreinte est verrouillée, les destinations sont revérifiées dans le périmètre de l'utilisateur et les brouillons sont créés dans une transaction. Le fichier est effacé à la validation ou à l'annulation ; si la page est abandonnée, il relève du nettoyage ordinaire des fichiers temporaires Livewire.
