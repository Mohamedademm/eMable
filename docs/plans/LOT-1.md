# Lot 1 — Identité, organisations, permissions (MUST)

> Cahier §3 (rôles, matrice), §4.4 (compte client), §6 (règles), §11.1 (authentification), §13.2 (recette).
> Prérequis : Lot 0 PASS (ou corrections bloquantes appliquées). Statut : **plan v1, 2026-12-08**.

## 1. Décisions figées dans ce lot

| # | Décision |
|---|----------|
| D10 | Clés primaires **UUID v7** (`symfony/uid`, type Doctrine `uuid`) ; référence publique lisible ajoutée au Lot 2 pour les annonces. |
| D11 | `Money` (value object, `src/Shared/Domain`) : montant entier en plus petite unité + devise ISO 4217 (TND = 3 décimales). Pas utilisé avant le Lot 2 mais figé et testé ici. |
| L1-a | **Permissions atomiques en code** (enum `Permission`, ex. `listing.create`, `listing.moderate`, `org.members.manage`) ; **rôles = ensembles de permissions** déclarés dans `RoleCatalog`. Rôles d'organisation stockés sur `Membership` (`owner`, `manager`, `agent`, `assistant`) ; rôles plateforme sur `User` (`ROLE_MODERATOR`, `ROLE_SUPPORT`, `ROLE_ADMIN`, `ROLE_SUPER_ADMIN`). Rôles éditables en base : reportés au Lot 3 si besoin réel. |
| L1-b | **Isolation multi-organisation** : interface `OrganizationOwned` + filtre SQL Doctrine activé par requête + Voters (double barrière). Tests d'accès croisés obligatoires. |
| L1-c | **Audit log append-only** : table `audit_log` protégée par trigger PostgreSQL (refus UPDATE/DELETE) ; écrit dans la même transaction que l'action. |
| L1-d | E-mails via Messenger (transport Doctrine, retry + failure transport) ; adresses de test en `@example.test` uniquement. |

## 2. Paquets à installer (audit Boss requis avant installation)

| Paquet | Version | Licence | Usage |
|--------|---------|---------|-------|
| `symfony/uid`, `symfony/rate-limiter`, `symfony/clock` | 7.4.* | MIT (officiel) | UUID, limitation de débit, horloge testable |
| `symfonycasts/verify-email-bundle` | **~1.18.0** (1.19.0 publiée le 07/12/2026 : délai de prudence) | MIT | Lien signé de vérification d'e-mail |
| `symfonycasts/reset-password-bundle` | ^1.26 | MIT | Réinitialisation sans énumération de comptes |
| `scheb/2fa-bundle` + `scheb/2fa-totp` + `scheb/2fa-backup-code` | ^8.9 | MIT | MFA TOTP obligatoire pour les admins |
| `doctrine/doctrine-fixtures-bundle` (dev) | ^4 | MIT | Données fictives de démo |

## 3. Tâches (fichiers exclusifs)

### 1.A — Domaine & sécurité (Dev) — *aucune dépendance*
Fichiers : `src/Shared/Domain/**`, `src/Shared/Infrastructure/{Doctrine,Audit,Clock}/**`, `src/Identity/**` (hors `Ui/`),
`migrations/`, `config/packages/{doctrine,security,rate_limiter,messenger,scheb_2fa}.yaml`, `tests/Unit/**`, `tests/Integration/**`.
- Entités : `User`, `Organization`, `Membership` (unique user+org), `Invitation` (jeton **haché**, expiration 7 j), `AuditLog`.
- `Permission` (enum), `RoleCatalog`, Voters : `OrganizationVoter`, `MembershipVoter`, `UserVoter`.
- Filtre Doctrine d'organisation + abonné qui l'active selon l'organisation active de la session.
- `AuditLogger` + trigger d'immuabilité (migration). Commande `app:user:create-admin` (mot de passe demandé de façon interactive, jamais en argument).
- Hachage `auto`, `login_throttling` (5 essais / 15 min par IP+identifiant), sessions : `cookie_secure: auto`, `cookie_samesite: lax`, `httponly`.
- **Critères** : `doctrine:schema:validate` OK ; tests unitaires des Voters (positif ET négatif), `RoleCatalog`, `Money` ; test d'intégration : UPDATE sur `audit_log` → exception PostgreSQL.

### 1.B — Parcours (Dev) — *dépend de 1.A*
Fichiers : `src/Identity/Ui/**` (contrôleurs, formulaires), `templates/identity/**` (gabarits fonctionnels avec les composants du styleguide), `templates/email/**`, `tests/Functional/Identity/**`, `src/DataFixtures/**`.
- Inscription → e-mail de vérification → connexion ; message identique que l'e-mail existe ou non.
- Mot de passe oublié / réinitialisation (sans énumération), changement d'e-mail (re-vérification), profil (langue, notifications), **fermeture de compte** (anonymisation + audit).
- MFA : activation TOTP + codes de secours ; **obligatoire** pour `ROLE_ADMIN`/`ROLE_SUPER_ADMIN` (accès admin bloqué sans MFA).
- Organisation : créer une agence (créateur = `owner`), inviter par e-mail, accepter, lister/changer le rôle/retirer un membre (impossible de retirer le dernier `owner`), sélecteur d'organisation active.
- Clés de traduction uniquement (aucun texte en dur) ; liste des clés remise à Design.
- **Critères (tests fonctionnels qui vérifient le contenu, pas seulement le code HTTP)** : parcours complet inscription→vérification→connexion ; 6ᵉ tentative de connexion bloquée ; reset sans énumération ; admin sans MFA refusé ; **un manager de l'agence A ne peut ni lire ni modifier les membres/invitations de l'agence B (403/404)** ; chaque action sensible crée une ligne d'audit ; CSRF actif sur tous les formulaires.

### 1.C — Finition UI & traductions (Design) — *dépend de 1.B*
Fichiers : `templates/identity/**`, `templates/email/**` (mise en forme), `assets/styles/**`, `translations/**` (seul éditeur).
- Pages d'authentification, compte, sécurité (MFA avec QR code), organisation/membres ; e-mails transactionnels FR/AR/EN.
- **Critères** : 0 clé manquante en fr/ar/en ; RTL réel ; contraste AA ; 375/768/1280 ; navigation clavier ; messages d'erreur reliés aux champs (`aria-describedby`).

### 1.D — Revue & verdict (Boss, workflow) — *dépend de 1.C*
Relecteurs indépendants (sécurité OWASP A01/A07, qualité du code, UX en direct, conformité) → 3 sceptiques par constat → verdict écrit `docs/verdicts/LOT-1.md`. Preuve par mutation sur au moins : Voter d'organisation, throttling, MFA admin.

## 4. Hors périmètre (lots suivants)
Connexion sociale/SSO, rôles éditables en base, CAPTCHA adaptatif (seulement si des abus sont mesurés), révocation de toutes les sessions (Lot 3, avec stockage de session en base), vérification d'identité des agences (Lot 3).

## 5. Résultat de l'audit Boss des paquets (2026-12-08)
Tous approuvés (MIT, aucun plugin/script, pas de télémétrie). Conditions appliquées : `spomky-labs/otphp:^11.5.2`
(failles corrigées en 11.5.2/11.6.0, pas de délai de prudence), fixtures en `--dev`, recettes Flex relues
(4 bundles + `reset_password.yaml`, `scheb_2fa.yaml`, `routes/scheb_2fa.yaml` : bénignes). `verify-email` épinglé
`~1.18.0`, réexamen de la 1.19 vers le 2026-12-21. **QR code TOTP** : aucun service externe ; au Lot 1, clé + lien
`otpauth://` à saisir/copier ; génération locale du QR (`endroid/qr-code`) soumise à un mini-audit séparé.
