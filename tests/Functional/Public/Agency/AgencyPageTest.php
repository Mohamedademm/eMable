<?php

declare(strict_types=1);

namespace App\Tests\Functional\Public\Agency;

use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Property\Media\Application\MediaStorage;
use App\Tests\Functional\Public\PublicWebTestCase;
use App\Tests\Support\Media\ImageFixtures;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;

/**
 * Pages agence (Lot 4.B, L4-j) : profil OPT-IN, lecture publique limitee aux annonces disponibles, edition reservee au proprietaire de SA agence.
 */
final class AgencyPageTest extends PublicWebTestCase
{
    /** @var list<string> cles de logos ecrits par un test : les fichiers ne sont pas annules par la transaction, on les supprime. */
    private array $storedLogos = [];

    protected function tearDown(): void
    {
        $storage = static::getContainer()->get(MediaStorage::class);
        foreach ($this->storedLogos as $key) {
            $storage->delete($key);
        }
        parent::tearDown();
    }

    private function attach(Form $form, string $file): void
    {
        $field = $form['organization_profile_form[logo]'];
        \assert($field instanceof FileFormField);
        $field->upload($file);
    }

    private function enable(Organization $organization, ?string $description = 'Presentation de l\'agence', ?string $areas = 'Tunis, La Marsa'): void
    {
        $this->connection->executeStatement(
            'UPDATE organization SET public_profile_enabled = true, public_description = :d, public_areas = :a WHERE id = :id',
            ['d' => $description, 'a' => $areas, 'id' => $organization->getId()->toRfc4122()],
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function listingOf(Organization $organization, array $options = []): string
    {
        $reference = $this->em->getReference(Organization::class, $organization->getId());

        return $this->fixtures->listing($options + ['organization' => $reference])->getReference();
    }

    public function testAgencyWithoutActivatedProfileHasNoPage(): void
    {
        $silent = $this->createOrganization('agence-silencieuse');
        $disabled = $this->createOrganization('agence-retiree');
        $active = $this->createOrganization('agence-publique');
        $this->enable($active);
        $this->enable($disabled);
        $this->connection->executeStatement('UPDATE organization SET public_profile_enabled = false WHERE id = ?', [$disabled->getId()->toRfc4122()]);
        $silentRef = $this->listingOf($silent, ['title' => 'Annonce agence silencieuse']);
        $this->listingOf($disabled, ['title' => 'Annonce agence retiree']);
        $this->listingOf($active, ['title' => 'Annonce agence publique']);

        // Jamais activee, activee puis retiree, inconnue : le MEME 404.
        $this->get('/fr/agencies/agence-inconnue');
        self::assertResponseStatusCodeSame(404);
        $unknown = $this->bodyWithoutNonces();
        foreach (['agence-silencieuse', 'agence-retiree'] as $slug) {
            $this->get('/fr/agencies/'.$slug);
            self::assertResponseStatusCodeSame(404, $slug);
            self::assertSame($unknown, $this->bodyWithoutNonces(), $slug.' looks exactly like an unknown agency');
        }

        // Pas listee a l'accueil ; l'annonce de l'agence silencieuse est publique mais sans lien d'agence.
        $this->get('/fr');
        self::assertSelectorExists('#home-agencies a[href="/fr/agencies/agence-publique"]');
        self::assertStringNotContainsString('/agencies/agence-silencieuse', $this->body());
        self::assertStringNotContainsString('/agencies/agence-retiree', $this->body());
        self::assertSelectorNotExists('#home-agencies a[href*="silencieuse"], #home-agencies a[href*="retiree"]');
        $this->get('/fr/listings/'.$silentRef.'-annonce-agence-silencieuse');
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorExists('#listing-agency');
        self::assertSelectorNotExists('#listing-agency a');
        self::assertStringContainsString('Agence agence-silencieuse', $this->client->getCrawler()->filter('#listing-agency')->text());
    }

    public function testActivatedAgencyShowsOnlyItsOwnAvailableListings(): void
    {
        $agency = $this->createOrganization('agence-un');
        $other = $this->createOrganization('agence-deux');
        $this->enable($agency, "Ligne 1 <script>alert(1)</script>\nLigne 2", 'Tunis <b>x</b>');
        $mine = $this->listingOf($agency, ['title' => 'Ma villa']);
        $hidden = [];
        foreach (['draft', 'suspended', 'sold', 'rejected'] as $status) {
            $hidden[$status] = $this->listingOf($agency, ['title' => 'Cachee '.$status, 'status' => $status]);
        }
        $hidden['expired but published'] = $this->listingOf($agency, ['title' => 'Perimee', 'expiresInDays' => -3, 'publishedDaysAgo' => 40]);
        $theirs = $this->listingOf($other, ['title' => 'Villa autre agence']);

        $this->get('/fr/agencies/agence-un');

        self::assertResponseStatusCodeSame(200);
        $body = $this->body();
        self::assertSelectorTextContains('h1', 'Agence agence-un');
        self::assertStringContainsString($mine, $body);
        self::assertStringNotContainsString($theirs, $body);
        foreach ($hidden as $label => $reference) {
            self::assertStringNotContainsString($reference, $body, $label);
        }
        // XSS stocke (description, zones) echappe ; retours a la ligne conserves apres echappement.
        self::assertStringNotContainsString('<script>alert(1)', $body);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        self::assertStringNotContainsString('<b>x</b>', $body);
        self::assertStringContainsString('<br />', $body);
        // Aucun contact direct, aucune coordonnee.
        self::assertStringNotContainsString('mailto:', $body);
        self::assertStringNotContainsString('@example.test', $body);
        self::assertSelectorNotExists('meta[name="robots"]');
        self::assertSame('no-cache, private', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertFalse($this->client->getResponse()->headers->has('Set-Cookie'));
    }

    public function testAgencyWithoutAvailableListingsIsNoindexWithAHelpfulEmptyState(): void
    {
        $agency = $this->createOrganization('agence-vide');
        $this->enable($agency);
        $this->listingOf($agency, ['status' => 'sold']);

        $this->get('/fr/agencies/agence-vide');

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorExists('meta[name="robots"][content="noindex,follow"]');
        self::assertSelectorExists('#agency-empty a[href="/fr/listings"]');
    }

    public function testPageBeyondTheCapIs404AndOddPageValuesAreIgnored(): void
    {
        $agency = $this->createOrganization('agence-pages');
        $this->enable($agency);
        $this->listingOf($agency);

        foreach (['0', '-3', 'abc', '1e3'] as $page) {
            $this->get('/fr/agencies/agence-pages', ['page' => $page]);
            self::assertResponseStatusCodeSame(200, 'page='.$page);
        }
        $this->get('/fr/agencies/agence-pages?page[]=2');
        self::assertResponseStatusCodeSame(200);
        $this->get('/fr/agencies/agence-pages', ['page' => '41']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlyTheAgencyAdminEditsItsOwnProfile(): void
    {
        $orgA = $this->createOrganization('agence-a');
        $orgB = $this->createOrganization('agence-b');
        $this->addMember($this->createUser('owner.a@example.test'), $orgA, OrganizationRole::Owner);
        $this->addMember($this->createUser('manager.a@example.test'), $orgA, OrganizationRole::Manager);
        $this->addMember($this->createUser('agent.a@example.test'), $orgA, OrganizationRole::Agent);
        $this->addMember($this->createUser('owner.b@example.test'), $orgB, OrganizationRole::Owner);
        $profileB = '/fr/organizations/'.$orgB->getId()->toRfc4122().'/profile';
        $profileA = '/fr/organizations/'.$orgA->getId()->toRfc4122().'/profile';

        // Anonyme : redirige vers la connexion.
        $this->client->request('GET', $profileA);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));

        // Un manager ou un agent de A ne modifie pas le profil, meme le sien (org.update = proprietaire).
        foreach (['manager.a@example.test', 'agent.a@example.test'] as $email) {
            $this->login($email);
            $this->client->request('GET', $profileA);
            self::assertResponseStatusCodeSame(403, $email);
            $this->client->request('POST', $profileA, ['organization_profile_form' => ['enabled' => '1', 'description' => 'pirate']]);
            self::assertResponseStatusCodeSame(403, $email);
            $this->logout();
        }

        // Le proprietaire de A : son profil oui, celui de B jamais (404, comme pour une agence inexistante), GET comme POST, avec un jeton valide.
        $this->login('owner.a@example.test');
        $crawler = $this->client->request('GET', $profileA);
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $token = (string) $crawler->filter('input[name="organization_profile_form[_token]"]')->attr('value');
        $this->client->request('GET', $profileB);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', $profileB, ['organization_profile_form' => ['enabled' => '1', 'description' => 'pirate', 'areas' => 'x', '_token' => $token]]);
        self::assertResponseStatusCodeSame(404);
        $row = $this->row('SELECT public_profile_enabled, public_description FROM organization WHERE id = :id', ['id' => $orgB->getId()->toRfc4122()]);
        self::assertIsArray($row);
        self::assertFalse((bool) $row['public_profile_enabled']);
        self::assertNull($row['public_description']);

        // Le proprietaire de A modifie SON profil.
        $crawler = $this->client->request('GET', $profileA);
        $this->submitForm($crawler, 'form[name="organization_profile_form"]', [
            'organization_profile_form[enabled]' => true,
            'organization_profile_form[description]' => "Bienvenue\n  chez nous",
            'organization_profile_form[areas]' => "  Tunis \t  Ariana ",
        ]);
        self::assertResponseRedirects($profileA);
        $row = $this->row('SELECT public_profile_enabled, public_description, public_areas FROM organization WHERE id = :id', ['id' => $orgA->getId()->toRfc4122()]);
        self::assertIsArray($row);
        self::assertTrue((bool) $row['public_profile_enabled']);
        self::assertSame("Bienvenue\n  chez nous", $row['public_description']);
        self::assertSame('Tunis Ariana', $row['public_areas'], 'les espaces sont normalises');
        // L'agence B n'a toujours pas de page.
        $this->get('/fr/agencies/agence-b');
        self::assertResponseStatusCodeSame(404);
        $this->get('/fr/agencies/agence-a');
        self::assertResponseStatusCodeSame(200);
    }

    public function testEveryProfileChangeIsAuditedWithBeforeAndAfter(): void
    {
        $orgA = $this->createOrganization('agence-audit');
        $owner = $this->createUser('owner.audit@example.test');
        $this->addMember($owner, $orgA, OrganizationRole::Owner);
        $this->login('owner.audit@example.test');
        $path = '/fr/organizations/'.$orgA->getId()->toRfc4122().'/profile';
        $crawler = $this->client->request('GET', $path);
        $this->submitForm($crawler, 'form[name="organization_profile_form"]', ['organization_profile_form[enabled]' => true, 'organization_profile_form[description]' => 'Texte', 'organization_profile_form[areas]' => 'Sfax']);
        self::assertResponseRedirects($path);

        self::assertSame(1, $this->auditCount('identity.organization.profile_updated', $owner->getId()->toRfc4122(), $orgA->getId()->toRfc4122()));
        $context = json_decode((string) $this->connection->fetchOne("SELECT context FROM audit_log WHERE action = 'identity.organization.profile_updated'"), true);
        self::assertIsArray($context);
        self::assertFalse($context['before']['enabled']);
        self::assertTrue($context['after']['enabled']);
        self::assertSame('Sfax', $context['after']['areas']);
        self::assertSame(5, $context['after']['description_length']);
    }

    public function testTooLongTextsAreRefusedWithAFieldError(): void
    {
        $orgA = $this->createOrganization('agence-longue');
        $this->addMember($this->createUser('owner.long@example.test'), $orgA, OrganizationRole::Owner);
        $this->login('owner.long@example.test');
        $path = '/fr/organizations/'.$orgA->getId()->toRfc4122().'/profile';
        $crawler = $this->client->request('GET', $path);

        // maxlength du navigateur contourne : le serveur borne aussi.
        $form = $crawler->filter('form[name="organization_profile_form"]')->form();
        $values = $form->getPhpValues();
        $values['organization_profile_form']['description'] = str_repeat('é', Organization::PUBLIC_DESCRIPTION_MAX + 1);
        $values['organization_profile_form']['enabled'] = '1';
        $this->client->request('POST', $path, $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('0', (string) $this->connection->fetchOne('SELECT COUNT(*) FROM organization WHERE id = ? AND public_profile_enabled', [$orgA->getId()->toRfc4122()]));
        self::assertSame(0, $this->auditCount('identity.organization.profile_updated'));
    }

    public function testLogoIsReencodedServedOnlyForAnActivatedProfileAndHostileFilesAreRefused(): void
    {
        $orgA = $this->createOrganization('agence-logo');
        $this->addMember($this->createUser('owner.logo@example.test'), $orgA, OrganizationRole::Owner);
        $this->login('owner.logo@example.test');
        $path = '/fr/organizations/'.$orgA->getId()->toRfc4122().'/profile';

        // Fichiers hostiles : refuses, aucun logo.
        foreach (['php' => ImageFixtures::phpScript(), 'svg' => ImageFixtures::svgWithScript(), 'bomb' => ImageFixtures::pngDeclaring(60000, 60000), 'truncated' => ImageFixtures::truncated(ImageFixtures::png(200, 200))] as $label => $bytes) {
            $file = ImageFixtures::tempFile($bytes, 'logo-'.$label.'.png');
            $crawler = $this->client->request('GET', $path);
            $form = $crawler->filter('form[name="organization_profile_form"]')->form(['organization_profile_form[enabled]' => true]);
            $this->attach($form, $file);
            $this->client->submit($form);
            ImageFixtures::removeTempFile($file);
            self::assertResponseStatusCodeSame(422, $label);
            self::assertNull($this->connection->fetchOne('SELECT logo_key FROM organization WHERE id = ?', [$orgA->getId()->toRfc4122()]) ?: null, $label);
        }

        // Image valide (avec EXIF/GPS) : re-encodee, reduite, servie.
        $file = ImageFixtures::tempFile(ImageFixtures::jpegWithGps(1, 1200, 800), 'logo.jpg');
        $crawler = $this->client->request('GET', $path);
        $form = $crawler->filter('form[name="organization_profile_form"]')->form(['organization_profile_form[enabled]' => true]);
        $this->attach($form, $file);
        $this->client->submit($form);
        ImageFixtures::removeTempFile($file);
        self::assertResponseRedirects($path);
        $key = (string) $this->connection->fetchOne('SELECT logo_key FROM organization WHERE id = ?', [$orgA->getId()->toRfc4122()]);
        self::assertMatchesRegularExpression('#\A[0-9a-f]{2}/[0-9a-f]{32}\.jpg\z#', $key);
        $this->storedLogos[] = $key;

        $this->client->request('GET', '/media/agency/agence-logo/logo');
        $response = $this->client->getResponse();
        self::assertResponseStatusCodeSame(200);
        self::assertSame('image/jpeg', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString("default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $bytes = (string) $response->getContent();
        $size = getimagesizefromstring($bytes);
        self::assertIsArray($size);
        self::assertLessThanOrEqual(320, max($size[0], $size[1]), 'logo reduit');
        self::assertNotContains(0xE1, ImageFixtures::jpegMarkers($bytes), 'metadonnees EXIF (APP1) retirees');
        self::assertStringNotContainsString(ImageFixtures::gpsLatitudeBytes(), $bytes);

        $this->get('/fr/agencies/agence-logo');
        self::assertSelectorExists('#agency-logo[src="/media/agency/agence-logo/logo"]');

        // Profil desactive : le logo n'est plus servi (404 identique a une agence inconnue).
        $this->connection->executeStatement('UPDATE organization SET public_profile_enabled = false WHERE id = ?', [$orgA->getId()->toRfc4122()]);
        $this->client->request('GET', '/media/agency/agence-logo/logo');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/media/agency/inconnue/logo');
        self::assertResponseStatusCodeSame(404);
    }
}
