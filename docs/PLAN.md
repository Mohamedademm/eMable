# eMable — Plan de travail (Boss / Vortex)

> Source : *Cahier des charges eMable V2.0 (08/12/2026)*. Méthode : workflow Vortex en 5 phases
> (Planification → Exécution en équipe → Revue continue → Verdict Boss → Mémoire & livraison).
> Statut du document : **v1, 2026-12-08** — mis à jour à chaque fin de lot.

---

## 1. Décisions de cadrage (proposées par Boss, à confirmer par le commanditaire)

Le cahier liste 8 « décisions à confirmer avant le développement ». En attendant votre arbitrage,
Boss retient des **valeurs par défaut réversibles** pour ne pas bloquer le démarrage :

| # | Décision | Valeur par défaut retenue | Réversible ? |
|---|----------|---------------------------|--------------|
| D1 | Framework | **Symfony 7.4 LTS** (recommandation du cahier §8.1) | Oui (montée 8.x plus tard) |
| D2 | PHP | **8.5** (installé) — compatibilité vérifiée en CI au Lot 0 | Oui (8.4 en repli) |
| D3 | Base | **PostgreSQL 17** en Docker, projet Compose `emable`, port hôte **5435** (5432-5434 pris par d'autres projets), PostGIS **désactivé** au MVP | Oui |
| D4 | Front | **Twig + Symfony UX (Stimulus/Turbo) + AssetMapper** ; design system en **CSS natif à tokens** (variables CSS). Tailwind = option soumise à votre accord (binaire externe à télécharger, risque App Control) | Coûteux après le Lot 2 |
| D5 | Marché de lancement | **Tunisie** (gouvernorats → délégations → quartiers), devise **TND**, fuseau Africa/Tunis | Oui (modèle multi-pays dès le départ) |
| D6 | Langues | **FR (défaut) / AR (RTL réel) / EN** | Oui |
| D7 | Qui publie au MVP | Propriétaire, agent, agence ; modération obligatoire | Oui |
| D8 | Biens couverts | Vente, location longue durée, terrain, commercial ; saisonnier = SHOULD | Oui |
| D9 | Prestataires | E-mail : Symfony Mailer (Mailpit en local) ; carte : Leaflet + OpenStreetMap ; stockage : local (dev) / S3-compatible (prod) ; paiement : reporté V2 | Oui (abstractions) |
| D10 | Identifiants | UUID v7 (clés primaires) + référence publique lisible `EM-2026-000123` | Non (à figer au Lot 1) |
| D11 | Montants | Entier en **plus petite unité** (millimes : le TND a 3 décimales) + code devise ISO 4217 | Non (à figer au Lot 1) |
| D12 | Dépôt | Dépôt Git **dédié** dans `eMable/` (jamais celui du dossier personnel) ; PDF sources non suivis | Oui |

**Questions ouvertes pour vous** : modèle économique (V2), politique de conservation des données,
volumes cibles (trafic, annonces), budget d'hébergement, nom de domaine.

---

## 2. Architecture cible (rappel synthétique)

- **Monolithe modulaire** Symfony, un dossier par domaine : `src/Identity`, `src/Property`, `src/Search`,
  `src/CRM`, `src/Communication`, `src/Billing`, `src/Cms`, `src/Admin`, `src/Shared`.
- Règle : un module n'accède à un autre que par ses **services/interfaces publics** (vérifié par deptrac au Lot 0).
- **Multi-organisation dès le modèle** : toute donnée métier d'agence porte `organization_id` + filtre Doctrine + Voters.
- **Sécurité serveur d'abord** : chaque action passe par un Voter (propriété + permission atomique), jamais par le simple masquage UI.
- **Workflows Symfony** (component Workflow) pour Annonce, Lead, Rendez-vous — transitions = §5 du cahier.
- **API REST `/api/v1`** (DTO, jamais d'entités exposées), OpenAPI généré, erreurs RFC 9457.
- **Messenger** (transport Doctrine au départ, Redis plus tard) pour e-mails, miniatures, alertes ; failure transport.
- **Audit log** append-only pour toute action sensible.

---

## 3. Feuille de route par lots

Chaque lot = 1 itération Vortex complète (plan → exécution → revue → verdict Boss → mémoire).
Un lot n'est **terminé** que lorsque Boss a rendu un verdict PASS écrit (cf. Définition de terminé §5).

### Lot 0 — Socle technique *(en cours)*
| Tâche | Bot | Dépend de | Critères d'acceptation |
|------|-----|-----------|------------------------|
| 0.1 Squelette Symfony 7.4 webapp + Git + conventions (`README`, `.editorconfig`, `CONTRIBUTING`) | Dev | — | `symfony check:requirements` OK ; `bin/console about` affiche 7.4 |
| 0.2 Docker Compose `emable` : PostgreSQL 17 (5435) + Mailpit (1025/8025) ; `.env` sans secret, `.env.local` ignoré | Dev | 0.1 | `doctrine:database:create` + `doctrine:schema:validate` OK |
| 0.3 Qualité : PHPUnit, PHPStan, PHP-CS-Fixer, deptrac (frontières de modules) | Dev | 0.1 | `composer qa` vert |
| 0.4 CI GitHub Actions : tests, analyse, `composer audit`, `migrations:migrate` puis `schema:validate` sur Postgres de service | Dev | 0.3 | Workflow valide ; exécution réelle quand le dépôt distant existe |
| 0.5 Design system : tokens Light/Dark du cahier §7.2-7.3 (CSS natif), layout de base, bascule thème + langue, RTL | Design | 0.1 | Page de démo ; contraste AA vérifié ; `dir="rtl"` en AR ; rendu vérifié en **mobile 375 / tablette 768 / desktop 1280** |
| 0.6 Page d'accueil « coquille » + healthcheck `/health` | Dev | 0.2, 0.5 | Test fonctionnel qui vérifie le **corps JSON** (`db: ok`), pas seulement le 200 |

**Installations du Lot 0 (validées par Boss, paquets Packagist sous licence MIT)** : `symfony/webapp-pack`
(déjà installé), `phpstan/phpstan` + `phpstan/extension-installer` + `phpstan/phpstan-symfony` + `phpstan/phpstan-doctrine`,
`friendsofphp/php-cs-fixer`, `deptrac/deptrac` (dev). Images Docker : `postgres:17-alpine`, `axllent/mailpit`.
**Aucun binaire externe** (Tailwind reporté, soumis à votre accord). Agent unique pour `translations/` : **Design**.

### Lot 1 — Identité, organisations, permissions (MUST)
User, Organization, Membership, Invitation, Permission/Role ; inscription, vérification e-mail, connexion,
mot de passe oublié, fermeture de compte ; rate-limiter login ; Voters ; MFA (TOTP) pour admins ;
AuditLog. **Tests d'accès croisés inter-organisations obligatoires.**

### Lot 2 — Référentiels & catalogue immobilier (MUST)
Géographie (pays/gouvernorat/ville/quartier), types, équipements ; Property, Listing, PropertyMedia
(upload sécurisé, miniatures via Messenger), PriceHistory ; workflow d'annonce (Brouillon → … → Archivée) ;
assistant de création multi-étapes ; brouillon auto ; prévisualisation ; référence publique ;
**« Mes annonces » minimal** (statut, motif de refus, corriger puis resoumettre — §4.5, §13.2).

### Lot 3 — Modération & Back Office (MUST)
File de modération, accepter / rejeter avec motif / demander correction, notifications ; dashboard admin
(KPI §2.2) ; gestion utilisateurs, référentiels, paramètres ; consultation des audits ; feature flags.

### Lot 4 — Site public, recherche & SEO (MUST/SHOULD)
Accueil, catalogue grille/liste, filtres cumulables, tri, pagination, full-text PostgreSQL (tsvector + index GIN),
carte Leaflet clusterisée, fiche bien (galerie, carte, agent), annonces similaires, pages agences/villes,
sitemap, Open Graph, données structurées. **Bot SEO intervient ici, après Design/Dev.**

### Lot 5 — Espace client & demandes (MUST)
Favoris, listes, comparateur (3-4 biens), recherches sauvegardées + alertes, demande de contact/visite → Lead,
historique des demandes ; **« Demandes reçues » minimal** pour propriétaire / agent / agence (lire, changer
le statut ; accès croisés testés) — boucle complète du §15.1 « recevoir une demande et la traiter ».

### Lot 6 — Recette MVP & mise en préproduction
Plan de recette §13.2, tests e2e (Playwright), accessibilité WCAG 2.2 AA, charge (k6), sauvegarde/restauration
testée, pentest **hors production** (bac à sable), guides admin/utilisateur. → **Livraison V1 (MVP).**

### Versions suivantes (cahier §15)
- **V1.5** : espaces propriétaire/agent, CRM (pipeline, agenda, tâches), messagerie, tickets, import/export, rapports, score qualité annonces.
- **V2** : abonnements, paiements (webhooks signés idempotents), portail agence & équipes, analytics.
- **V3** : IA (recherche en langage naturel, aide rédaction, recommandations), PostGIS, visite virtuelle.
- **V4** : API partenaires, PWA/mobile, multi-pays/devises, marque blanche.

---

## 4. Organisation Vortex par lot

| Bot | Rôle sur eMable | Skills / outils |
|-----|-----------------|-----------------|
| **Boss** | Plan, découpage, verdict PASS/FAIL + ≥1 amélioration, veto installations | product-management, code-review, claude-security, strix/owasp (hors prod) |
| **Dev** | Symfony, Doctrine, API, tests, CI | Context7 (docs Symfony/Doctrine à jour), superpowers (TDD, verification), webapp-testing |
| **Design** | Design system, maquettes, accessibilité, RTL | frontend-design, design-skills, impeccable (texte seul), web-interface-guidelines |
| **SEO** | Lot 4 : technique, schema.org RealEstateListing, pages locales | searchfit-seo |
| **Marketing** | Textes d'interface, page d'accueil, lancement (Lot 6+) | copywriting, cro, launch |
| **Clients** | Guides utilisateur/admin, documents de recette (Lot 6) | pdf, docx |

Règles d'équipe : un agent par tâche avec **fichiers exclusifs** ; un seul agent édite les traductions
(`translations/`) ; celui qui écrit ne note jamais ; Boss relit chaque lot.

---

## 5. Définition de terminé (cahier §13.3 + règles Vortex)

1. Critères d'acceptation remplis et **tests automatisés** (unitaires + fonctionnels ; accès croisés pour tout ce qui touche aux données).
2. Permissions vérifiées côté serveur (Voter testé en positif ET négatif).
3. `composer qa` vert (tests, PHPStan, CS, deptrac) ; migrations Doctrine versionnées et `schema:validate` OK.
4. Preuve rejouée par Boss : corps de réponse vérifiés, pas seulement les codes HTTP ; pour un correctif, test rouge sans le correctif.
5. Écrans vérifiés en mobile (375), tablette (768) et desktop (1280), en FR et en AR (RTL).
6. Documentation à jour (README, décisions dans `docs/DECISIONS.md`).
7. Verdict Boss écrit dans `docs/verdicts/LOT-x.md`.

---

## 6. Risques principaux et parades

| Risque | Parade |
|--------|--------|
| Périmètre trop large | MVP limité aux Lots 0-6 ; tout le reste en V1.5+ |
| Fuite de données entre agences | `organization_id` partout + filtre Doctrine + tests d'accès croisés systématiques |
| PHP 8.5 trop récent pour une dépendance | CI vérifie ; repli PHP 8.4 documenté |
| Docker Desktop instable sur ce poste | Procédure de relance documentée ; alternative : PostgreSQL natif Windows |
| Annonces de mauvaise qualité | Validation stricte, score de complétude (V1.5), modération obligatoire |

---

## 7. Prochaine étape

Lot 0 lancé. À la fin du lot : verdict Boss, puis proposition du Lot 1 avec son plan détaillé.
