# Composants tiers

Provenance de tout code repris ou transposé depuis un autre projet. Une ligne par composant significatif ;
les dépendances installées par Composer ou npm sont décrites par leurs fichiers de verrouillage.

| Composant | Projet d'origine | Version / commit | Licence | Fichiers concernés | Modifications |
|---|---|---|---|---|---|
| Squelette d'application | laravel/laravel — © Taylor Otwell | 13.x (novembre 2026) | MIT | `artisan`, `bootstrap/`, `config/`, `public/index.php`, `public/.htaccess`, `phpunit.xml`, migrations `0001_01_01_*`, `tests/TestCase.php` | adaptés au projet (PostgreSQL, identifiant sans courriel, fichiers inutiles retirés) |
| Gabarits d'authentification | laravel/fortify — © Taylor Otwell | 1.44.0 | MIT | `config/fortify.php`, `app/Providers/FortifyServiceProvider.php`, `app/Actions/Fortify/UpdateUserPassword.php` | fonctions réduites au mot de passe et à la double authentification ; refus des comptes désactivés |

| Motifs de nettoyage des libellés bancaires français | actualbudget/actual — © Actual Budget contributors (James Long) | commit `cf7538085db35b860b7c5e16c996d6547c79da09` | MIT | `app/Categories/LabelKey.php` | transposés en PHP depuis `packages/sync-server/src/app-gocardless/banks/boursobank_bousfrppxxx.ts` et `fortuneo_ftnofrp1xxx.ts` : les préfixes de moyen de paiement (`CARTE`, `PRLV SEPA`, `VIR`, `VIR INST`, `ANN CARTE`, `AVOIR`, `RETRAIT DAB`, `ECH PRET`), les dates et les numéros de carte ; servent ici à former une clé de comparaison, non un nom de tiers ; complétés pour d'autres formes de libellés |
| Pictogrammes de l'interface et des maquettes de sa refonte | lucide-icons/lucide — © 2026 Lucide Icons and Contributors ; pictogrammes dérivés de Feather — © 2013-present Cole Bemis | paquet npm `lucide-static` 1.88.0, intégrité `sha512-/E43zb8yw9O9PKXZQjH9lxf/5Bqq5FhRgVx23y+b+WlHhLsMxjUMo6N59L6A18DVjBx31GRGek303JI4Ia+/2A==` | ISC ; MIT pour les seize pictogrammes dérivés de Feather (`arrow-down`, `arrow-up`, `check`, `chevron-down`, `chevron-left`, `chevron-right`, `download`, `info`, `lock`, `log-out`, `plus`, `search`, `upload`, `x`, et `ellipsis` et `triangle-alert`, nommés `more-horizontal` et `alert-triangle` dans le texte de licence) | `docs/design/maquettes/*.html` : 29 pictogrammes en SVG dans les pages ; `resources/views/components/icon.blade.php` : les 34 pictogrammes de l'application — 26 de ceux des maquettes, trois autres du même paquet depuis UX-02 (`list-checks`, `log-out`, `settings`) et cinq depuis la réception de UX-08 (`archive`, `eye`, `shield-off`, `user-check`, `user-x`, sous licence ISC seule) ; `public/css/app.css` : le tracé de `chevron-down`, en image de fond des listes déroulantes ; listes dans `docs/DESIGN.md` §5.3 ; texte des deux licences dans `docs/design/maquettes/LUCIDE-LICENSE.txt` | tracés copiés sans modification ; la balise `<svg>` qui les enveloppe est réécrite (classe, `viewBox`, `aria-hidden`), les attributs de trait étant donnés par la feuille de style ; dans l'application, un seul composant Blade écrit cette balise, et la feuille de style celle du chevron des listes |

Hors la transposition des motifs de nettoyage des libellés, aucun code de Firefly III, de Firefly III Data Importer ou d'Actual Budget n'a été repris. Le rapprochement
des relevés (`app/Imports/Matcher.php`) s'inspire des principes de celui d'Actual Budget
(`packages/loot-core/src/server/accounts/sync.ts`, commit `cf7538085db35b860b7c5e16c996d6547c79da09`, licence MIT,
© Actual Budget contributors) — l'identifiant bancaire d'abord, puis le montant à sept jours près, une
transaction prise une seule fois — et a été écrit pour ce projet, avec des règles différentes
(`docs/FINANCE.md` R-15) ; les lecteurs CSV et OFX (`app/Imports/`) ont été écrits sans reprise, puis comparés
aux parseurs d'Actual Budget et de Data Importer (`docs/UPSTREAM.md` §6). La lecture des CSV repose sur la
bibliothèque `league/csv` (MIT, © Ignace Nyamagana Butera), installée par Composer.
Les essais manuels en navigateur (`tests/browser`) utilisent deux dépendances de développement installées par
npm, versions verrouillées dans `tests/browser/package-lock.json` : Playwright 1.63.0 (Apache-2.0, © Microsoft
Corporation) et axe-core 4.14.1 (MPL-2.0, © Deque Systems). Aucun de leurs fichiers n'est copié dans le dépôt ni
livré avec l'application ; `axe-core` est injecté dans la page essayée par le script de mesure, pendant l'essai.
La détection des dépenses récurrentes (`app/Recurring/Patterns.php`, `app/Recurring/Detector.php`) s'inspire des
principes de la recherche d'échéances d'Actual Budget (`packages/loot-core/src/server/schedules/find-schedules.ts`,
même commit, licence MIT, © Actual Budget contributors) — paiements groupés par libellé, virements exclus, plusieurs
paiements de suite, montants tolérés à 7,5 % près, résultat proposé à l'utilisateur — et a été écrite pour ce
projet, sans reprise de code, avec des règles différentes (`docs/FINANCE.md` R-22 ; `docs/UPSTREAM.md` §8).
Les fichiers ci-dessus viennent des gabarits officiels de Laravel, sous licence MIT, compatible avec
AGPL-3.0-or-later.
Les projets étudiés, leurs versions et leurs licences sont listés dans [docs/UPSTREAM.md](docs/UPSTREAM.md).
