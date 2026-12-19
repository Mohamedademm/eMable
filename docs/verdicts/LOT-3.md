# Verdict Boss — Lot 3 (back-office, moderation, notifications) — 2026-12-18

**Verdict : PASS AVEC RESERVES** (Lot 4 debloque ; les reserves R1-R4 sont a traiter ou a arbitrer par le commanditaire).

## Methode et limites (honnetete)
- Revue independante par workflow wf_b3306439-917 : relecteurs code, UX, conformite au cahier, chacun avec 3 sceptiques par constat (survit si >= 2 ne refutent pas). La revue SECURITE a echoue le 2026-12-18 (limite d'usage de l'API) puis a ete REJOUEE le 2026-12-19 (meme workflow, reprise) : aucun constat critique ou high ; 5 constats survivants S1-S5 (ci-dessous). Revue statique : la base Docker s'etait arretee, plusieurs suites d'integration n'ont pas ete rejouees PAR ce relecteur (rejouees par moi : `composer qa` vert, 1319 tests). `claude-security` / pentest dynamique local : NON fait.
- Constats survivants non traites : voir listes ci-dessous ; aucun n'est critique.

## Constats corriges dans ce verdict (preuve : correctif retire -> rouge nomme -> restaure, `cmp` OK)
| Constat | Correctif | Test rouge sans correctif |
|---|---|---|
| F1 (high) annuler un lot pouvait ecraser un lot deja confirme (`cancel()` sans verrou) | `DelegationImportService::cancel` : transaction + `refresh(PESSIMISTIC_WRITE)` | `DelegationImportLocksTest::testCancelDoesNotOverwriteABatchConfirmedInTheMeantime` |
| F2 (medium) KPI delai faux pour les annonces renouvelees (`renew` absent du SQL) | `DashboardKpis` : `IN ('submit','resubmit','renew')` | `DashboardKpiTest::testRenewedListingDelayIsMeasuredFromTheRenewalNotTheOriginalSubmission` |
| UX-03 (medium) aucune deconnexion dans le back-office | formulaire POST + CSRF dans `admin/_layout/base.html.twig` | `AdminNavigationTest::testEveryAdminScreenOffersALogoutForm` |

Limite : pour F1 le test prouve le rechargement de l'etat (refresh) ; l'effet du verrou lui-meme n'est pas prouve par ce test.

## Mutations obligatoires (retrait du garde -> rouge -> restaure -> cmp)
| Garde | Rouge (tests) |
|---|---|
| AdminMfaGuard | `AdminMfaGuardTest::testAdminWithoutSecondFactorIsRedirectedOnEveryAdminRoute`, `::testRefusalIsAuditedOncePerRouteAndSession` |
| AdminPermissionGuard / matrice | `AdminAccessMatrixTest::testHandWrittenRoleMatrix`, `::testGenericMatrixFollowsTheHandWrittenTableThenTheDeclaredPermissions`, `::testWritingWithoutThePermissionOrWithABadCsrfTokenChangesNothing` |
| "pas sa propre annonce" | `ModerationServiceTest::testAModeratorCannotModerateHisOwnListing`, `::testTakeOverOfOwnListingIsRefusedToo` |
| Dernier SUPER_ADMIN | `UserAdminTest::testLastSuperAdminCannotBeSuspendedOrDemoted` |
| Version / prise en charge concurrente | `ModerationHardeningTest::testEveryActionOnAStaleVersionIsRefusedAndWritesNothing` (6 cas), `ModerationServiceTest::testStaleVersionDecisionIsRefused`, `ModerationScreenTest::testAStaleVersionIsRefusedWithAConflictMessageAndChangesNothing` |
| Chiffrement TOTP | `MfaEncryptSecretsCommandTest` (4 tests), `MfaTest` (4 tests dont enrolement + connexion 2 etapes) |
| Audit append-only (trigger) | **NON mute** : `AuditAppendOnlyTest` / `AuditLogImmutabilityTest` verts, mais le proprietaire de la table peut desactiver le trigger (F12, deja connu). |

## Reserves (a arbitrer)
- **R1** Pentest dynamique local (app lancee sur copie locale) : non fait. Constats securite : **S1** (medium) SUPPORT voit acteur et motif des actions `admin.user.*` sur la fiche compte sans `admin.audit.view` (choix de conception probable, A CONFIRMER ; si involontaire, masquer acteur/motif sans cette permission) ; **S2** (medium) audit append-only = trigger seul, role applicatif proprietaire de la table (REVOKE/role distinct a prevoir au deploiement) ; **S3** (low) `trusted_proxies` non configure (quotas par IP, throttling, IP d'audit faux derriere un proxy) ; **S4** (low) motifs libres copies dans l'audit immuable (donnee personnelle non purgeable ; politique de conservation absente) ; **S5** (low) l'import ecrase les noms de villes sans trace des anciennes valeurs. MFA, matrice de permissions et garde dernier SUPER_ADMIN relus : rien a signaler.
- **R2 (C1/UX-06, high)** Ecrans de consultation/edition des referentiels (types, equipements, regions, villes, quartiers, activer/desactiver) promis par L3-h : ABSENTS ; seul l'import des delegations existe.
- **R3 (C2, high)** Parametres et drapeaux editables et audites mais lus par aucun module : sans effet sur le produit.
- **R4 (C3-C5)** Politique de conservation de l'audit non appliquee ; KPI Engagement/Disponibilite/Satisfaction ni affiches ni declares indisponibles ; moderation « mettre en avant / archiver » (§4.8) absente.
- Autres constats (dettes) : F3 nommage des migrations 3000..3400 (tri apres tout horodatage reel), F4 `email_sent_at` = remis a la file Mailer, F5/F6 tests en partie tautologiques (matrice generique ; test de jeton par reflexion), F8 erreurs avalees sans journal, F9 SQL brut inter-modules, F10 purge d'apercus attribuee a l'acteur courant, F11/C9 code mort `queue()`/`intake()`, UX-01/02/04/05/07..16 (selecteur de langue sur page 422, erreur au champ de confirmation MFA, aria-describedby du journal, confirmations d'actions sensibles, notifications en UTC en dur, 429 minimale, e-mail MFA sans lien…), C6 le plan cite §4.6 au lieu de §4.8, C7 contournement du filtre d'organisation non centralise. F7 et F12 refutes/deja connus.
- Non verifie : rendu navigateur reel RTL/contrastes WCAG, lecteurs d'ecran, arabe par un natif, `trusted_proxies` en production, CI GitHub.
- Test `AdminAccessMatrixTest` : un echec unique non reproduit (302 au lieu de 403, run complet de 55 min) puis suite complete verte (1316 tests). Cause inconnue.

## Ameliorations proposees (jamais appliquees sans accord)
1. Rejouer la revue securite + pentest local des la reprise du quota.
2. Livrer les ecrans referentiels (R2) en debut de Lot 4 ou les retirer du perimetre par decision ecrite.
3. Brancher au moins 2 parametres/drapeaux reels (R3) pour que l'ecran serve a quelque chose.
4. Renforcer F5 : attendre un 200 explicite pour les roles autorises.
