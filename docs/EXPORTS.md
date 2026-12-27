# Exports CSV et JSON

Référence des fichiers qu'une personne connectée télécharge (REQ-24, DF-033, DF-016). Code : `app/Exports/`,
`app/Http/Controllers/ExportController.php`, `app/Finance/RegisterFilter.php` ; tests : `tests/Feature/Exports/`.
Tous les exemples sont synthétiques.

## Trois téléchargements

| Route (POST, sous `auth`) | Depuis | Fichier |
|---|---|---|
| `/exports/transactions`, `format=csv` | registre | `simplebudget-operations-AAAA-MM-JJ.csv` |
| `/exports/transactions`, `format=json` | registre | `simplebudget-operations-AAAA-MM-JJ.json` |
| `/exports/donnees` | page « Exports » (`GET /exports`) | `simplebudget-donnees-AAAA-MM-JJ.json` |

- **Lignes du registre** : celles des filtres en cours, toutes pages confondues, dans le tri de l'écran. Les filtres sont
  envoyés sous les noms de l'adresse du registre (`compte`, `du`, `au`, `min`, `max`, `type`, `categorie`, `fixe`,
  `exceptionnelle`, `futur`, `repartition`, `libelle`, `q`, `tri`, `sens`) et lus par la même définition que l'écran
  (`RegisterFilter`) : un filtre illisible est ignoré, ou ne liste rien, exactement comme à l'écran.
- **Lignes cochées** : champ `ids` (identifiants séparés par des virgules). Le fichier contient exactement les lignes
  cochées que la personne voit, dans le tri courant, quels que soient les filtres. Un identifiant mal formé, inconnu ou hors
  de portée est ignoré, sans différence observable. Au-delà de 400 000 caractères (environ 10 800 lignes), l'export est
  refusé avec un message : exporter alors les lignes filtrées.
- `format` inconnu ou absent : erreur de validation, aucun fichier.

## Règles communes

- **Confidentialité** : toute lecture passe par les modèles filtrés (`VisibleToCurrentUser`, INV-18). Un fichier contient ce
  que les écrans montrent au lecteur, et rien d'autre ; un administrateur n'a aucun droit supplémentaire. Une ressource liée
  (compte, catégorie, ligne) n'est nommée que si une requête filtrée l'a chargée : sinon `null` (cellule vide en CSV), sans
  identifiant ni compteur. Aucune clé étrangère brute n'est recopiée. D'un virement confirmé dont une ligne est invisible,
  le lecteur ne lit que la nature de sa ligne (entrée ou sortie de fonds), comme si l'autre ligne était inconnue (AD-008).
- **Personnes** : désignées par leur nom affiché. Aucun identifiant de connexion, mot de passe, jeton, donnée de double
  authentification ou de session n'est exporté.
- **Transport** : téléchargement direct, écrit en flux ; aucun fichier temporaire, aucune URL signée, rien n'est conservé sur
  le serveur. En-têtes : `Content-Disposition: attachment`, `Cache-Control: no-store, private`,
  `X-Content-Type-Options: nosniff`. Formulaire POST avec jeton CSRF ; compte désactivé ou mot de passe à changer : même
  traitement que les pages.
- **Lecture cohérente** : chaque fichier est écrit dans une seule transaction `REPEATABLE READ, READ ONLY`.
- **Montants** : centimes entiers en JSON (`*_cents`), décimal exact en CSV ; jamais de flottant. **Devise** : `EUR`
  partout (DF-014 : l'application n'a qu'une devise, aucune colonne ne la porte). **Dates** : `AAAA-MM-JJ` ; instants :
  ISO 8601 en UTC (`2026-06-15T10:00:00Z`).
- Ces fichiers ne se réimportent pas.
- **Nature** : c'est celle du registre, pour ce lecteur et l'ensemble des comptes qu'il voit (R-10), pas pour le
  sous-ensemble exporté. Un virement entre deux de ses comptes reste un virement interne dans l'export d'un seul des
  deux. Pour refaire les entrées et sorties de fonds d'un sous-ensemble de comptes, filtrer le registre par ces types.
- **Ligne datée dans le futur** (R-28) : une ligne datée après le jour de l'export — le jour civil de l'installation
  au moment du téléchargement — sort avec sa date, son montant et sa nature inchangés, et le fichier la signale :
  colonne `datee_dans_le_futur` en CSV, clé `future_dated` en JSON. C'est la mention « datée dans le futur · non
  comptée avant le … » du registre : aucun solde, total ni indicateur ne la compte avant son jour. L'information ne
  tient qu'à la date : une ligne supprimée et datée dans le futur sort `oui` dans les deux colonnes, alors que le
  registre, qui la montre comme supprimée, n'affiche pas cette mention pour elle. Un total refait
  depuis le fichier écarte ces lignes, comme les lignes supprimées. L'information vaut au jour de l'export : le
  jour venu, la même ligne compte, sans aucune écriture, et un nouvel export la dit effective. L'application refuse
  d'écrire une date future : seules des lignes déjà présentes sont concernées.
- **Envoi interrompu** : les fichiers sont envoyés en flux. Un envoi coupé (réseau, délai du reverse proxy) laisse un
  fichier incomplet, à ne pas utiliser : un JSON incomplet ne se lit pas ; pour un CSV, relancer l'export en cas de
  doute. Ce cas n'a pas été essayé.

## CSV du registre

UTF-8 avec BOM, séparateur `;`, fin de ligne CRLF, une ligne d'en-tête. Une cellule est entourée de guillemets lorsqu'elle
contient `;`, un guillemet, un retour à la ligne, une tabulation ou une espace ; un guillemet y est doublé.

| Colonne | Contenu |
|---|---|
| `identifiant` | identifiant de la ligne (UUID) |
| `date` | date de l'opération, `AAAA-MM-JJ` |
| `compte` | nom du compte |
| `libelle` | libellé actuel |
| `libelle_original` | libellé à la création de la ligne (première version de son historique, AD-011) |
| `montant` | signé, virgule décimale, deux décimales, sans séparateur de milliers ni symbole : `-1234,56` |
| `devise` | `EUR` |
| `categorie` | catégorie de premier niveau, vide si aucune ou si la nature n'en a pas (virement confirmé, ajustement) |
| `sous_categorie` | sous-catégorie, vide s'il n'y en a pas |
| `nature` | comme à l'écran : `Dépense`, `Revenu`, `Remboursement`, `Virement interne`, `Entrée de fonds`, `Sortie de fonds`, `Ajustement`, `Montant nul` |
| `charge_fixe` | `oui` ou `non` (ce que compte l'indicateur, R-20) |
| `exceptionnelle` | `oui` ou `non` (R-25) |
| `supprimee` | `oui` ou `non` ; les lignes supprimées ne sortent qu'avec le filtre « supprimées » |
| `datee_dans_le_futur` | `non` : ligne effective, datée du jour de l'export au plus tard ; `oui` : datée après ce jour, non comptée avant sa date (R-28) |

**Injection de formules** : une cellule de texte (`compte`, `libelle`, `libelle_original`, `categorie`, `sous_categorie`) qui
commence par `=`, `+`, `-`, `@`, une tabulation ou un retour chariot est préfixée d'une apostrophe (`League\Csv\EscapeFormula`).
Une cellule qui commence déjà par une apostrophe en reçoit une de plus, pour que la règle reste réversible. Les montants ne
sont jamais préfixés : un montant négatif reste un nombre. Le JSON contient toujours le texte exact.

```
identifiant;date;compte;libelle;libelle_original;montant;devise;categorie;sous_categorie;nature;charge_fixe;exceptionnelle;supprimee;datee_dans_le_futur
00000000-0000-4000-8000-000000000007;2026-01-08;"Compte chèques";"Panier du samedi";"Panier du samedi";-42,10;EUR;Alimentation;Courses;Dépense;oui;oui;non;non
00000000-0000-4000-8000-000000000001;2026-02-01;"Compte chèques";'=SOMME(A1:A9);'=SOMME(A1:A9);-10,00;EUR;;;Dépense;non;non;non;non
```

## JSON

UTF-8 sans BOM, accents et barres obliques non échappés, clés en anglais (`snake_case`), un enregistrement par ligne du
fichier. Enveloppe commune :

```json
{"format":"simplebudget-export","version":1,"scope":"transactions","exported_at":"2026-06-15T10:00:00Z",
"filters":{"type":"expense","sort":"date","direction":"desc"},
"transactions":[
{"id":"00000000-0000-4000-8000-000000000007","booked_on":"2026-01-08","future_dated":false,"account":{"id":"acc00000-0000-4000-8000-000000000001","name":"Compte chèques"},"label":"Panier du samedi","original_label":"Panier du samedi","amount_cents":-4210,"currency":"EUR","category":{"id":"ca700000-0000-4000-8000-000000000002","name":"Courses","parent":{"id":"ca700000-0000-4000-8000-000000000001","name":"Alimentation"}},"nature":"expense","fixed_charge":true,"exceptional":true,"deleted":false}
]
}
```

**Politique de version** : `version` n'augmente que pour un changement incompatible (clé retirée ou renommée, type ou sens
modifié). L'ajout d'une clé ou d'une collection ne change pas la version : un lecteur ignore les clés qu'il ne connaît pas.
C'est le cas de `future_dated`, ajoutée avant la première version stable ; de même, la colonne `datee_dans_le_futur` est
ajoutée en dernière position du CSV, sans déplacer les autres.

### Ligne (`transactions[]`, dans les deux fichiers)

| Clé | Type | Contenu |
|---|---|---|
| `id` | chaîne | identifiant de la ligne |
| `booked_on` | date | date de l'opération |
| `future_dated` | booléen | `false` : ligne effective, datée du jour de l'export au plus tard ; `true` : datée après ce jour, non comptée avant sa date (R-28) |
| `account` | `{id, name}` | compte de la ligne |
| `label`, `original_label` | chaîne, chaîne ou `null` | libellé actuel ; libellé à la création |
| `amount_cents` | entier | montant signé, en centimes |
| `currency` | chaîne | `EUR` |
| `category` | `{id, name, parent: {id, name} ou null}` ou `null` | catégorie que voit le lecteur ; `null` pour un virement confirmé ou un ajustement |
| `nature` | chaîne | `income`, `expense`, `internal_transfer`, `funds_in`, `funds_out`, `adjustment`, `nil` — pour ce lecteur |
| `fixed_charge`, `exceptional`, `deleted` | booléens | comme les colonnes CSV |

### `scope: "transactions"`

`filters` : les filtres reçus **et reconnus** — `account` (identifiants des comptes nommés que voit le lecteur), `from`,
`to`, `min_cents`, `max_cents`, `category` (`"none"`, un identifiant visible, ou `null`), `fixed`, `exceptional`, `future`,
`sharing`, `label`, `type`, `search` (le texte cherché dans le libellé ou, quand il se lit comme un montant, le montant
exact de l'opération, signe ignoré — comme dans le registre), puis toujours `sort` (`date`, `amount`, `label`) et
`direction` (`asc`, `desc`).
Pour des lignes cochées : `{"selection":true,"count":<lignes exportées>,"sort":…,"direction":…}` — jamais le nombre
d'identifiants reçus.

### `scope: "data"`

Tout ce que le lecteur peut consulter, par collections, dans cet ordre :

| Collection | Clés |
|---|---|
| `accounts` | `id`, `name`, `type` (`checking`, `savings`), `joint`, `holder` (nom), `available`, `opening_balance_cents`, `opening_balance_on`, `archived` |
| `categories` | `id`, `name`, `kind` (`expense`, `income`), `common`, `archived`, `parent` |
| `transactions` | les clés d'une ligne (supprimées comprises), plus `history[]` (`at`, `action` : `created`, `updated`, `deleted`, `restored` ; `by` ; `booked_on`, `account`, `label`, `amount_cents`, `category`, `category_source`, `fixed_charge`, `exceptional`), `health` (`payer`, `expected_cents`, `closed`, ou `null`) et `splits[]` (répartitions corrigées à la main : `id`, `shares[]` = `member`, `share` en centièmes de pour cent ; `created_at`, `created_by`, `removed_at`, `removed_by`) |
| `transfers` | virements déclarés par le lecteur : `id`, `confirmed`, `removed`, `transaction_ids` (ses lignes que le lecteur voit) |
| `reimbursements` | remboursements de santé dont le lecteur voit les deux lignes : `id`, `expense_id`, `refund_id`, `amount_cents`, `created_at`, `created_by`, `undone_at`, `undone_by` |
| `recurrences` | `id`, `account`, `name`, `label_key`, `amount_cents`, `frequency`, `state`, `fixed_charge`, `subscription`, `history[]` (`at`, `action`, `by`) |
| `alerts` | celles que liste leur page : `id`, `account`, `type`, `occurred_on`, `amount_cents`, `explanation` (texte de la page), `state`, `decided_at`, `decided_by`, `transaction_id`, `recurrence_id`, `category` |
| `loans` | `id`, `account`, `name`, `lender`, `principal_cents`, `started_on`, `rate_milli_percent`, `instalments`, `frequency`, `payment_cents`, `payment_given`, `insurance_cents`, `fees_cents`, `first_due_on`, `followed_from`, `ended_on`, `schedule[]` (`id`, `number`, `due_on`, `principal_cents`, `interest_cents`, `insurance_cents`, `fees_cents`, `balance_after_cents`, `source`, `payment_transaction_id`), `observations[]` (`id`, `observed_on`, `principal_cents`, `by`), `history[]` |
| `assets` | `id`, `name`, `type`, `common`, `followed_from`, `ended_on`, `valuations[]` (`id`, `valued_on`, `value_cents`), `history[]` |
| `split_keys` | clés du foyer du lecteur : `id`, `starts_on`, `reason`, `shares[]` (`member`, `share`), `decided_at`, `decided_by`, `replaced_at`, `replaced_by` |

## Ce qui n'est pas exporté

- Les imports (lots, lignes brutes, profils) et le journal d'administration : ils relèvent de la sauvegarde technique.
- Les comptes d'utilisateurs, les foyers et tout secret d'authentification.
- Les chiffres calculés (soldes, totaux, restes à payer, patrimoine net) : ils se recalculent à partir des données exportées.
- Les champs qu'aucun écran ne montre : auteurs et instants techniques internes, détail brut d'une alerte, code de
  nomenclature d'une catégorie, origine d'une récurrence.
- Tout ce que le lecteur ne voit pas : comptes privés d'autrui, autre ligne d'un virement, données d'un autre foyer.

Un export n'est pas une sauvegarde : la sauvegarde complète et sa restauration relèvent de l'administrateur du serveur.

**Retours de production (2026-12-27).** La provenance de catégorie `manual_isolated` distingue un choix manuel qui n'enseigne pas aux règles. Les abonnements confirmés ou arrêtés sont exportés avec `fixed_charge=true` même si leur ancien indicateur stocké était faux. La marque manuelle d'une transaction reste distincte et prioritaire.
