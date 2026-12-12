# eMable — plateforme immobilière numérique

Monolithe modulaire **Symfony 7.4 LTS** · **PHP 8.5** · **PostgreSQL 17** · Twig + Symfony UX + AssetMapper.
Référence fonctionnelle : *Cahier des charges eMable V2.0*. Plan de travail : [docs/PLAN.md](docs/PLAN.md).
Décisions : [docs/DECISIONS.md](docs/DECISIONS.md).

## Prérequis

- PHP 8.5 avec les extensions `intl`, `pdo_pgsql`, `gd`, `sodium`, `zip`
- Composer 2, Symfony CLI (facultatif), Docker Desktop

## Démarrage local

```bash
docker compose up -d                 # PostgreSQL 17 (127.0.0.1:5435) + Mailpit (http://127.0.0.1:8025)
composer install
php bin/console doctrine:migrations:migrate --no-interaction
symfony serve -d                     # ou : php -S 127.0.0.1:8000 -t public
```

Les valeurs de `.env` sont des valeurs de **développement** uniquement. Toute valeur réelle va dans
`.env.local` (non suivi) ou dans les secrets Symfony (`php bin/console secrets:set`).

**Production** : définir `TRUSTED_HOSTS` (regex des noms de domaine, ex. `^emable\.example$`), `APP_SECRET`, `DEFAULT_URI`
et `MAILER_DSN` dans l'environnement ; sans `TRUSTED_HOSTS` correct, toutes les requêtes sont refusées (protection anti Host-header poisoning).

## Démo

Données **fictives** (poste de développement uniquement, jamais en production) : 2 agences et des
comptes en `@example.test` (domaine réservé, RFC 2606 : aucune vraie boîte aux lettres).

```bash
# Vide puis remplit la base de DEV (audit_log est exclu de la purge : table append-only).
# Les référentiels (types de bien, équipements, géographie) sont rechargés par ReferenceDataFixtures :
# sans eux l'assistant d'annonce serait inutilisable.
php bin/console doctrine:fixtures:load --purge-exclusions=audit_log
```

Mot de passe de démo, commun à tous les comptes : `demo-only-not-a-real-password`
(ce n'est **pas** un secret ; ne jamais le réutiliser ailleurs).

| Compte | Rôle |
|--------|------|
| `admin@example.test` | `ROLE_ADMIN` : doit activer le MFA (TOTP) à la première connexion |
| `owner.alpha@example.test` / `manager.alpha@…` / `agent.alpha@…` / `assistant.alpha@…` | Agence Alpha (demo) |
| `owner.beta@example.test` / `manager.beta@…` | Agence Beta (demo) |
| `particulier@example.test` | Particulier, sans agence |

Les e-mails (vérification, invitations, réinitialisation) arrivent dans Mailpit : http://127.0.0.1:8025
(un worker Messenger doit tourner : `php bin/console messenger:consume async`).

Inscription : le formulaire ne demande que l'adresse e-mail. Le mot de passe est choisi **après** le clic sur le lien reçu par e-mail
(preuve de contrôle de l'adresse) ; le compte reste non vérifié, avec un mot de passe inutilisable, jusqu'à ce choix.
Pour essayer le parcours en local : s'inscrire sur `/fr/register`, ouvrir l'e-mail dans Mailpit, cliquer le lien, choisir un mot de passe.

## Qualité

```bash
composer qa        # cs + phpstan + deptrac + tests
composer cs:fix    # corrige le style
```

Les tests utilisent la base `emable_test` (`php bin/console doctrine:database:create --env=test`).

## Organisation du code

| Dossier | Domaine |
|---------|---------|
| `src/Shared` | Services transverses (santé, horloge, stockage, événements) |
| `src/Identity` | Comptes, organisations, permissions |
| `src/Property` | Biens, annonces, médias, workflow |
| `src/Search` | Recherche, favoris, alertes |
| `src/CRM` | Leads, visites, tâches |
| `src/Communication` | Messages, notifications, support |
| `src/Billing` | Plans, abonnements, paiements |
| `src/Cms` | Pages, articles, FAQ |
| `src/Admin` | Modération, paramètres, audit |
| `src/Controller` | Couche web (orchestration) |

Les frontières entre modules sont vérifiées par **deptrac** (`deptrac.yaml`).
