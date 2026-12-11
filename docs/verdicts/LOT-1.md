# Verdict Boss - Lot 1 (Identite : comptes, agences, roles, MFA, audit)

Date : 2026-12-10. Auteur : Boss. Rien n'a ete corrige ni committe ; ce fichier est le seul cree. Verdict non applique sans l'accord de l'humain.

## Constat
1.A (domaine, Voters, filtre, audit, migrations), 1.B (controleurs, formulaires, MFA, fixtures, tests fonctionnels), 1.C (templates, CSS, traductions fr/ar/en, e-mails) livres. Controles automatiques des 3 taches : pass. 4 relecteurs (securite, code, ux-live, conformite) : findings confirmes/refutes par vote 2/3.

## Preuves (rejouees par Boss)
- `composer qa` : EXIT=0, `OK (218 tests, 957 assertions)` (validate, cs, lint, PHPStan 8, deptrac, schema, PHPUnit).
- `phpunit tests/Functional/Identity/LoginTest.php` x5 en serie : 5/5 `OK (6 tests, 46 assertions)`. L'echec signale par 2 relecteurs n'est PAS reproductible en serie ; il l'est quand plusieurs processus phpunit tournent en parallele (cache fichier `cache.rate_limiter`/`cache.app` et base `emable_test` partages, `IdentityWebTestCase::setUp` les vide). Requalifie : blocker -> major (isolation de test), pas de defaut de production (voir M2).
- Mutations (changement applique, tests rejoues, original restaure, `cmp` identique pour les 3) :
  - M1 Voter d'organisation (`OrganizationVoter.php:56`, `return true` avant la recherche d'adhesion) : rouge = `OrganizationVoterTest::testManagerOfACannotReadOrManageAgencyB`, `::testOrganizationOwnedSubjectUsesItsOwnOrganization`, `::testRoleWithoutPermissionIsDenied`, `::testPlatformSupportGetsReadOnlyAccess`, `::testSuperAdminHasNoImplicitWriteAccessToAgencies`, `Integration\Identity\CrossOrganizationAccessTest::testManagerOfAIsDeniedEverythingInB`, `Functional\Identity\OrganizationTest::testAgentCannotInvite`. Les tests fonctionnels croises restent verts car le controleur renvoie 404 avant le Voter (defense en profondeur, voulu).
  - M2 `login_throttling` commente (`security.yaml:35-37`) : rouge = `LoginTest::testSixthAttemptIsBlockedEvenWithTheRightPassword`. Le blocage existe donc bien en production ; le test detecte son absence.
  - M3 `MfaEnforcementSubscriber.php:53` neutralise : rouge = `MfaTest::testAdminWithoutMfaIsForcedToEnrollAndCannotReachAdmin`, `MfaTest::testEnrollmentThenTwoStepLoginWithComputedTotpCode`, `DemoFixturesTest::testDemoAdminMustEnrollMfaFirst`.
  Aucun test reste vert sans sa protection : pas de bloquant sur ce point.

## Verdict : FAIL (corrections obligatoires avant fusion/livraison)
Raisons : 2 majors de securite confirmes 3/3 et la documentation de decisions manquante (DoD). La base technique est solide (qa vert, mutations rouges, IDOR inter-agences, MFA, jetons et CSRF sains selon la relecture).

## Corrections obligatoires
1. `config/packages/framework.yaml` (+ `.env`, `src/Identity/Ui/Controller/ResetPasswordController.php:160`, `RegistrationController.php:179`, `AccountController.php:143`, `OrganizationController.php:236`) : injection d'en-tete Host dans les liens e-mail (jeton de reset vole, prouve par SecHostTest). Definir `trusted_hosts` (via variable d'env) et/ou construire les URL d'e-mail sur un hote configure ; test : Host forge => 400 ou lien sur l'hote configure.
2. `src/Identity/Ui/Controller/RegistrationController.php:136-179` : pre-detournement de compte (l'attaquant garde son mot de passe sur un compte non verifie, valide ensuite par la victime). Remplacer le hash d'un compte non verifie par celui du nouveau formulaire (reponse identique) ou purger ; test : inscription A, inscription B meme e-mail, verification, connexion avec le mot de passe A doit echouer.
3. `docs/DECISIONS.md` : consigner D10, D11, L1-a a L1-d, MFA sans QR code (cle + lien otpauth), `otphp ^11.5.2`, `verify-email ~1.18.0` (reexamen 2026-12-21), roles editables reportes au Lot 3, limite RGPD de l'audit (IP/user_id conserves, invitations non anonymisees).
4. `tests/Functional/Identity/IdentityWebTestCase.php` : isoler le test de throttling (pools `cache.adapter.array` en `when@test` ou TEST_TOKEN par processus) pour que `composer qa` soit fiable ; documenter que la suite ne se lance pas en parallele sur le meme `var/cache/test`.

## Corrections recommandees
- Oracle temporel au login (hachage factice pour e-mail inconnu), arguable car comportement par defaut Symfony et limite par throttling ; a traiter avant la mise en production, mesure avec un hasher de production.
- Limiteur sur le mot de passe actuel (`CurrentPassword`, 3 formulaires du compte).
- Verrou sur le dernier owner et capture de `UniqueConstraintViolationException` dans `AccountController::verifyEmailChange()`.
- Test de parite des cles fr/ar/en dans `qa` (`debug:translation --only-missing`), a severite minor.
- IDs HTML dupliques sur la page securite MFA (`MfaController::codeForm`, noms de formulaires distincts) ; masquer "Desactiver" tant que la MFA est en cours de configuration.
- Page `/2fa` sans prefixe de langue (retombe en fr/ltr pour ar et en).
- Audit des connexions (succes/echec/blocage) et des refus MFA admin ; role applicatif PostgreSQL distinct (non superuser, sans droit de desactiver le trigger) en production ; messages d'invitation hors connexion ; retour utilisateur si limite d'inscription atteinte.
- Violations CSP lors des navigations Turbo : 2 relecteurs sur 3 les attribuent a la barre de debogage Symfony (dev) ; a reverifier en `APP_ENV=prod` avant de clore.

## Ameliorations proposees
- Fusionner les 2 migrations Lot 1 avant le premier commit.
- Chiffrer le secret TOTP au repos (sodium + secret Symfony) au Lot 3.
- Store partage (Redis/Doctrine) pour limiteurs et `code_reuse_cache` si plusieurs instances.
- Surcharger les messages fr/en de scheb pour un ton coherent.

## Refutes (non retenus)
MFA obligatoire seulement pour admin (conforme au plan) ; boutons "Annuler l'invitation" (nom accessible present via `visually-hidden`) ; cases 20 px (label 44 px) et lien "Changer d'agence".

## Non prouve / reste a faire
Mesure HTTP des temps de reponse ; Safari/Firefox, lecteur d'ecran, clients mail reels ; concurrence (dernier owner) ; `APP_SECRET` en production ; invalidation des autres sessions apres changement de mot de passe ; scan claude-security complet et Strix (hors production, sur autorisation) non lances ; design-critique independant non realise (1.C s'est auto-revu). Context7 non utilise par 1.A/1.B/1.C. Rejouer `composer qa` et les 3 mutations apres les corrections 1 a 4.

## Contre-verdict (2026-12-10)

### Constat et preuves (rejouees par Boss)
- `composer qa` : exit 0, OK (222 tests, 984 assertions).
- Mutation 1 (ligne `trusted_hosts` retiree de `framework.yaml`) : rouge `AccountTakeoverProtectionTest::testForgedHostHeaderIsRefusedAndNoResetLinkPointsToIt` (200 au lieu de 400). Restaure, `cmp` identique.
- Mutation 2 (`$existing->setPassword($hash)` retire) : rouge `AccountTakeoverProtectionTest::testAttackerCannotPreSetThePasswordOfAnUnverifiedAccount`. Restaure, `cmp` identique, 4 tests verts (27 assertions).
- trusted_hosts, sonde noyau (`/health`) : localhost, 127.0.0.1, LOCALHOST = 200 ; `[::1]`, `app`, `emable-app:8080`, `localhost.evil.test`, `evil.test` = 400. La regex par defaut est ancree, point echappe, sans contournement par sous-domaine ni par port ; echec ferme si `TRUSTED_HOSTS` est oublie en production.
- Variantes du Host : 4 `generateUrl(ABSOLUTE_URL)` + lien signe de verification + bundle reset-password, tous derives de l'hote de la requete, donc couverts. `default_uri` ne sert qu'en CLI. Aucune `url()` dans `templates/email`, aucune redirection construite depuis une entree utilisateur. Pas de `trusted_proxies` : X-Forwarded-Host ignore.

### Verdict : PASS CONDITIONNEL
Les 4 corrections sont conformes a ce qui etait demande ; D10/D11/L1-a..d sont dans `DECISIONS.md`. Reserve bloquante pour la production, pas pour la fusion du Lot 1.

### Risque residuel R1 (major, PROUVE) : pre-detournement dans l'ordre inverse
Ma correction 2 etait incomplete. Un test jetable (supprime) a montre : la victime s'inscrit (mot de passe V) et recoit son lien ; l'attaquant s'inscrit ensuite avec le meme e-mail (mot de passe A, remplace V) ; la victime clique son lien, toujours valide. Resultat : `VICTIM_PW_WORKS=false`, `ATTACKER_PW_WORKS=true`. Le compte est verifie, a l'attaquant, et la victime est verrouillee (le reset la depannerait). Limite : 5 inscriptions/h/IP, contournable avec plusieurs IP. Le lien signe ne depend que de l'id et de l'e-mail, pas du mot de passe.

### Autres restes
- `/health` est refuse (400) pour toute sonde interne (nom de conteneur, IP, `[::1]`). Il n'y a pas de service applicatif dans `compose.yaml` aujourd'hui, mais il faudra inclure le nom de la sonde dans `TRUSTED_HOSTS`. Idem pour un dev en LAN.
- `.env` committe garde `localhost` par defaut : bon (echec ferme), mais documenter le controle de demarrage.

### Ameliorations proposees
1. Lier le lien de verification au hash du mot de passe (parametre signe, par exemple `hash('sha256', $user->getPassword())`) : tout changement de mot de passe invalide les liens deja envoyes. Test : V s'inscrit, A s'inscrit, le lien de V est refuse.
2. Ou ne jamais ecraser le mot de passe ; l'imposer a la verification.
3. Ajouter `/health` aux hotes de test et `[::1]` dans le defaut dev.

### Non prouve
Comportement derriere un vrai proxy/CDN ; `TRUSTED_HOSTS` reel en production ; invalidation des sessions de l'attaquant apres reset ; concurrence d'inscriptions simultanees.
