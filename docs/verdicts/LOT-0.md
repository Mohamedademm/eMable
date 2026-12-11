# Verdict Boss - Lot 0 (socle eMable)

Date : 2026-12-08. Auteur : Boss. Statut : **FAIL**. Ce verdict ne s'applique qu'avec l'accord du proprietaire.

## 1. Constat

Le Lot 0 a ete livre par les agents Dev et Design : squelette Symfony 7.4, Docker, QA, CI, design system, /health.
Quatre relecteurs independants l'ont revu en lecture seule : securite, code, ux-live (Playwright) et conformite. Chaque constat a ensuite ete soumis a 3 sceptiques, et il fallait 2 voix sur 3 pour le confirmer.

Ce qui fonctionne :
- le routage FR/AR/EN et le RTL ;
- le theme clair/sombre sans flash ;
- l'accessibilite clavier ;
- le contraste AA mesure ;
- le responsive a 375, 768 et 1280 ;
- /health, sans fuite de details ;
- `composer audit` propre.

Le lot n'est pourtant pas termine. La CI echouerait des sa premiere etape, le critere `schema:validate` echoue, et une partie de la Definition de termine n'est pas tenue.

## 2. Preuves (rejouees par Boss le 2026-12-08)

| Commande | Resultat |
|---|---|
| `composer qa` | exit 0, `OK (3 tests, 6 assertions)` |
| `composer validate --strict` | **exit 2** (`name` et `description` manquent dans composer.json) |
| `php bin/console doctrine:schema:validate` | **exit 2** : `[OK] The mapping files are correct` puis `[ERROR] The database schema is not in sync` (table messenger_messages) |
| `ls CONTRIBUTING*` | `No such file or directory` |
| `ls docs` | seulement `DECISIONS.md` et `PLAN.md` |

Preuve de mutation, faite par l'orchestrateur et non rejouee par Boss : sans le `catch` du HealthController, `HealthControllerTest::testReportsDegradedWithoutLeakingDetailsWhenDatabaseIsDown` passe au ROUGE. Apres restauration, `cmp` montre un fichier identique.

## 3. Corrections obligatoires (bloquantes)

1. **La CI echoue a sa premiere etape.** `.github/workflows/ci.yml:46` lance `composer validate --strict`, qui sort en exit 2.
   - Correction : ajouter `name` et `description` dans `composer.json`.
   - Critere : `composer validate --strict` sort en exit 0.
2. **`doctrine:schema:validate` sort en exit 2.** C'est un echec des criteres 0.2 et 0.4 et du point 3 de la Definition de termine (PLAN.md:57, 59, 125).
   - Fichiers : `migrations/` (aucune migration) et `config/packages/messenger.yaml` (transports doctrine).
   - Correction : creer et versionner une migration pour messenger_messages, ou passer temporairement le transport en `sync://` / `in-memory://`, decision a tracer dans DECISIONS.md.
   - Critere : `migrate` puis `schema:validate` sortent en exit 0 sur une base neuve.
3. **CONTRIBUTING manque.** C'est un livrable nomme de la tache 0.1 (PLAN.md:56).
   - Correction : creer `CONTRIBUTING.md` (branches, `composer qa` obligatoire, regles deptrac, un seul agent sur translations/, TDD, Definition de termine).
4. **Aucun test fonctionnel pour l'accueil, les locales, le RTL ni le 404.** Les relecteurs l'ont classe major. Boss le passe en bloquant au titre du point 1 de la Definition de termine (PLAN.md:123) et du critere 0.5 (PLAN.md:60).
   - Correction : creer `tests/Functional/HomePageTest.php`. Il doit verifier les attributs avec le crawler, pas seulement le code HTTP :
     - `/` redirige en 302 vers `/fr` ;
     - fr, ar et en repondent 200 avec le bon `html[lang]` et `html[dir]` (rtl seulement en ar) ;
     - `/{fr,ar,en}/styleguide` repond 200 ;
     - `/de` et `/de/styleguide` repondent 404 ;
     - `?_locale=ar` ne change pas la locale.
   - Preuve rouge exigee : faire echouer le test en remplacant `rtl` par `ltr` dans `templates/base.html.twig:3`.
5. **L'ecart de palette par rapport au cahier §7.2 n'est pas trace.** Le texte secondaire passe de #64748B a #5B6B80, les liens passent a #1F5FB8 et des tons `*-strong` ont ete ajoutes. Point 6 de la Definition de termine (PLAN.md:128).
   - Correction : ajouter une ligne ADR dans `docs/DECISIONS.md`, avec les ratios et le statut « a valider par le commanditaire ».

## 4. Corrections recommandees

### A faire avant le Lot 1 (major)

- **En-tetes de securite absents** : pas de CSP, pas de frame-ancestors ni X-Frame-Options, pas de nosniff, de Referrer-Policy ni de HSTS. Le cahier les exige (vers la ligne 825 de cdc8).
  - Mettre en place un subscriber `kernel.response`, avec un nonce ou un hash pour le script anti-flash `base.html.twig:12-20`, plus un test fonctionnel.
  - Si on passe par nelmio/security-bundle, l'audit Boss prealable est obligatoire.
- **README.md:16** : `migrations:migrate` sort en exit 1 tant qu'il n'existe aucune migration. Le probleme disparait avec la correction 2, sinon ajouter `--allow-no-migration`.

### Mineures

- `_lang_switch.html.twig:14` recopie toute la query string, ce qui permet d'injecter `_fragment`. Retenir seulement une liste blanche de parametres (`transaction`).
- `ci.yml:32,34,41` : epingler les actions par SHA et ajouter `persist-credentials: false`.
- `base.html.twig:30-35` : scripts CDN sans version ni SRI (FrankenPHP, mort dans ce projet). A supprimer.
- `.gitignore` : ajouter `/.deptrac.cache`.
- Pages 404 generiques, en anglais. Ajouter `templates/bundles/TwigBundle/Exception/error404.html.twig`.
- `ci.yml:43-44` : chemin du cache Composer conteste (2 voix sur 3). Lire le chemin via `composer config cache-files-dir` et mettre `runner.os` dans la cle.
- `_header.html.twig:12,14` : pas d'`aria-current` sur /fr par defaut. Utiliser la variable `transaction`.
- `components.css:272-277` : la case a cocher se deforme a 375px. Ajouter `flex-shrink: 0`.
- Ajouter `docs/DESIGN-SYSTEM.md` (tokens, RTL, regles i18n ICU et pluriels arabes), livrable du cahier §16.2.
- Le depot n'a aucun commit. Le premier commit se fait uniquement sur demande explicite du proprietaire, apres les corrections 1 a 5.

### Refutes, non retenus

- Cible de 22px dans la carte : l'exception d'espacement de WCAG 2.5.8 s'applique.
- APP_SECRET dans `.env.dev` : valeur de dev voulue par la recette Flex. La valeur de prod doit etre distincte et rester hors depot.

## 5. Amelioration concrete

Il faut que `composer qa` reproduise la CI. Ajouter au script `qa` de `composer.json` : `composer validate --strict`, `lint:twig templates`, `lint:yaml config translations`, `lint:container` et `doctrine:schema:validate`.
Les deux blocages 1 et 2 sont passes inapercus parce que `qa` etait vert alors que la CI aurait echoue.

## 6. Non prouve ou non verifie

- La CI n'a jamais tourne : il n'y a pas de depot distant.
- Le contraste AA n'a ete calcule que sur quelques couples de couleurs et par un scan des textes visibles, pas sur toutes les combinaisons de composants.
- La mutation du HealthController n'a pas ete rejouee par Boss.
- La correction 2 n'a pas ete verifiee sur une base Postgres neuve.

## 7. Suite

Dev fait les corrections 1, 2 et 4. Dev ou Clients fait les corrections 3 et 5 (pas l'agent auteur pour la relecture).
Boss rejoue ensuite `composer qa`, `composer validate --strict`, `schema:validate` et la preuve rouge du test RTL. Un nouveau verdict ne sera rendu qu'apres cela.

## Contre-verdict (2026-12-08)

**Constat.** L'orchestrateur a traite les 5 bloquants, les en-tetes de securite (SecurityHeadersSubscriber, CspExtension, nonce dans base.html.twig), la plupart des mineures et l'amelioration (`composer qa` reproduit la CI). Boss a fait la contre-verification sans rien corriger.

**Preuves (rejouees par Boss)**
- `composer qa` sort en EXIT=0. Le detail : validate --strict OK, cs OK, lint twig/yaml/container OK, phpstan sans erreur, deptrac 0 violation, schema:validate « mapping correct » et « in sync », PHPUnit OK avec 11 tests et 50 assertions.
- Mutation RTL : dans `base.html.twig:3`, `'rtl'` a ete remplace par `'ltr'`. Le test `HomePageTest::testHomeRendersLangDirAndTranslatedContent@arabe (RTL reel)` passe au ROUGE (attendu 'rtl', obtenu 'ltr'). Apres restauration, `cmp` montre un fichier identique et le test repasse au vert (8 tests, 44 assertions).
- `HomePageTest.php:69-96` : le test verifie le CSP, les en-tetes, le nonce de chaque script inline (au moins un script present), l'absence de `[style]` et l'absence de module data:.

**Verdict : PASS avec reserves.** Le Lot 1 peut demarrer. Les reserves sont les suivantes :
- `DECISIONS.md:11` : l'ecart de palette est au statut « Actif ». Le statut exige est « a valider par le commanditaire ».
- `_lang_switch.html.twig:14` : avec `params|merge(query)`, un parametre de requete peut ecraser un parametre de route (par exemple `?slug=` sur une future route a slug). De plus, le filtre utilise une regex au lieu de la liste blanche demandee.
- Le test ne prouve pas que le nonce change a chaque requete. Un cache HTTP place devant les pages HTML ferait reutiliser le nonce.
- HSTS depend de `isSecure()`. Derriere un proxy, il faut configurer `trusted_proxies`, sinon HSTS ne sera jamais emis.
- Points encore ouverts : `error404.html.twig`, `docs/DESIGN-SYSTEM.md`, les actions CI non epinglees par SHA, `persist-credentials`.

**Ameliorations**
1. Construire les liens du selecteur ainsi : `params|merge({transaction: app.request.query.get('transaction')}|filter(v => v is not null))`, soit une liste blanche.
2. Ajouter un test qui fait 2 requetes et verifie `assertNotSame(nonce1, nonce2)`.

**Non prouve ou non verifie**
- Migration rejouee sur une base Postgres neuve.
- Bascule de theme dans un navigateur.
- Mutations nonce, filtre et import CSS (affirmees par l'orchestrateur, non rejouees par Boss).
- CI jamais executee.
