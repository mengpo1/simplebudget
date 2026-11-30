---
name: import-check
description: Valide les imports de fichiers et les connecteurs bancaires (parsing, normalisation, doublons, rapprochement, reprises, annulation) sur données synthétiques et API simulées. N'autorise jamais un accès bancaire réel.
argument-hint: [format ou connecteur visé]
---

Périmètre : $ARGUMENTS

## Quand l'utiliser
Après tout changement d'un parseur, d'un profil d'import, du moteur commun ou d'un connecteur bancaire.

## Prérequis
Jeux de fichiers synthétiques dans `tests/fixtures/` ; réponses bancaires simulées (`Http::fake`).
Ce skill ne donne aucune autorisation d'appeler une banque ou un agrégateur réel.

## Procédure
1. Parsing : encodage, séparateur, dates, décimales françaises, colonnes débit/crédit, montants signés, fichiers malformés.
2. Idempotence : importer deux fois le même fichier ne crée aucun doublon ; périodes chevauchantes.
3. Doublons : deux opérations identiques légitimes restent deux opérations ; correspondances certaines,
   probables et ambiguës distinguées.
4. Fichier puis API : une opération importée par fichier puis reçue par API n'est comptée qu'une fois.
5. Robustesse : interruption en cours d'import, reprise, imports concurrents, annulation contrôlée.
6. Connecteurs (simulés) : HTTP 422 `date_to` sans `date_from`, 500, 504, pagination interrompue,
   import partiel, relance après échec, consentement expiré, chevauchement de périodes.
7. Vérifie qu'aucun test ne peut sortir sur le réseau (`Http::preventStrayRequests()`).

## Commandes
Tests d'import du projet (`make test-import` dès qu'elle existe) · `make check`

## Livrables
Résultat par scénario (réussi / échoué / non exécuté) avec la sortie des tests ; écarts et cas non couverts.
Statut de chaque banque : `simulé`, `compatibilité annoncée` ou `vérifié réellement` — jamais confondus.

## Réussite
Tous les scénarios applicables sont exécutés et réussis ; totaux entrées/sorties et soldes cohérents.

## Arrêt
Tout besoin de données ou d'accès bancaires réels : arrêt et demande d'accord explicite du porteur.
