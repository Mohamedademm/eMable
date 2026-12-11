# Contribuer à eMable

## Branches et commits
- `main` est protégée : tout changement passe par une branche `feat/…`, `fix/…` ou `chore/…` et une revue.
- Messages de commit au format *Conventional Commits* (`feat(identity): inscription avec vérification e-mail`).
- Pas de secret dans le dépôt : valeurs réelles dans `.env.local` (non suivi) ou `bin/console secrets:set`.

## Avant d'ouvrir une demande de fusion
```bash
composer qa   # validate --strict, style, lint Twig/YAML/conteneur, PHPStan niv. 8, deptrac, schéma, tests
```
La CI exécute les mêmes étapes, plus `composer audit` et les migrations sur une base PostgreSQL neuve.

## Règles de code
- Un module (`src/<Domaine>`) ne dépend que de `Shared` et des modules autorisés dans `deptrac.yaml`.
- Toute action métier est autorisée **côté serveur** par un Voter, testé en positif **et** en négatif.
- Toute donnée d'agence porte `organization_id` ; ajouter un test d'accès croisé entre deux organisations.
- Schéma uniquement via Doctrine Migrations (`make:migration`), jamais `schema:update` en partage.
- Aucun texte d'interface en dur : clés de traduction FR/AR/EN (`translations/`), RTL vérifié en arabe.
- Pas de style ni de script inline (CSP stricte) ; un script inline indispensable porte `nonce="{{ csp_nonce() }}"`.
- Adresses e-mail de test : domaine `example.test` uniquement.

## Définition de terminé
Voir [docs/PLAN.md §5](docs/PLAN.md). Un lot est clos par un verdict écrit dans `docs/verdicts/`.
