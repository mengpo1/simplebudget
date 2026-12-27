# Retours de production — 27 décembre 2026

Mandat : quatre corrections demandées par le porteur ; commit, branche dédiée et PR brouillon autorisés, fusion et déploiement exclus.

- Classement isolé par défaut dans le registre, y compris la sélection. Les choix isolés sont conservés comme tels, sans enseigner ; l’apprentissage explicite est annoncé avant validation. Les choix par groupes conservent leurs effets. Les choix anciens gardent leur provenance : aucune reconstruction automatique des classifications antérieures. Si un ancien choix enseignant est remplacé par un choix isolé, les opérations déjà apprises ne changent pas à cet instant ; un recalcul automatique ultérieur peut les réévaluer. La saisie avec catégorie garde son annonce existante.
- OFX : un fichier multicomptes est transmis seul ; chaque relevé complet est présenté avec un identifiant masqué, son type et son nombre de lignes. Les destinations doivent être distinctes, accessibles et en service ; un relevé peut être ignoré. Une prévisualisation et une confirmation existantes par compte. Aucun accès bancaire réel ; uniquement des données synthétiques. Limites : euros uniquement, fichier de 5 Mo au plus, 20 relevés au plus et limite existante du nombre total d’opérations. Les fichiers malformés ou les syntaxes/types non pris en charge sont refusés.
- Abonnement inclus dans les charges fixes, une seule fois par paiement. Les marques explicites par opération gardent leur priorité (R-23). Les abonnements historiques sont reconnus sans migration destructive de leurs flags ; « Les deux » disparaît de l’interface. Les anciennes marques et l'historique ne sont pas effacés.
- Catégories : accès au registre sur toutes les dates accessibles ; Analyses : nom lié à la période étudiée, les montants restent liés à leurs périodes respectives. Sur l’accueil le lien existant est explicité.

## Réception à effectuer

1. Deux opérations identiques : classer l’une seule, constater l’autre non modifiée ; recommencer pour une sélection ; activer volontairement l’apprentissage et vérifier l’annonce, puis sa désactivation.
2. Télécharger un OFX synthétique multicomptes : vérifier les comptes, ignorer un relevé, prévisualiser séparément, réimporter sans doublon. Vérifier le refus d'une destination privée inaccessible et d’un fichier incomplet.
3. Confirmer un abonnement : contrôler les charges fixes et le reste à vivre avant/après, sans modification du montant des opérations ; vérifier arrêt du suivi et marque manuelle.
4. Suivre une catégorie depuis Catégories, Accueil et Analyses : vérifier le périmètre, les périodes et les sommes.

## Vérification et limites

L’environnement de travail ne dispose pas de PHP, Composer, Docker ni PostgreSQL. Les tests applicatifs, le lint PHP et les navigateurs n’y ont pas été exécutés. La CI GitHub et la réception du porteur sont requises. Une sauvegarde de la base est requise avant la migration de provenance ; le retour à l’ancien code après création de choix isolés nécessite une restauration compatible (la migration inverse refuse de transformer ces choix en apprentissage implicite).

Deux revues indépendantes de code ont été réalisées (finances et qualité/sécurité) : leurs remarques de priorité ont été prises en compte ; aucun test PHP n'a pu être reproduit. Les contrôles Python du diff, des secrets et des assertions négatives ne remplacent pas la CI.
