<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property;

use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use App\Property\Application\ListingService;
use App\Property\Application\ListingTransitionService;
use App\Property\Application\PropertyService;
use App\Property\Domain\City;
use App\Property\Domain\District;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingTransition;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\PropertyDetails;
use App\Property\Domain\PropertyType;
use App\Property\Media\Application\MediaService;
use App\Shared\Domain\Money\Money;
use App\Tests\Functional\Identity\IdentityWebTestCase;
use App\Tests\Support\Media\ImageFixtures;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

/**
 * Base des tests fonctionnels du parcours proprietaire (Lot 2.C), sur la base de TEST (transaction annulee a la fin).
 *
 * Acteurs (tous en @example.test) : alice et bob (particuliers), agence A (owner, manager, agent, assistant),
 * agence B (manager), moderateur de plateforme. Les pages sont lues dans leur CONTENU (HTML), pas seulement leur code.
 */
abstract class PropertyWebTestCase extends IdentityWebTestCase
{
    protected const ALICE = 'alice-own@example.test';
    protected const BOB = 'bob-own@example.test';
    protected const A_OWNER = 'a-owner-own@example.test';
    protected const A_MANAGER = 'a-manager-own@example.test';
    protected const A_AGENT = 'a-agent-own@example.test';
    protected const A_ASSISTANT = 'a-assistant-own@example.test';
    protected const B_MANAGER = 'b-manager-own@example.test';
    protected const MODERATOR = 'moderator-own@example.test';

    protected string $agencyA;
    protected string $agencyB;
    protected string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = (string) static::getContainer()->getParameter('app.media_dir');
        self::assertStringContainsString('media_test_', $this->mediaRoot);
        $this->removeTree($this->mediaRoot);

        foreach ([self::ALICE, self::BOB] as $email) {
            $this->createUser($email);
        }
        $this->createUser(self::MODERATOR, true, ['ROLE_MODERATOR']);
        $agencyA = $this->createOrganization('own-a');
        $agencyB = $this->createOrganization('own-b');
        $this->agencyA = $agencyA->getId()->toRfc4122();
        $this->agencyB = $agencyB->getId()->toRfc4122();
        foreach ([
            [self::A_OWNER, $agencyA, OrganizationRole::Owner],
            [self::A_MANAGER, $agencyA, OrganizationRole::Manager],
            [self::A_AGENT, $agencyA, OrganizationRole::Agent],
            [self::A_ASSISTANT, $agencyA, OrganizationRole::Assistant],
            [self::B_MANAGER, $agencyB, OrganizationRole::Manager],
        ] as [$email, $agency, $role]) {
            $this->addMember($this->createUser($email), $agency, $role);
        }
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->mediaRoot);
        // Libere les pages gardees par le navigateur : ces suites font des milliers de requetes dans un seul processus.
        $this->client->restart();
        gc_collect_cycles();
        parent::tearDown();
    }

    // --- Navigation -----------------------------------------------------------------------

    /**
     * Ouvre une nouvelle session pour cet utilisateur (cookies effaces, connexion par le vrai formulaire).
     */
    protected function actAs(string $email): void
    {
        $this->client->restart();
        $this->login($email);
        self::assertTrue($this->isLoggedIn(), 'connexion de '.$email);
    }

    protected function anonymous(): void
    {
        $this->client->restart();
    }

    protected function get(string $path): Crawler
    {
        return $this->client->request('GET', $path);
    }

    protected function body(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * @phpstan-impure
     */
    protected function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * Identifiant d'annonce contenu dans l'adresse de la redirection recue (`/my-listings/<id>/...`).
     */
    protected function redirectedListingId(): string
    {
        $location = (string) $this->client->getResponse()->headers->get('Location');
        if (1 !== preg_match('#/my-listings/([0-9a-f-]{36})/#', $location, $matches)) {
            self::fail('redirection vers une annonce attendue, recu : '.$location);
        }

        return $matches[1];
    }

    /**
     * Valeur d'une seule colonne (la requete doit renvoyer une ligne).
     *
     * @param array<string, mixed> $params
     */
    protected function cell(string $sql, array $params = []): mixed
    {
        $row = $this->row($sql, $params);
        self::assertIsArray($row, $sql);

        return array_values($row)[0] ?? null;
    }

    /**
     * Texte de la page sans balises (pour verifier ce que voit l'utilisateur).
     */
    protected function pageText(): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $this->client->getCrawler()->filter('main')->text('', true)));
    }

    // --- Donnees (par les services, comme le feraient d'autres modules) -----------------------

    protected function user(string $email): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user, $email);

        return $user;
    }

    /**
     * Brouillon COMPLET (type, ville, surface, pieces, titre, description, prix, contact) cree par $email ;
     * `$photo` ajoute une photo. Retourne l'identifiant de l'annonce.
     *
     * @param array{title?: string, price?: int, operation?: Operation, photo?: bool, district?: string|null, area?: int} $options
     */
    protected function draftFor(string $email, ?string $agencyId = null, array $options = []): string
    {
        $container = static::getContainer();
        $actor = $this->user($email);
        $organization = null === $agencyId ? null : $this->em->find(\App\Identity\Domain\Organization::class, Uuid::fromString($agencyId));
        $operation = $options['operation'] ?? Operation::Sale;

        $type = $this->em->getRepository(PropertyType::class)->findOneBy(['code' => 'apartment']);
        $city = $this->em->getRepository(City::class)->findOneBy(['code' => 'tunis-ville']);
        $districtCode = \array_key_exists('district', $options) ? $options['district'] : 'tunis-lac-1';
        $district = null === $districtCode ? null : $this->em->getRepository(District::class)->findOneBy(['code' => $districtCode]);
        self::assertNotNull($type);
        self::assertNotNull($city);

        $property = $container->get(PropertyService::class)->create($actor, $organization, $type, $city, $district);
        $container->get(PropertyService::class)->changeDetails($actor, $property, new PropertyDetails(livingArea: $options['area'] ?? 90, rooms: 3, bedrooms: 2, bathrooms: 1));
        $price = Operation::Rent === $operation
            ? Price::fixed(Money::of($options['price'] ?? 900_000, 'TND'), \App\Property\Domain\RentPeriod::Month)
            : Price::fixed(Money::of($options['price'] ?? 250_000_000, 'TND'));
        $listing = $container->get(ListingService::class)->createDraft(
            $actor,
            $property,
            $operation,
            $options['title'] ?? 'Bel appartement lumineux a Tunis',
            'Appartement de trois pieces au deuxieme etage, proche des commerces et des transports.',
            $price,
        );
        $container->get(ListingService::class)->changeContact($actor, $listing, 'Contact Test', '+21620123456', null);
        if ($options['photo'] ?? true) {
            $container->get(MediaService::class)->uploadBytes($actor, $listing, ImageFixtures::jpeg(1400, 700));
        }

        return $listing->getId()->toRfc4122();
    }

    protected function transition(string $listingId, ListingTransition $transition, ?string $actorEmail, ?string $reason = null): void
    {
        $listing = $this->em->find(Listing::class, Uuid::fromString($listingId));
        self::assertNotNull($listing);
        static::getContainer()->get(ListingTransitionService::class)->apply($listing, $transition, null === $actorEmail ? null : $this->user($actorEmail), $reason);
    }

    /**
     * @return array<string, mixed>
     */
    protected function listingRow(string $listingId): array
    {
        $row = $this->row('SELECT l.*, p.owner_id, p.organization_id, p.reference AS property_reference FROM listing l JOIN property p ON p.id = l.property_id WHERE l.id = :id', ['id' => $listingId]);
        self::assertIsArray($row, 'annonce '.$listingId);

        return $row;
    }

    protected function statusOf(string $listingId): string
    {
        return (string) $this->listingRow($listingId)['status'];
    }

    protected function listingCount(): int
    {
        return $this->countRows('SELECT COUNT(*) FROM listing');
    }

    protected function propertyCount(): int
    {
        return $this->countRows('SELECT COUNT(*) FROM property');
    }

    protected function mediaCount(string $listingId): int
    {
        return $this->countRows('SELECT COUNT(*) FROM listing_media WHERE listing_id = :id', ['id' => $listingId]);
    }

    // --- Formulaires de l'assistant ------------------------------------------------------------

    public const FORM_NAMES = [
        'type' => 'type_form',
        'location' => 'location_form',
        'details' => 'details_form',
        'description' => 'description_form',
        'contact' => 'contact_form',
    ];

    /**
     * Ouvre l'etape, lit son jeton CSRF puis envoie les champs (comme le navigateur) ; retourne le Crawler de la reponse.
     *
     * @param array<string, mixed> $fields
     */
    protected function postStep(string $listingId, string $step, array $fields, bool $autosave = false): Crawler
    {
        $page = $this->get('/fr/my-listings/'.$listingId.'/edit/'.$step);
        self::assertSame(200, $this->httpStatus(), 'etape '.$step);
        $name = self::FORM_NAMES[$step];
        $token = $page->filter('input[name="'.$name.'[_token]"]')->attr('value');

        return $this->client->request(
            'POST',
            '/fr/my-listings/'.$listingId.'/edit/'.$step,
            [$name => ['_token' => $token] + $fields],
            [],
            $autosave ? ['HTTP_X_AUTOSAVE' => '1'] : [],
        );
    }

    /**
     * Jeton CSRF d'un formulaire d'action lu dans la page "Mes annonces" / media / recapitulatif.
     */
    protected function tokenIn(Crawler $page, string $formSelector): string
    {
        $node = $page->filter($formSelector.' input[name="_token"]');
        self::assertGreaterThan(0, $node->count(), 'jeton absent de '.$formSelector);

        return (string) $node->first()->attr('value');
    }

    /**
     * Envoie des photos par le formulaire d'envoi de l'etape "Photos" ; retourne les chemins temporaires a nettoyer.
     *
     * @param list<array{0: string, 1: string}> $files liste de [octets, nom]
     */
    protected function uploadPhotos(string $listingId, array $files, ?string $token = null): void
    {
        if (null === $token) {
            $page = $this->get('/fr/my-listings/'.$listingId.'/edit/media');
            self::assertSame(200, $this->httpStatus());
            $token = $this->tokenIn($page, '#media-upload-form');
        }

        $paths = [];
        $uploaded = [];
        foreach ($files as [$bytes, $name]) {
            $path = ImageFixtures::tempFile($bytes, (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name));
            $paths[] = $path;
            $uploaded[] = new UploadedFile($path, $name, null, null, true);
        }
        try {
            $this->client->request('POST', '/fr/my-listings/'.$listingId.'/media', ['_token' => $token], ['photos' => $uploaded]);
        } finally {
            foreach ($paths as $path) {
                ImageFixtures::removeTempFile($path);
            }
        }
    }

    /**
     * Texte d'interface non traduit (cle brute affichee) : les trois langues doivent tout traduire.
     *
     * @return list<string>
     */
    protected static function untranslatedKeys(string $html): array
    {
        $text = (string) preg_replace('/<(script|style)\b.*?<\/\1>/is', ' ', $html);
        $text = strip_tags($text);
        preg_match_all('/\b(?:wizard|property|listing|account|org|form|identity)\.[a-z0-9_]+(?:\.[a-z0-9_]+)+\b/i', $text, $matches);

        return array_values(array_unique($matches[0]));
    }

    protected function removeTree(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $this->removeTree($path.\DIRECTORY_SEPARATOR.$entry);
        }
        @rmdir($path);
    }
}
