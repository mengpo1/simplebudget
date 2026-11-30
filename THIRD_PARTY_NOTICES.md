# Composants tiers

Provenance de tout code repris ou transposé depuis un autre projet. Une ligne par composant significatif ;
les dépendances installées par Composer ou npm sont décrites par leurs fichiers de verrouillage.

| Composant | Projet d'origine | Version / commit | Licence | Fichiers concernés | Modifications |
|---|---|---|---|---|---|
| Squelette d'application | laravel/laravel — © Taylor Otwell | 13.x (novembre 2026) | MIT | `artisan`, `bootstrap/`, `config/`, `public/index.php`, `public/.htaccess`, `phpunit.xml`, migrations `0001_01_01_*`, `tests/TestCase.php` | adaptés au projet (PostgreSQL, identifiant sans courriel, fichiers inutiles retirés) |
| Gabarits d'authentification | laravel/fortify — © Taylor Otwell | 1.44.0 | MIT | `config/fortify.php`, `app/Providers/FortifyServiceProvider.php`, `app/Actions/Fortify/UpdateUserPassword.php` | fonctions réduites au mot de passe et à la double authentification ; refus des comptes désactivés |

Aucun code de Firefly III, de Firefly III Data Importer ou d'Actual Budget n'a encore été repris.
Les fichiers ci-dessus viennent des gabarits officiels de Laravel, sous licence MIT, compatible avec
AGPL-3.0-or-later.
Les projets étudiés, leurs versions et leurs licences sont listés dans [docs/UPSTREAM.md](docs/UPSTREAM.md).
