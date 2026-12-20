<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Referentials;

use App\Admin\Referentials\Application\DelegationImportService;
use App\Admin\Referentials\Application\ReferenceDataAdmin;
use App\Admin\Referentials\Application\ReferenceDataAdminKind;
use App\Admin\Referentials\Ui\AmenityController;
use App\Admin\Referentials\Ui\CityController;
use App\Admin\Referentials\Ui\DistrictController;
use App\Admin\Referentials\Ui\PropertyTypeController;
use App\Admin\Referentials\Ui\RegionController;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Property\Domain\ReferenceId;
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;
use App\Tests\Functional\Admin\Support\TestLabels;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * L4 tache 4.0 : ecrans d'administration des referentiels (gouvernorats, villes, quartiers, types, equipements).
 * Base de TEST (transaction annulee), e-mails @example.test, aucun secret. Les corps de reponse sont lus (champs, erreurs
 * au champ, compteurs), pas seulement les codes HTTP.
 */
final class ReferentialAdminTest extends AdminWebTestCase
{
    use TestLabels;

    private const BASE = '/fr/admin/referentials';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    // --- Obligations de saisie ---------------------------------------------------------------

    public function testAllThreeLanguagesAreRequired(): void
    {
        $this->loginAs($this->platformAdmin());

        foreach (ReferenceDataAdminKind::cases() as $kind) {
            $before = $this->countRows('SELECT COUNT(*) FROM '.$kind->table());
            foreach (['name_fr', 'name_ar', 'name_en'] as $missing) {
                foreach (['', '   '] as $blank) {
                    $input = $this->validInput($kind, 'zz-lang-'.$kind->singular());
                    $input[$missing] = $blank;
                    $crawler = $this->postForm($kind, 'new', $input);

                    self::assertResponseStatusCodeSame(422, $kind->value.' '.$missing);
                    $error = $crawler->filter('.field__error');
                    self::assertCount(1, $error, $kind->value.' '.$missing);
                    self::assertSame($missing, $error->attr('data-field-error'));
                    self::assertSame('admin.refdata.error.name_required', $error->attr('data-error-code'));
                    self::assertSame('true', $crawler->filter('#refdata-'.$missing)->attr('aria-invalid'));
                    self::assertSame($blank, $crawler->filter('#refdata-'.$missing)->attr('value'), 'la saisie est conservee');
                }
            }
            self::assertSame($before, $this->countRows('SELECT COUNT(*) FROM '.$kind->table()), $kind->value.' : rien n\'est ecrit');

            // Les trois noms presents : la ligne est creee.
            $this->postForm($kind, 'new', $this->validInput($kind, 'zz-lang-'.$kind->singular()));
            self::assertResponseRedirects(self::BASE.'/'.$kind->value, null, $kind->value);
            self::assertSame($before + 1, $this->countRows('SELECT COUNT(*) FROM '.$kind->table()));
        }
        self::assertSame(5, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'admin.referential.created'"));
    }

    public function testANameOverTheLimitOrWithControlCharactersIsRefused(): void
    {
        $this->loginAs($this->platformAdmin());
        foreach ([str_repeat('x', 161), "nom\x00cache", "nom\ncoupe"] as $bad) {
            $input = $this->validInput(ReferenceDataAdminKind::Amenity, 'zz-bad-name');
            $input['name_en'] = $bad;
            $crawler = $this->postForm(ReferenceDataAdminKind::Amenity, 'new', $input);

            self::assertResponseStatusCodeSame(422);
            self::assertSame('name_en', $crawler->filter('.field__error')->attr('data-field-error'));
            self::assertSame('admin.refdata.error.name_invalid', $crawler->filter('.field__error')->attr('data-error-code'));
        }
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM amenity WHERE code LIKE 'zz%'"));
    }

    public function testACodeCannotBeChangedAfterCreation(): void
    {
        $this->loginAs($this->platformAdmin());
        $cityId = $this->createRow(ReferenceDataAdminKind::City, 'zz-fixed-code', parent: 'TN-11');

        // L'ecran de modification AFFICHE le code et le parent mais n'en fait aucun champ.
        $crawler = $this->client->request('GET', self::BASE.'/cities/'.$cityId);
        self::assertResponseIsSuccessful();
        self::assertSame('zz-fixed-code', trim($crawler->filter('#refdata-code')->text()));
        self::assertCount(0, $crawler->filter('input[name="code"], select[name="parent"]'));

        // Une requete forgee qui change le code ou le parent est REFUSEE (jamais ignoree en silence), rien n'est ecrit.
        $forged = [
            'code' => ['zz-other-code', 'code', 'admin.refdata.error.code_immutable'],
            'parent' => ['TN-12', 'parent', 'admin.refdata.error.parent_immutable'],
        ];
        foreach ($forged as $field => [$value, $errorField, $errorCode]) {
            $input = ['code' => 'zz-fixed-code', 'parent' => 'TN-11', 'name_fr' => 'Nom change', 'name_ar' => 'اسم', 'name_en' => 'Changed name'];
            $input[$field] = $value;
            $crawler = $this->postUpdate(ReferenceDataAdminKind::City, $cityId, $input);

            self::assertResponseStatusCodeSame(422, $field);
            self::assertSame($errorField, $crawler->filter('.field__error')->attr('data-field-error'));
            self::assertSame($errorCode, $crawler->filter('.field__error')->attr('data-error-code'));
            $row = $this->one('SELECT code, name_fr, region_id FROM city WHERE id = :id', ['id' => $cityId]);
            self::assertSame('zz-fixed-code', $row['code'], $field);
            self::assertNotSame('Nom change', $row['name_fr'], 'le refus n\'ecrit rien, noms compris');
            self::assertSame(ReferenceId::for('region', 'TN-11')->toRfc4122(), $row['region_id']);
        }

        // Le code (identique) peut accompagner la saisie : seuls les noms changent.
        $this->postUpdate(ReferenceDataAdminKind::City, $cityId, ['code' => 'zz-fixed-code', 'parent' => 'TN-11', 'name_fr' => 'Nom change', 'name_ar' => 'اسم', 'name_en' => 'Changed name']);
        self::assertResponseRedirects(self::BASE.'/cities');
        $row = $this->one('SELECT code, name_fr FROM city WHERE id = :id', ['id' => $cityId]);
        self::assertSame(['zz-fixed-code', 'Nom change'], [$row['code'], $row['name_fr']]);
    }

    public function testCodeAndNameDuplicatesAreRefusedAtTheFieldAndFormatIsChecked(): void
    {
        $this->loginAs($this->platformAdmin());
        $this->createRow(ReferenceDataAdminKind::City, 'zz-dup-city', parent: 'TN-11');

        // Code deja pris : erreur AU champ code (et meme code a la casse pres, que le format refuse deja).
        $input = $this->validInput(ReferenceDataAdminKind::City, 'zz-dup-city', 'TN-12');
        $input['name_fr'] = 'Autre nom';
        $input['name_ar'] = 'اسم آخر';
        $input['name_en'] = 'Other';
        $crawler = $this->postForm(ReferenceDataAdminKind::City, 'new', $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['code', 'admin.refdata.error.code_duplicate'], [$crawler->filter('.field__error')->attr('data-field-error'), $crawler->filter('.field__error')->attr('data-error-code')]);

        // Meme nom francais (a la casse pres) dans le meme gouvernorat : refuse au champ ; dans un autre : accepte.
        $first = $this->validInput(ReferenceDataAdminKind::City, 'zz-dup-name', 'TN-11');
        $first['name_fr'] = 'ZZ Nom Unique';
        $first['name_ar'] = 'اسم أول';
        $first['name_en'] = 'First en';
        $this->postForm(ReferenceDataAdminKind::City, 'new', $first);
        self::assertResponseRedirects();

        $second = $first;
        $second['code'] = 'zz-dup-name-2';
        $second['name_fr'] = 'zz nom unique';
        $second['name_ar'] = 'اسم ثان';
        $second['name_en'] = 'Second en';
        $crawler = $this->postForm(ReferenceDataAdminKind::City, 'new', $second);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['name_fr', 'admin.refdata.error.name_duplicate'], [$crawler->filter('.field__error')->attr('data-field-error'), $crawler->filter('.field__error')->attr('data-error-code')]);

        $second['parent'] = 'TN-12';
        $this->postForm(ReferenceDataAdminKind::City, 'new', $second);
        self::assertResponseRedirects();

        // Modifier une ligne vers le nom d'une AUTRE ligne du perimetre est refuse ; garder le sien est permis.
        $id = (string) $this->connection->fetchOne("SELECT id FROM city WHERE code = 'zz-dup-name-2'");
        $this->postUpdate(ReferenceDataAdminKind::City, $id, ['name_fr' => 'Tunis', 'name_ar' => 'اسم ثان', 'name_en' => 'Second en']);
        self::assertResponseRedirects(self::BASE.'/cities', null, 'Tunis existe dans un autre gouvernorat : permis');
        $this->postUpdate(ReferenceDataAdminKind::City, $id, ['name_fr' => 'Ariana', 'name_ar' => 'اسم ثان', 'name_en' => 'Second en']);
        self::assertResponseStatusCodeSame(422, 'Ariana existe deja dans ce gouvernorat');

        // Formats : code de ville avec espace, code de gouvernorat sans prefixe, categorie inconnue, rang hors bornes.
        $bad = [
            [ReferenceDataAdminKind::City, ['code' => 'a b'], 'code'],
            [ReferenceDataAdminKind::City, ['code' => 'Majuscule'], 'code'],
            [ReferenceDataAdminKind::Region, ['code' => 'tn-99'], 'code'],
            [ReferenceDataAdminKind::Type, ['category' => 'spaceship'], 'category'],
            [ReferenceDataAdminKind::Amenity, ['sort_order' => '99999'], 'sort_order'],
            [ReferenceDataAdminKind::Amenity, ['sort_order' => '-1'], 'sort_order'],
            [ReferenceDataAdminKind::City, ['parent' => 'TN-00'], 'parent'],
        ];
        foreach ($bad as [$kind, $override, $field]) {
            $crawler = $this->postForm($kind, 'new', $override + $this->validInput($kind, 'zz-format-'.$kind->singular(), 'TN-11'));
            self::assertResponseStatusCodeSame(422, $kind->value.' '.$field);
            self::assertSame($field, $crawler->filter('.field__error')->attr('data-field-error'));
        }
    }

    public function testACreationUnderAnInactiveParentIsRefused(): void
    {
        $this->loginAs($this->platformAdmin());
        $this->admin()->setActive(ReferenceDataAdminKind::Region, ReferenceId::for('region', 'TN-83')->toRfc4122(), false, $this->actorId());

        $crawler = $this->client->request('GET', self::BASE.'/cities/new');
        self::assertCount(0, $crawler->filter('#refdata-parent option[value="TN-83"]'), 'un parent desactive n\'est plus propose');
        self::assertCount(1, $crawler->filter('#refdata-parent option[value="TN-11"]'));

        $crawler = $this->postForm(ReferenceDataAdminKind::City, 'new', $this->validInput(ReferenceDataAdminKind::City, 'zz-orphan', 'TN-83'));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('parent', $crawler->filter('.field__error')->attr('data-field-error'));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM city WHERE code = 'zz-orphan'"));
    }

    // --- Activation, jamais de suppression -----------------------------------------------------

    public function testDeactivatingNeverDeletesAReferencedRow(): void
    {
        $owner = $this->createUser('ref.owner@example.test');
        $this->loginAs($this->platformAdmin());
        $cityId = ReferenceId::for('city', 'tunis-ville')->toRfc4122();
        $typeId = ReferenceId::for('property_type', 'apartment')->toRfc4122();
        $published = $this->insertListing($owner, 'apartment', 'tunis-ville', 'published', '-1 day', '+30 days');
        $expired = $this->insertListing($owner, 'apartment', 'tunis-ville', 'published', '-40 days', '-10 days');
        $draft = $this->insertListing($owner, 'apartment', 'tunis-ville', 'draft', null, null);
        $propertiesBefore = $this->countRows('SELECT COUNT(*) FROM property');
        $listingsBefore = $this->countRows('SELECT COUNT(*) FROM listing');
        $typesBefore = $this->countRows('SELECT COUNT(*) FROM property_type');
        $citiesBefore = $this->countRows('SELECT COUNT(*) FROM city');

        // L'ecran dit combien d'annonces PUBLIEES (non expirees) et de biens sont concernes AVANT d'agir.
        $crawler = $this->client->request('GET', self::BASE.'/cities/'.$cityId);
        self::assertSame('1', $crawler->filter('#refdata-state')->attr('data-listings'));
        self::assertSame((string) $this->countRows('SELECT COUNT(*) FROM property WHERE city_id = :id', ['id' => $cityId]), $crawler->filter('#refdata-state')->attr('data-properties'));
        self::assertSame('1', $crawler->filter('#refdata-state')->attr('data-active'));

        foreach ([[ReferenceDataAdminKind::City, 'cities', $cityId], [ReferenceDataAdminKind::Type, 'types', $typeId]] as [$kind, $slug, $id]) {
            $crawler = $this->client->request('GET', self::BASE.'/'.$slug.'/'.$id);
            $form = $crawler->filter('#refdata-state-form');
            self::assertStringEndsWith('/'.$id.'/deactivate', (string) $form->attr('action'));
            $this->client->request('POST', (string) $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value')]);
            self::assertResponseRedirects(self::BASE.'/'.$slug, null, $slug);

            self::assertFalse((bool) $this->connection->fetchOne('SELECT active FROM '.$kind->table().' WHERE id = ?', [$id]), $slug.' desactive');
        }

        // Rien n'est efface : la ligne, ses biens, ses annonces (publiee, expiree, brouillon) sont intacts.
        self::assertSame($citiesBefore, $this->countRows('SELECT COUNT(*) FROM city'));
        self::assertSame($typesBefore, $this->countRows('SELECT COUNT(*) FROM property_type'));
        self::assertSame($propertiesBefore, $this->countRows('SELECT COUNT(*) FROM property'));
        self::assertSame($listingsBefore, $this->countRows('SELECT COUNT(*) FROM listing'));
        self::assertSame('published', $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$published]));
        self::assertSame('published', $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$expired]));
        self::assertSame('draft', $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$draft]));

        // La liste affiche la ligne desactivee avec ses compteurs.
        $crawler = $this->client->request('GET', self::BASE.'/cities?q=tunis-ville&status=inactive');
        $row = $crawler->filter('#ref-'.$cityId);
        self::assertCount(1, $row);
        self::assertSame('0', $row->attr('data-active'));
        self::assertSame('1', $row->attr('data-listings'));

        // On peut la reactiver.
        $crawler = $this->client->request('GET', self::BASE.'/cities/'.$cityId);
        $form = $crawler->filter('#refdata-state-form');
        self::assertStringEndsWith('/'.$cityId.'/activate', (string) $form->attr('action'));
        $this->client->request('POST', (string) $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value')]);
        self::assertTrue((bool) $this->connection->fetchOne('SELECT active FROM city WHERE id = ?', [$cityId]));
    }

    public function testNoDeleteExistsAndTheForeignKeyStillRefusesToDeleteAReferencedRow(): void
    {
        $owner = $this->createUser('ref.owner2@example.test');
        $this->insertListing($owner, 'apartment', 'tunis-ville', 'draft', null, null);

        // Aucune route de suppression, et toute route d'ecriture est un POST.
        $checked = 0;
        foreach ($this->adminRoutes() as $name => $route) {
            if (!str_starts_with($name, 'admin_ref_')) {
                continue;
            }
            ++$checked;
            self::assertNotContains('DELETE', $route->getMethods(), $name);
            self::assertStringNotContainsString('delete', strtolower($route->getPath()), $name);
            if (1 === preg_match('/_(create|update|activate|deactivate)$/', $name)) {
                self::assertSame(['POST'], $route->getMethods(), $name);
            }
        }
        self::assertSame(36, $checked);

        // Filet de la base : la cle etrangere RESTRICT refuse de supprimer une ligne referencee.
        foreach ([['city', 'tunis-ville'], ['property_type', 'apartment'], ['region', 'TN-11']] as [$table, $code]) {
            $this->connection->beginTransaction(); // point de sauvegarde : l'erreur de la base annule la transaction courante
            try {
                $this->connection->executeStatement('DELETE FROM '.$table.' WHERE code = ?', [$code]);
                self::fail($table.' : la suppression d\'une ligne referencee doit etre refusee');
            } catch (ForeignKeyConstraintViolationException) {
                $this->connection->rollBack();
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAStateChangeNeedsAPostWithItsOwnCsrfToken(): void
    {
        $this->loginAs($this->platformAdmin());
        $id = $this->createRow(ReferenceDataAdminKind::Amenity, 'zz_state');
        $url = self::BASE.'/amenities/'.$id;

        $this->client->request('GET', $url.'/deactivate');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('GET', $url.'/activate');
        self::assertResponseStatusCodeSame(405);
        self::assertTrue((bool) $this->connection->fetchOne('SELECT active FROM amenity WHERE id = ?', [$id]));

        // Jeton absent, forge, ou celui d'une AUTRE action : 403, rien ne change.
        $this->client->request('POST', $url.'/deactivate');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $url.'/deactivate', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $url.'/deactivate', ['_token' => $this->tokenFor(ReferenceDataAdminKind::Amenity, 'activate')]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $url, ['_token' => 'forged', 'name_fr' => 'X', 'name_ar' => 'X', 'name_en' => 'X']);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue((bool) $this->connection->fetchOne('SELECT active FROM amenity WHERE id = ?', [$id]));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'admin.referential.%' AND action <> 'admin.referential.created'"));

        $this->client->request('POST', $url.'/deactivate', ['_token' => $this->tokenFor(ReferenceDataAdminKind::Amenity, 'deactivate')]);
        self::assertResponseRedirects(self::BASE.'/amenities');
        self::assertFalse((bool) $this->connection->fetchOne('SELECT active FROM amenity WHERE id = ?', [$id]));
    }

    // --- Audit ---------------------------------------------------------------------------------

    public function testEveryModificationIsAuditedWithBeforeAfter(): void
    {
        $actor = $this->platformAdmin();
        $this->loginAs($actor);
        $actorId = $actor->getId()->toRfc4122();

        // Creation.
        $id = $this->createRow(ReferenceDataAdminKind::Type, 'zz_audit', category: 'land', sort: '77');
        $created = $this->auditContext('admin.referential.created', $id);
        self::assertNull($created['before']);
        self::assertEquals(['name_fr' => 'Nom zz_audit', 'name_ar' => 'اسم zz_audit', 'name_en' => 'Name zz_audit', 'active' => true, 'category' => 'land', 'sort_order' => 77], $created['after']);
        self::assertSame('zz_audit', $created['ref'], 'le code est journalise sous la cle "ref" (la cle "code" serait masquee)');
        self::assertSame($actorId, $this->connection->fetchOne("SELECT actor_id FROM audit_log WHERE action = 'admin.referential.created' AND subject_id = ?", [$id]));
        self::assertSame('property_type', $this->connection->fetchOne("SELECT subject_type FROM audit_log WHERE action = 'admin.referential.created' AND subject_id = ?", [$id]));

        // Modification : avant/apres complets.
        $this->postUpdate(ReferenceDataAdminKind::Type, $id, ['name_fr' => 'Nom 2', 'name_ar' => 'اسم zz_audit', 'name_en' => 'Name zz_audit', 'category' => 'commercial', 'sort_order' => '5']);
        self::assertResponseRedirects();
        $updated = $this->auditContext('admin.referential.updated', $id);
        self::assertSame('Nom zz_audit', $updated['before']['name_fr']);
        self::assertSame('land', $updated['before']['category']);
        self::assertSame(77, $updated['before']['sort_order']);
        self::assertSame('Nom 2', $updated['after']['name_fr']);
        self::assertSame('commercial', $updated['after']['category']);
        self::assertSame(5, $updated['after']['sort_order']);
        self::assertSame('Name zz_audit', $updated['after']['name_en'], 'les valeurs inchangees figurent aussi dans l\'apres');

        // Desactivation / reactivation, avec le nombre de biens et d'annonces concernes.
        $this->client->request('GET', self::BASE.'/types/'.$id);
        $this->client->request('POST', self::BASE.'/types/'.$id.'/deactivate', ['_token' => $this->tokenFor(ReferenceDataAdminKind::Type, 'deactivate')]);
        $this->client->request('POST', self::BASE.'/types/'.$id.'/activate', ['_token' => $this->tokenFor(ReferenceDataAdminKind::Type, 'activate')]);
        $off = $this->auditContext('admin.referential.deactivated', $id);
        self::assertTrue($off['before']['active']);
        self::assertFalse($off['after']['active']);
        self::assertSame(0, $off['listings']);
        $on = $this->auditContext('admin.referential.activated', $id);
        self::assertFalse($on['before']['active']);
        self::assertTrue($on['after']['active']);

        // Un envoi qui ne change rien, ou qui est refuse, n'ecrit aucune ligne d'audit.
        $audits = $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'admin.referential.%'");
        $this->postUpdate(ReferenceDataAdminKind::Type, $id, ['name_fr' => 'Nom 2', 'name_ar' => 'اسم zz_audit', 'name_en' => 'Name zz_audit', 'category' => 'commercial', 'sort_order' => '5']);
        self::assertResponseRedirects();
        $this->postUpdate(ReferenceDataAdminKind::Type, $id, ['name_fr' => '', 'name_ar' => 'x', 'name_en' => 'x', 'category' => 'commercial']);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', self::BASE.'/types/'.$id.'/activate', ['_token' => $this->tokenFor(ReferenceDataAdminKind::Type, 'activate')]);
        self::assertSame($audits, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'admin.referential.%'"));
    }

    // --- Acces ---------------------------------------------------------------------------------

    public function testReferentialScreensRequirePermissionAndMfa(): void
    {
        $routes = array_filter($this->adminRoutes(), static fn (string $name): bool => str_starts_with($name, 'admin_ref_'), \ARRAY_FILTER_USE_KEY);
        self::assertCount(36, $routes, '5 referentiels x 7 routes + l\'entree');

        $users = [];
        foreach ([RoleCatalog::ROLE_MODERATOR, RoleCatalog::ROLE_SUPPORT, RoleCatalog::ROLE_ADMIN, RoleCatalog::ROLE_SUPER_ADMIN] as $role) {
            $users[$role] = $this->createPlatformUser(strtolower($role).'.refmatrix@example.test', [$role]);
        }
        $users['PLAIN'] = $this->createUser('plain.refmatrix@example.test');
        // Administrateur d'AGENCE (membre proprietaire, aucun role plateforme) : ces ecrans lui sont refuses.
        $agencyAdmin = $this->createUser('agency.refmatrix@example.test');
        $this->addMember($agencyAdmin, $this->createOrganization('ref-matrix'), OrganizationRole::Owner);
        $users['AGENCY_OWNER'] = $agencyAdmin;
        $allowed = [RoleCatalog::ROLE_ADMIN, RoleCatalog::ROLE_SUPER_ADMIN];

        foreach ($users as $role => $user) {
            $this->loginAs($user);
            foreach ($routes as $name => $route) {
                $url = $this->sampleUrl($name, $route);
                $method = [] === $route->getMethods() ? 'GET' : $route->getMethods()[0];
                $parameters = [];
                if ('POST' === $method) {
                    $this->client->request('GET', '/fr/admin'); // ouvre la session (le jeton y est range)
                    $class = explode('::', (string) $route->getDefault('_controller'))[0];
                    $parameters = ['_token' => $this->csrfToken($class::csrfTokenId(basename((string) parse_url($url, \PHP_URL_PATH))))];
                }
                $before = $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'admin.referential.%'");
                $this->client->request($method, $url, $parameters);
                $status = $this->client->getResponse()->getStatusCode();
                $context = \sprintf('%s %s %s', $role, $method, $name);

                if (\in_array($role, $allowed, true)) {
                    self::assertNotSame(403, $status, $context);
                    self::assertNotSame(303, $status, $context);
                } else {
                    self::assertSame(403, $status, $context);
                    self::assertSame($before, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'admin.referential.%'"), $context);
                }
            }
        }

        // Pas de 2e facteur : redirection vers la securite du compte, aucune page ni ecriture.
        $this->loginAs($this->createPlatformUser('admin.nomfa.ref@example.test', [RoleCatalog::ROLE_ADMIN], withMfa: false));
        $cities = $this->countRows('SELECT COUNT(*) FROM city');
        foreach ($routes as $name => $route) {
            $url = $this->sampleUrl($name, $route);
            $method = [] === $route->getMethods() ? 'GET' : $route->getMethods()[0];
            $this->client->request($method, $url, 'POST' === $method ? ['_token' => 'x', 'code' => 'zz-nomfa', 'parent' => 'TN-11', 'name_fr' => 'a', 'name_ar' => 'a', 'name_en' => 'a'] : []);
            self::assertSame(303, $this->client->getResponse()->getStatusCode(), $name);
            self::assertStringEndsWith('/account/security', (string) $this->client->getResponse()->headers->get('Location'), $name);
        }
        self::assertSame($cities, $this->countRows('SELECT COUNT(*) FROM city'));
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM city WHERE code = 'zz-nomfa'"));
    }

    public function testScreensAreNeverCacheableNorIndexableAndCarryNoInlineCode(): void
    {
        $this->loginAs($this->platformAdmin());
        $id = $this->createRow(ReferenceDataAdminKind::Amenity, 'zz_headers');
        foreach (['', '/amenities', '/amenities/new', '/amenities/'.$id, '/cities', '/cities/new', '/types', '/regions', '/districts', '/districts/new'] as $suffix) {
            $this->client->request('GET', self::BASE.$suffix);
            $response = $this->client->getResponse();
            self::assertSame(200, $response->getStatusCode(), $suffix);
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $suffix);
            self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'), $suffix);
            self::assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'), $suffix);
            $this->assertNoInlineCode((string) $response->getContent(), $suffix);
        }
    }

    // --- Contenu : echappement, impact, consultation --------------------------------------------

    public function testStoredXssInANameIsEscaped(): void
    {
        $this->addTestLabels(['admin.refdata.action.edit_named' => 'EDITER {name}', 'admin.refdata.action.deactivate_named' => 'DESACTIVER {name}']);
        $this->loginAs($this->platformAdmin());
        $payload = '"><img src=x onerror=alert(1)><script>alert(2)</script>';
        $id = $this->createRow(ReferenceDataAdminKind::Amenity, 'zz_xss', names: [$payload, 'ar'.$payload, 'en'.$payload]);

        foreach ([self::BASE.'/amenities?q=zz_xss', self::BASE.'/amenities/'.$id] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $html = (string) $this->client->getResponse()->getContent();

            // Le corps ne contient jamais la charge utile telle quelle ; sa forme echappee est la.
            self::assertStringNotContainsString($payload, $html, $url);
            self::assertStringNotContainsString('<img src=x', $html, $url);
            self::assertStringNotContainsString('<script>alert(2)', $html, $url);
            self::assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $html, $url);
            // Analyse DOM : aucun element injecte, aucun gestionnaire d'evenement.
            self::assertCount(0, $crawler->filter('img[onerror], [onerror]'), $url);
            self::assertCount(0, $crawler->filter('script')->reduce(static fn (Crawler $s): bool => str_contains($s->text('', false), 'alert(')), $url);
            self::assertCount(0, $crawler->filterXPath('//*[@*[starts-with(name(), "on")]]'), $url.' : attribut on*');
        }

        // Valeur d'ATTRIBUT (nom accessible des boutons) : le texte reste un texte, l'attribut n'est pas rompu.
        $crawler = $this->client->request('GET', self::BASE.'/amenities?q=zz_xss');
        self::assertSame('EDITER '.$payload, $crawler->filter('#ref-'.$id.' a[aria-label]')->attr('aria-label'));
        self::assertSame('DESACTIVER '.$payload, $crawler->filter('#ref-'.$id.' button[aria-label]')->attr('aria-label'));
        self::assertSame($payload, $this->client->request('GET', self::BASE.'/amenities/'.$id)->filter('#refdata-name_fr')->attr('value'));
    }

    public function testListSearchSortAndPaginationReadTheBody(): void
    {
        $this->loginAs($this->platformAdmin());
        $admin = $this->admin();
        for ($i = 1; $i <= 30; ++$i) {
            $admin->create(ReferenceDataAdminKind::Amenity, $this->actorId(), [
                'code' => \sprintf('zz_page_%02d', $i),
                'name_fr' => \sprintf('Equipement %02d', $i),
                'name_ar' => \sprintf('تجهيز %02d', $i),
                'name_en' => \sprintf('Amenity %02d', $i),
                'sort_order' => (string) (100 - $i),
            ]);
        }
        $codes = static fn (Crawler $c): array => $c->filter('#refdata-table tbody tr')->each(static fn (Crawler $tr): string => (string) $tr->attr('data-code'));

        $page1 = $this->client->request('GET', self::BASE.'/amenities?q=zz_page');
        self::assertSame('30', $page1->filter('#refdata-total')->attr('data-total'));
        $first = $codes($page1);
        self::assertCount(25, $first);
        self::assertSame('zz_page_01', $first[0]);
        self::assertCount(1, $page1->filter('#refdata-pagination a[rel="next"]'));
        self::assertStringContainsString('q=zz_page', (string) $page1->filter('#refdata-pagination a[rel="next"]')->attr('href'));

        $page2 = $this->client->request('GET', self::BASE.'/amenities?q=zz_page&page=2');
        self::assertSame(['zz_page_26', 'zz_page_27', 'zz_page_28', 'zz_page_29', 'zz_page_30'], $codes($page2));
        self::assertCount(0, $page2->filter('#refdata-pagination a[rel="next"]'));
        // Page hors bornes : derniere page, pas d'erreur ; page non numerique : premiere.
        self::assertSame($codes($page2), $codes($this->client->request('GET', self::BASE.'/amenities?q=zz_page&page=999')));
        self::assertSame($first, $codes($this->client->request('GET', self::BASE.'/amenities?q=zz_page&page=abc')));
        self::assertSame($first, $codes($this->client->request('GET', self::BASE.'/amenities?q=zz_page&page[]=2')));

        // Tri par rang decroissant puis croissant, tri et sens inconnus ignores.
        $desc = $codes($this->client->request('GET', self::BASE.'/amenities?q=zz_page&sort=sort_order&dir=desc'));
        self::assertSame('zz_page_01', $desc[0], 'rang 99 en tete');
        $asc = $codes($this->client->request('GET', self::BASE.'/amenities?q=zz_page&sort=sort_order&dir=asc'));
        self::assertSame('zz_page_30', $asc[0]);
        self::assertSame($first, $codes($this->client->request('GET', self::BASE.'/amenities?q=zz_page&sort=name;DROP&dir=sideways')));
        self::assertResponseIsSuccessful();

        // Recherche : par nom arabe, par nom anglais ; les jokers LIKE sont des caracteres ordinaires.
        self::assertSame(['zz_page_07'], $codes($this->client->request('GET', self::BASE.'/amenities?q='.rawurlencode('تجهيز 07'))));
        self::assertSame(['zz_page_12'], $codes($this->client->request('GET', self::BASE.'/amenities?q=amenity+12')));
        self::assertSame('0', $this->client->request('GET', self::BASE.'/amenities?q='.rawurlencode('%'))->filter('#refdata-total')->attr('data-total'));
        self::assertCount(1, $this->client->getCrawler()->filter('#refdata-empty'));
        self::assertSame('0', $this->client->request('GET', self::BASE.'/amenities?q='.rawurlencode('zz_page_0_'))->filter('#refdata-total')->attr('data-total'), '_ n\'est pas un joker');

        // Filtres d'etat, de parent et de categorie.
        $admin->setActive(ReferenceDataAdminKind::Amenity, ReferenceId::for('amenity', 'zz_page_03')->toRfc4122(), false, $this->actorId());
        self::assertSame(['zz_page_03'], $codes($this->client->request('GET', self::BASE.'/amenities?q=zz_page&status=inactive')));
        self::assertSame('29', $this->client->request('GET', self::BASE.'/amenities?q=zz_page&status=active')->filter('#refdata-total')->attr('data-total'));
        $cities = $codes($this->client->request('GET', self::BASE.'/cities?parent=TN-12&sort=name'));
        self::assertContains('la-soukra', $cities);
        self::assertNotContains('tunis-ville', $cities);
        $types = $codes($this->client->request('GET', self::BASE.'/types?category=land'));
        self::assertContains('land', $types);
        self::assertContains('farm', $types);
        self::assertNotContains('villa', $types);
    }

    // --- Import et caches ------------------------------------------------------------------------

    public function testImportNeverOverwritesAManualFlag(): void
    {
        $admin = $this->platformAdmin();
        $cityId = ReferenceId::for('city', 'la-marsa')->toRfc4122();
        $this->admin()->setActive(ReferenceDataAdminKind::City, $cityId, false, $admin->getId());
        self::assertFalse((bool) $this->connection->fetchOne('SELECT active FROM city WHERE id = ?', [$cityId]));

        $csv = "region_code,city_code,name_fr,name_ar,name_en\nTN-11,la-marsa,La Marsa (corrige),المرسى,La Marsa\nTN-11,zz-import-new,Nouvelle,جديدة,New\n";
        $path = tempnam(sys_get_temp_dir(), 'ref');
        self::assertIsString($path);
        $this->files[] = $path;
        file_put_contents($path, $csv);
        $service = static::getContainer()->get(DelegationImportService::class);
        $batch = $service->preview($admin, 'delegations.csv', $path);
        self::assertSame(1, $batch->getUpdatedRows());
        $service->apply($admin, $batch);

        $row = $this->one('SELECT name_fr, active FROM city WHERE id = :id', ['id' => $cityId]);
        self::assertSame('La Marsa (corrige)', $row['name_fr'], 'l\'import a bien mis le nom a jour');
        self::assertFalse((bool) $row['active'], 'le drapeau desactive a la main n\'est pas reecrit par l\'import');
        self::assertTrue((bool) $this->connection->fetchOne("SELECT active FROM city WHERE code = 'zz-import-new'"), 'une ville nouvelle est active');

        // Rejouer l'import ne reactive rien.
        $replay = $service->preview($admin, 'delegations.csv', $path);
        $service->apply($admin, $replay);
        self::assertFalse((bool) $this->connection->fetchOne('SELECT active FROM city WHERE id = ?', [$cityId]));
    }

    public function testAnySuccessfulChangeClearsTheReferenceListCachesButARefusalDoesNot(): void
    {
        $this->loginAs($this->platformAdmin());
        $cache = static::getContainer()->get('cache.app');
        $keys = array_map(ReferenceDataAdmin::cacheKey(...), ReferenceDataAdminKind::cases());
        $seed = static function () use ($cache, $keys): void {
            foreach ($keys as $key) {
                $cache->save($cache->getItem($key)->set(['stale']));
            }
        };
        $present = static fn (): array => array_values(array_filter($keys, static fn (string $key): bool => $cache->hasItem($key)));

        $seed();
        $this->postForm(ReferenceDataAdminKind::Amenity, 'new', ['code' => 'zz_cache', 'name_fr' => '', 'name_ar' => 'x', 'name_en' => 'x']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($keys, $present(), 'un refus ne vide aucun cache');

        $id = $this->createRow(ReferenceDataAdminKind::Amenity, 'zz_cache');
        self::assertSame([], $present(), 'la creation vide les listes de referentiels (tous les referentiels)');

        $seed();
        $this->postUpdate(ReferenceDataAdminKind::Amenity, $id, ['name_fr' => 'Autre', 'name_ar' => 'x', 'name_en' => 'x', 'sort_order' => '1']);
        self::assertSame([], $present(), 'la modification vide les caches');

        $seed();
        $this->admin()->setActive(ReferenceDataAdminKind::Amenity, $id, false, $this->actorId());
        self::assertSame([], $present(), 'la desactivation vide les caches');

        $seed();
        $this->admin()->setActive(ReferenceDataAdminKind::Amenity, $id, false, $this->actorId());
        self::assertSame($keys, $present(), 'un changement d\'etat sans effet ne vide rien');
    }

    // --- Aides -------------------------------------------------------------------------------------

    private function platformAdmin(): User
    {
        return $this->createPlatformUser('ref.admin@example.test', [RoleCatalog::ROLE_ADMIN]);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function one(string $sql, array $params): array
    {
        $row = $this->row($sql, $params);
        self::assertIsArray($row);

        return $row;
    }

    private function actorId(): Uuid
    {
        $actor = $this->em->getRepository(User::class)->findOneBy(['email' => 'ref.admin@example.test']);
        self::assertInstanceOf(User::class, $actor);

        return $actor->getId();
    }

    private function admin(): ReferenceDataAdmin
    {
        return static::getContainer()->get(ReferenceDataAdmin::class);
    }

    /**
     * @return array<string, string>
     */
    private function validInput(ReferenceDataAdminKind $kind, string $code, string $parent = 'TN-11'): array
    {
        $input = ['code' => $code, 'name_fr' => 'Nom '.$code, 'name_ar' => 'اسم '.$code, 'name_en' => 'Name '.$code];
        if (ReferenceDataAdminKind::District === $kind) {
            $parent = 'tunis-ville';
        }
        if (null !== $kind->parentKind()) {
            $input['parent'] = $parent;
        }
        if ($kind->hasCategory()) {
            $input['category'] = 'residential';
        }
        if ($kind->hasSortOrder()) {
            $input['sort_order'] = '5';
        }
        // Codes propres a chaque referentiel (formats differents).
        if (ReferenceDataAdminKind::Region === $kind) {
            $input['code'] = 'ZZ-'.strtoupper(substr(md5($code), 0, 4));
        } elseif (ReferenceDataAdminKind::Type === $kind || ReferenceDataAdminKind::Amenity === $kind) {
            $input['code'] = str_replace('-', '_', $code);
        }

        return $input;
    }

    /**
     * Cree une ligne par l'ECRAN (formulaire reel, jeton lu dans la page) et renvoie son identifiant.
     *
     * @param array{0: string, 1: string, 2: string}|null $names
     */
    private function createRow(ReferenceDataAdminKind $kind, string $code, ?string $parent = null, ?string $category = null, ?string $sort = null, ?array $names = null): string
    {
        $input = $this->validInput($kind, $code, $parent ?? 'TN-11');
        if (null !== $category) {
            $input['category'] = $category;
        }
        if (null !== $sort) {
            $input['sort_order'] = $sort;
        }
        if (null !== $names) {
            [$input['name_fr'], $input['name_ar'], $input['name_en']] = $names;
        }
        $this->postForm($kind, 'new', $input);
        self::assertResponseRedirects(self::BASE.'/'.$kind->value, null, 'creation '.$code);

        $id = $this->connection->fetchOne('SELECT id FROM '.$kind->table().' WHERE code = ?', [$input['code']]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param array<string, string> $input
     */
    private function postForm(ReferenceDataAdminKind $kind, string $page, array $input): Crawler
    {
        $crawler = $this->client->request('GET', self::BASE.'/'.$kind->value.'/'.$page);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('#refdata-form input[name="_token"]')->attr('value');

        return $this->client->request('POST', self::BASE.'/'.$kind->value.'/'.$page, ['_token' => $token] + $input);
    }

    /**
     * @param array<string, string> $input
     */
    private function postUpdate(ReferenceDataAdminKind $kind, string $id, array $input): Crawler
    {
        $crawler = $this->client->request('GET', self::BASE.'/'.$kind->value.'/'.$id);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('#refdata-form input[name="_token"]')->attr('value');

        return $this->client->request('POST', self::BASE.'/'.$kind->value.'/'.$id, ['_token' => $token] + $input);
    }

    private function tokenFor(ReferenceDataAdminKind $kind, string $key): string
    {
        $class = match ($kind) {
            ReferenceDataAdminKind::Region => RegionController::class,
            ReferenceDataAdminKind::City => CityController::class,
            ReferenceDataAdminKind::District => DistrictController::class,
            ReferenceDataAdminKind::Type => PropertyTypeController::class,
            ReferenceDataAdminKind::Amenity => AmenityController::class,
        };

        return $this->csrfToken($class::csrfTokenId($key));
    }

    /**
     * @return array<string, mixed>
     */
    private function auditContext(string $action, string $subjectId): array
    {
        $json = $this->connection->fetchOne('SELECT context FROM audit_log WHERE action = ? AND subject_id = ? ORDER BY occurred_at DESC, id DESC LIMIT 1', [$action, $subjectId]);
        self::assertIsString($json, $action.' : une ligne d\'audit est attendue');

        return json_decode($json, true, 8, \JSON_THROW_ON_ERROR);
    }

    /**
     * Bien + annonce inseres directement (contraintes de la base respectees), pour compter les annonces concernees.
     */
    private function insertListing(User $owner, string $typeCode, string $cityCode, string $status, ?string $publishedAt, ?string $expiresAt): string
    {
        $now = new \DateTimeImmutable();
        $propertyId = Uuid::v7()->toRfc4122();
        $listingId = Uuid::v7()->toRfc4122();
        $suffix = strtoupper(substr(md5($listingId), 0, 8));
        $this->connection->executeStatement(
            'INSERT INTO property (id, reference, created_at, updated_at, type_id, city_id, owner_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$propertyId, 'ZP-'.$suffix, $now->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s'), ReferenceId::for('property_type', $typeCode)->toRfc4122(), ReferenceId::for('city', $cityCode)->toRfc4122(), $owner->getId()->toRfc4122()],
        );
        $this->connection->executeStatement(
            'INSERT INTO listing (id, status, title, description, price_mode, price_amount, price_currency, operation, reference, created_at, updated_at, property_id, published_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $listingId, $status, 'Annonce de test '.$suffix, 'Description de test.', 'fixed', 250_000_000, 'TND', 'sale', 'ZL-'.$suffix,
                $now->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s'), $propertyId,
                null === $publishedAt ? null : $now->modify($publishedAt)->format('Y-m-d H:i:s'),
                null === $expiresAt ? null : $now->modify($expiresAt)->format('Y-m-d H:i:s'),
            ],
        );

        return $listingId;
    }
}
