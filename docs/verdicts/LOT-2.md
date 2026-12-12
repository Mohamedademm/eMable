# Verdict Boss - Lot 2 (referentiels et catalogue immobilier) - 2026-12-12

## Verdict : PASS CONDITIONNEL (3 corrections obligatoires avant fusion/Lot 3)

## Constat
Lot 2.0 (durcissement), 2.A (domaine, 14 etats), 2.B (medias), 2.C (parcours proprietaire), 2.D (UI/traductions) livres. symfony/workflow NON installe (pas d'accord humain) : le cycle de vie repose sur l'enum `ListingTransition` + `Listing::apply()` ; ecart assume avec le plan L2-c, a arbitrer par l'humain. Aucun paquet installe, composer.json/lock inchanges, aucun commit.

## Preuves (rejouees par Boss)
- `composer qa` avec le delai par defaut : **EXIT=1** (`The process "phpunit" exceeded the timeout of 300 seconds`, a 93/824 tests). Avec `COMPOSER_PROCESS_TIMEOUT=0` : phpstan 0 erreur, **824 tests, 9126 assertions, 1 saute, EXIT=0**, duree **12 min 57 s** (les rapports ne signalaient pas cette duree).
- (1) Transition interdite : garde d'etat de `Listing::apply` (src/Property/Domain/Listing.php:320-322) retiree : **225 rouges** `ListingLifecycleTest::testForbiddenTransitionThrowsAndLeavesTheListingUntouched@<etat> x <transition>` (un par paire interdite). Restaure, `cmp` identique.
- (2) Type MIME reel : ImageInspector.php:36 (liste blanche) neutralise : 7 rouges `ImageInspectorTest::testAFileWhoseRealTypeIsNotAnAllowedImageIsRefusedWhateverItsName` (HTML, SVG, executable, script PHP renomme .jpg, texte brut), `MediaUploadTest::testAPhpScriptRenamedJpgIsRefusedAndNothingIsStored`, `::testOtherHostileOrUnsupportedFilesAreRefused`. Recoupement type/en-tete (l.43-45) retire : rouge `ImageInspectorTest::testTheTypeAnnouncedByTheContentMustBeTheTypeOfTheImageHeader`. cmp identique. Reserve : sans la liste blanche, le recoupement et GD refusent encore ces fichiers (autre code d'erreur) : defense en profondeur, pas de faille.
- (3) Voter : verification du proprietaire retiree de `PropertyAccess::grants` (l.43) : 23 rouges en integration (`CrossAccessAndAvailabilityTest::testAnIndividualSeesOnlyHisOwnListings`, `::testNoUserEverReadsAnotherIndividualsOrAnotherAgencysListingThroughTheVoters`, `::testTheOrganizationFilterOfLot1NeverHidesAnIndividualsOwnListings`, `ListingPersistenceTest::testOnlyTheOwnerOrAnAuthorisedMemberChangesAProperty`, `PropertyAccessVotersTest::testAModeratorCannotEditAndSeesNoDraft`...) ; au niveau HTTP : `CrossAccessTest::testOtherPeopleNeverSeeNorTouchAnIndividualsListing`, `MediaControllerTest::testEveryoneElseGetsNotFoundForADraftPhotoNeverForbidden`, `::testAnUnknownPhotoAndAForbiddenPhotoAreIndistinguishable`, `::testAPhotoDisappearsAgainWhenItsListingIsWithdrawn` (+3). Verification d'adhesion affaiblie (l.48, `null !== $membership`) : rouge `PropertyAccessVotersTest::testAgencyPropertyMatrix`, `::testAgencyRolesOnAgencyListings`, `CrossAccessAndAvailabilityTest::testNoUserEverReads...`. cmp identique.
- (4) Une annonce active par (bien, operation) : `DROP INDEX uniq_listing_active_per_operation` sur emable_test : 3 rouges `ListingSchemaConstraintsTest::testOnlyOneActiveListingPerPropertyAndOperation`, `::testEveryActiveStatusHoldsTheSlotInTheDatabaseAndEveryFinalStatusReleasesIt`, `ListingPersistenceTest::testPartialAndCompositeIndexesExist`. Index recree, `pg_get_indexdef` identique (md5), ListingSchemaConstraintsTest vert (13).
- Relecture manuelle : seul `|raw` des gabarits = `templates/property/_icon.html.twig:25` sur une table de constantes (sans entree utilisateur) ; aucun style/script en ligne dans templates/property ; texte libre rendu echappe.

## Corrections obligatoires
1. `composer.json` (scripts/config) : `composer qa` sort 1 par defaut (timeout 300 s). Ajouter `"config": {"process-timeout": 0}` ou `Composer\Config::disableProcessTimeout` sur `qa`, ET ramener la suite a une duree raisonnable (12 min 57 s ; `CrossAccessTest` seul ~80 s ; paralleliser ou separer un groupe `slow`). Critere : `composer qa` sort 0 sans variable d'environnement.
2. `src/Property/Application/ListingTransitionService.php` + `ListingCompleteness` : la regle « au moins une photo » (cahier §6) n'existe que dans l'UI (`SubmissionCheck`). Activer `requireMedia` via `ListingMediaRepository::countFor()` dans le service ; test rouge sans correctif : soumission par le service d'une annonce sans photo refusee. A faire avant tout autre point d'entree (moderation Lot 3).
3. `docs/DECISIONS.md` + decision humaine : symfony/workflow (plan L2-c) installe ou abandonne explicitement. Tant que non tranche, le plan et le code divergent. (Non bloquant pour le code, bloquant pour la cloture du lot.)

## Corrections recommandees
- Migration Lot 2 : figer le SQL des referentiels au lieu d'appeler `ReferenceDataLoader` (2.A point 9).
- Fermeture de compte : evenement de domaine ecoute par Property (archiver, effacer contacts) ; politique de conservation RGPD (2.A point 3, 2.B point 6).
- Limitation des essais sur `/{locale}/2fa_check` (2.0, MAJEUR herite du Lot 2.0, non traite) : compter les FAILURE, fermer le jeton apres 5 echecs ; a faire avant production.
- `ext-fileinfo` desactivee dans php.ini : l'activer et declarer `ext-fileinfo` dans composer.json ; regler `upload_max_filesize`/`post_max_size` >= 8M ; commande console d'expiration + worker Messenger documentes.
- Cle de caches des blocages sur cache.app fichier : cache partage en multi-instance.

## Ameliorations proposees
1. Test de mutation automatise (Infection) limite a `Listing::apply`, `PropertyAccess`, `ImageInspector` en CI nocturne : les trois protections cles sont aujourd'hui prouvees a la main.
2. Test e2e Playwright minimal (envoi de 3 photos, reordonnancement clavier) pour couvrir les 4 controleurs Stimulus, aujourd'hui sans aucun test automatise.
3. Mutation recommandee : la liste blanche MIME est doublee par d'autres controles ; ajouter un test qui fixe le code d'erreur par couche pour eviter qu'une couche soit retiree sans rouge.

## Non prouve
Workflow Symfony (non installe) ; concurrence reelle sur deux processus (index unique, verrou optimiste, trigger) ; voie finfo (ext. non chargee par defaut : prouvee seulement avec `-d extension=fileinfo` par 2.B, non rejouee) ; Stimulus/Turbo dans un navigateur reel, Firefox/Safari, lecteur d'ecran ; miniatures avec un worker reel ; performance (EXPLAIN des index, photo 24 Mpx) ; claude-security et Strix non lances (relecture manuelle seulement) ; autres mutations des rapports (M4-M23 de 2.A/2.B/2.C) non rejouees, reprises sur declaration des agents ; APP_ENV=prod ; correctif des cibles tactiles arabes non remesure.

---

# Addendum (contre-verdict) - 2026-12-13

## Verdict : PASS (les 3 corrections obligatoires sont levees ; reserves listees)

## Constat
1. **`composer qa` sans variable d'environnement** : `process-timeout` = 0 dans composer.json ; EXIT=0, **841 tests, 9432 assertions**, ~9 min (cs, lint, phpstan niveau 8, deptrac, schema, phpunit). `composer.lock` resynchronise (`composer update --lock`, hash et plateforme seulement). Cause de la duree MESUREE : ~4 ms par aller-retour SQL vers PostgreSQL/Docker Desktop (200 `SELECT 1` = 807 ms) ; opcache CLI/JIT/APP_DEBUG=0 sans effet.
2. **Au moins une photo** : appliquee dans `ListingTransitionService` (donc pour tout appelant). Preuve rouge : `requireMedia` remis a false => `ListingTransitionServiceTest::testSubmittingWithoutAnyPhotoIsRefusedEvenWhenEverythingElseIsComplete` et `::testSubmittingAnIncompleteListingIsRefusedWithTheMissingFields` rouges ; restaure.
3. **`symfony/workflow`** : decision de ne PAS l'installer consignee (DECISIONS.md).
4. **2FA** : le constat « pas de limiteur » est faux : `login_throttling` s'applique aussi a l'authentificateur scheb (un limiteur dedie, ecrit puis retire, ne changeait rien). Test de non-regression rouge avec `max_attempts: 500` (`MfaTest::testSecondFactorAttemptsAreThrottledAndEvenTheRightCodeIsRefusedOnceBlocked`).
5. **Revue independante rejouee** (la precedente avait echoue sur erreurs reseau, comptees a tort comme PASS) : 4 relecteurs x 3 sceptiques (97 agents, aucun en erreur), retry sur echec. 23 constats confirmes 3/3 (0 critique, 7 majeurs ou assimiles), les autres refutes. Traites : fixtures qui videntles referentiels (`ReferenceDataFixturesTest`), cache `no-store` des miniatures de brouillon (`MediaControllerTest::testADraftThumbnailFallbackIsNeverStoredByAnyCache`), liens externes contournables (`ListingTest::testExternalLinksAreDetectedThroughShortenersInvisibleCharactersAndTheContactName`, `::testBidiControlsAreRefusedInSingleLineFieldsButArabicTextIsAccepted`), `expireDue` robuste a la concurrence (`ListingTransitionServiceTest::testExpiryRunSkipsAListingThatTurnsOutNotToBeExpirableAndKeepsGoing`, `::testExpiryRunStopsCleanlyWhenALostRaceClosesTheEntityManager`), « Mes annonces » sans N+1 (`MyListingsTest::testTheNumberOfSqlQueriesDoesNotGrowWithTheNumberOfListings`) et **bug reel** de memo des decisions du Voter partage entre utilisateurs (`MyListingsTest::testActionsOfferedDependOnTheRoleAndTheStatus`), confirmation des actions destructives (`MyListingsTest::testDestructiveActionsAskForConfirmationWithATranslatedMessage`), apercu aligne sur la photo principale, cadrage des miniatures, resume d'erreurs mobile (`WizardUiTest`).

## Non prouve / non verifie (honnetete)
- JS reel (confirm_controller, focus_error, resume d'erreurs) et rendu 375 px / RTL / mode sombre : NON verifies en navigateur ; seule la structure HTML est testee. Le CSS des miniatures a ete mesure dans Chrome sur une fixture (rouge 415x621 -> vert 415x311), pas sur la vraie page.
- `doctrine:fixtures:load` sur la base de dev reelle : reproduit en transaction sur la base de test seulement.
- Pas de test dynamique de charge (libjpeg/libwebp hors memory_limit), ni de concurrence reelle multi-processus.
- Refactor `SubmissionCheck` sans test rouge possible (comportement identique).

## Ameliorations proposees (non appliquees, accord humain requis)
1. Reportes au Lot 3 / backlog : ecran « plusieurs annonces par bien » (§4.3), actions du proprietaire sur annonce publiee (reserver, vendue/louee, renouveler), affichage des dates de publication, quotas/limiteurs d'ecriture du parcours proprietaire, purge des fichiers orphelins (miniature generee pendant une suppression), validation plausible des coordonnees, couplage Property -> Identity\Ui non detecte par deptrac, index redondants de la migration, atomicite des etapes de l'assistant (1 flush par service).
2. Base de test en tmpfs + execution parallele (une base par processus) pour ramener `composer qa` sous 3 min.
3. Tests Playwright e2e des controleurs Stimulus (comble la reserve ci-dessus).
