# Lot 2 — Référentiels & catalogue immobilier (MUST)

> Cahier §4.3 (annonces), §4.5 (propriétaire, « Mes annonces »), §5.1 (cycle de vie), §6 (règles métier),
> §9.3-9.5 (modèle, index), §11.2 (uploads), §13.2. Prérequis : Lot 1 PASS. Statut : **plan v1, 2026-12-10**.

## 1. Décisions proposées (réversibles tant que le Lot 2 n'est pas clos)

| # | Décision |
|---|----------|
| L2-a | **Bien (`Property`) ≠ Annonce (`Listing`)** : un bien décrit l'objet (type, lieu, surface, pièces, équipements) ; une annonce porte l'opération (vente/location), le prix, le statut et l'historique. Un bien peut avoir plusieurs annonces (cahier §4.3), une seule **active** par type d'opération (contrainte unique partielle PostgreSQL). |
| L2-b | **Propriété** : `Property.owner` = `User` ; `Property.organization` = agence qui gère (nullable pour un particulier). Accès : propriétaire OU membres de l'agence avec permission. Le filtre d'organisation du Lot 1 ne doit **jamais** masquer ses propres biens à un particulier : test d'accès croisé particulier ↔ particulier ↔ agence obligatoire. |
| L2-c | **Cycle de vie** = composant Symfony **Workflow** (états/transitions du §5.1), gardes via Voters, chaque transition auditée + `ListingStatusHistory`. La **modération** (Lot 3) réutilise ces transitions ; au Lot 2 un service `ListingModerationService` (sans écran) les expose et sert aux tests. |
| L2-d | **Référence publique** `EM-AAAA-NNNNNN` via séquence PostgreSQL (jamais déduite de l'UUID). |
| L2-e | **Géographie** : `Country → Region (gouvernorat) → City (délégation/ville) → District (quartier)`, noms traduits FR/AR/EN en base. Données initiales : **24 gouvernorats** de Tunisie + quelques villes/quartiers de démo ; import complet des délégations au Lot 3 (admin). Coordonnées lat/lng décimales classiques ; **adresse précise masquable** (§6) ; PostGIS reste désactivé. |
| L2-f | **Prix** : `Money` du Lot 1 (millimes TND). Modes : `fixed`, `on_request`, `free` (explicite, §6). Location : période (`month`/`day`/`year`). Historique des prix dans `PriceHistory` (insertion à chaque changement). |
| L2-g | **Médias** : stockage derrière une interface `MediaStorage` (adaptateur local en dev ; S3 plus tard, sans nouveau paquet au Lot 2). Images JPEG/PNG/WebP, 8 Mo max, type réel contrôlé (`finfo`), nom aléatoire, **ré-encodage GD** (supprime EXIF/GPS), miniatures (Messenger), max 20 photos/annonce. Brouillons : médias servis seulement par un contrôleur qui vérifie le Voter ; annonces publiées : URL publiques mises en cache. |
| L2-h | **Détection de doublons** : empreinte (type + quartier + surface arrondie + prix) → avertissement et blocage de soumission si doublon exact chez le même propriétaire. |
| L2-i | Texte libre (titre/description) : **texte brut** échappé par Twig (pas de HTML riche au MVP) ; liens externes interdits (§5.4). |

## 2. Paquets

`symfony/workflow` 7.4.* (officiel, MIT) — **audit Boss avant installation**. Aucun autre : miniatures via GD (extension déjà activée), type MIME via `finfo`/`symfony/mime`.

## 3. Tâches (fichiers exclusifs)

### 2.0 Durcissement hérité du Lot 1 (Dev) — avant tout
Recommandations du verdict Lot 1 : hachage factice au login pour e-mail inconnu (oracle temporel), limiteur sur le mot de passe actuel (3 formulaires du compte), verrou du dernier owner + gestion `UniqueConstraintViolationException` au changement d'e-mail, IDs HTML dupliqués sur la page MFA, `/2fa` avec préfixe de langue, audit des connexions (succès/échec/blocage) et des refus MFA, fusion des 2 migrations Lot 1 (aucune prod). **Critères** : un test rouge-sans-correctif par point ; `composer qa` vert.

### 2.A Domaine catalogue (Dev) — après 2.0
Périmètre : `src/Property/{Domain,Application,Infrastructure}`, `src/Shared/Domain` (si besoin), `migrations/`, `config/packages/workflow.yaml`, `tests/Unit|Integration`.
Entités : `Country, Region, City, District` (+ traductions), `PropertyType, Amenity`, `Property, Listing, PropertyAmenity, PriceHistory, ListingStatusHistory`. Séquence de référence. Contraintes : prix/devise/mode cohérents, une annonce active par (bien, opération), index partiels « annonces publiées », index composites de recherche (ville, type, prix), colonne `search_vector` (tsvector) préparée pour le Lot 4. `ListingVoter`, permissions `listing.*` dans `RoleCatalog`. Workflow complet §5.1. Données initiales (migration de données ou fixtures de référence, **idempotentes**).
**Critères** : toute transition interdite lève une exception testée ; chaque transition écrit audit + historique ; un particulier ne lit/modifie jamais le bien d'un autre ; un manager d'agence A ne touche pas aux annonces de B ; annonces vendues/expirées exclues de la requête « disponibles ».

### 2.B Médias (Dev) — parallèle à 2.A après le domaine (dépend des entités)
Périmètre : `src/Property/Media/**`, `tests/**/Media`. Upload sécurisé (voir L2-g), `MediaStorage` + adaptateur local (hors `public/`), miniatures asynchrones, contrôleur de service des médias avec Voter, suppression sûre (fichier + ligne, transaction), ordre/image principale/légendes.
**Critères** : fichier PHP renommé `.jpg` refusé ; image > 8 Mo refusée ; EXIF GPS absent du fichier stocké (test sur un JPEG de test avec GPS) ; média d'un brouillon : 404/403 pour un tiers ; path traversal impossible.

### 2.C Parcours propriétaire (Dev) — après 2.A et 2.B
Périmètre : `src/Property/Ui/**`, `templates/property/**` (gabarits fonctionnels), `tests/Functional/Property/**`.
Assistant multi-étapes (transaction → type → localisation → caractéristiques → description → médias → contact), brouillon auto (Turbo/Stimulus, sans style inline), prévisualisation publique, duplication contrôlée, soumission avec contrôle d'exhaustivité et de doublons, **« Mes annonces »** (liste filtrable, statut, motif de refus, corriger puis resoumettre, archiver), sélecteur propriétaire/agence.
**Critères** : parcours complet testé (contenu des pages, pas seulement les codes) ; soumission d'une annonce incomplète refusée avec erreurs par champ ; resoumission après `needs_correction` ; accès croisés.

### 2.D UI & traductions (Design) — après 2.C
Périmètre : `templates/property/**`, `assets/**`, `translations/**` (seul éditeur). Assistant, galerie (téléversement multiple, réordonnancement clavier + souris, légendes), cartes d'annonce, badges de statut §5.1, états vides/erreurs/chargement, référentiels traduits FR/AR/EN, RTL réel, 375/768/1280, WCAG AA.

### 2.E Revue & verdict (Boss, workflow) — après 2.D
4 relecteurs indépendants (sécurité : uploads/IDOR/stored XSS ; code ; UX en direct avec téléversement réel ; conformité cahier §4.3/§5.1/§6) → 3 sceptiques par constat → verdict `docs/verdicts/LOT-2.md`, **mutations** obligatoires sur : transition interdite, contrôle du type MIME réel, Voter de bien.

## 4. Hors périmètre
Recherche/filtres publics et carte (Lot 4), écrans de modération (Lot 3 — le service existe), import/export (V1.5), score de qualité (V1.5), géolocalisation PostGIS (V3).
