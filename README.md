# SimpleBudget

Application libre et auto-hébergée pour observer, comprendre et analyser ses finances personnelles réelles :
revenus, dépenses ligne par ligne, charges fixes, abonnements, santé, crédits, patrimoine, foyer.
Laravel et PostgreSQL ; utilisable avec de simples imports de fichiers bancaires.

**État : LOT-00 terminé (harnais de développement et analyse des projets de référence). L'application n'existe
pas encore** — voir [docs/ROADMAP.md](docs/ROADMAP.md).

## Démarrer

```bash
make bootstrap   # vérifie les outils, installe les hooks Git du dépôt
make ci          # contrôles statiques et autotests du harnais
```

Prérequis actuels : Git, make, Python 3. PHP, Composer, PostgreSQL et Docker seront requis à partir du LOT-01.

## Documentation

| Document | Contenu |
|---|---|
| [docs/REQUIREMENTS.md](docs/REQUIREMENTS.md) | Exigences |
| [docs/DECISIONS.md](docs/DECISIONS.md) | Décisions validées et décisions d'architecture |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Stratégie, pile technique, modèle |
| [docs/FINANCE.md](docs/FINANCE.md) | Invariants et règles financières |
| [docs/UPSTREAM.md](docs/UPSTREAM.md) | Projets de référence et réutilisation |
| [docs/SECURITY.md](docs/SECURITY.md) | Menaces, protections et limites |
| [docs/ROADMAP.md](docs/ROADMAP.md) | Lots et avancement |

Le développement est assisté par Claude Code : instructions dans [CLAUDE.md](CLAUDE.md), agents et skills dans
`.claude/`, protections et autotests dans `harness/`. Les contrôles (`make ci`) fonctionnent sans Claude Code.

## Licence

Le dépôt porte actuellement la licence [MIT](LICENSE) de son commit initial. Le passage à
AGPL-3.0-or-later est proposé (décision AD-005 de [docs/DECISIONS.md](docs/DECISIONS.md)) ; il est nécessaire
avant toute reprise de code de Firefly III. Composants tiers : [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
