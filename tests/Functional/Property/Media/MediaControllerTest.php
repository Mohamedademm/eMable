<?php

declare(strict_types=1);

namespace App\Tests\Functional\Property\Media;

use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use App\Property\Application\ListingService;
use App\Property\Application\ListingTransitionService;
use App\Property\Application\PropertyService;
use App\Property\Domain\City;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingTransition;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\PropertyDetails;
use App\Property\Domain\PropertyType;
use App\Property\Media\Application\MediaService;
use App\Property\Media\Application\MediaStorage;
use App\Property\Media\Application\ThumbnailGenerator;
use App\Property\Media\Domain\ListingMedia;
use App\Property\Media\Domain\MediaVariant;
use App\Shared\Domain\Money\Money;
use App\Tests\Functional\Identity\IdentityWebTestCase;
use App\Tests\Support\Media\ImageFixtures;
use Symfony\Component\Uid\Uuid;

/**
 * Service des photos : un brouillon est prive (404 pour tout tiers, jamais 403), une annonce publiee est publique
 * et cachable, en-tetes durcis, aucune traversee de chemin. Contenus et en-tetes verifies, pas seulement les codes.
 */
final class MediaControllerTest extends IdentityWebTestCase
{
    private string $mediaRoot;
    private string $alice;
    private string $bob;
    private string $agent;
    private string $assistant;
    private string $bManager;
    private string $moderator;
    private string $listingId;
    private string $mediaId;
    private string $storedBytes;
    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = (string) static::getContainer()->getParameter('app.media_dir');
        self::assertStringContainsString('media_test_', $this->mediaRoot);
        $this->removeTree($this->mediaRoot);

        $alice = $this->createUser('alice-media@example.test');
        $this->createUser('bob-media@example.test');
        $agencyA = $this->createOrganization('media-a');
        $agencyB = $this->createOrganization('media-b');
        $agent = $this->createUser('agent-media@example.test');
        $assistant = $this->createUser('assistant-media@example.test');
        $manager = $this->createUser('manager-media@example.test');
        $bManager = $this->createUser('bmanager-media@example.test');
        $this->createUser('moderator-media@example.test', true, ['ROLE_MODERATOR']);
        $this->addMember($agent, $agencyA, OrganizationRole::Agent);
        $this->addMember($assistant, $agencyA, OrganizationRole::Assistant);
        $this->addMember($manager, $agencyA, OrganizationRole::Manager);
        $this->addMember($bManager, $agencyB, OrganizationRole::Manager);
        [$this->alice, $this->bob, $this->agent, $this->assistant, $this->bManager, $this->moderator] = [
            'alice-media@example.test', 'bob-media@example.test', 'agent-media@example.test', 'assistant-media@example.test', 'bmanager-media@example.test', 'moderator-media@example.test',
        ];

        [$this->listingId, $this->mediaId] = $this->draftWithPhoto($alice, null);
        $this->storedBytes = $this->storage()->read($this->media($this->mediaId)->storageKey(MediaVariant::Large));
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->mediaRoot);
        parent::tearDown();
    }

    public function testTheOwnerSeesTheDraftPhotoWithHardenedHeaders(): void
    {
        $this->actAs($this->alice);
        $this->client->request('GET', $this->url());

        self::assertResponseStatusCodeSame(200);
        $response = $this->client->getResponse();
        self::assertSame('image/jpeg', $response->headers->get('Content-Type'));
        self::assertSame($this->storedBytes, $this->body(), 'the body is exactly the stored (re-encoded) image');
        self::assertSame((string) \strlen($this->storedBytes), $response->headers->get('Content-Length'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('inline; filename=photo-'.$this->mediaId.'.jpg', $response->headers->get('Content-Disposition'));
        self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        $cache = (string) $response->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cache);
        self::assertStringContainsString('no-store', $cache);
        self::assertStringNotContainsString('public', $cache);
        self::assertNull($response->headers->get('ETag'), 'a private photo gets no validator a shared cache could reuse');
    }

    public function testEveryoneElseGetsNotFoundForADraftPhotoNeverForbidden(): void
    {
        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(404, 'anonymous: not a redirect to the login page, not a 403');
        self::assertNotSame($this->storedBytes, $this->body());

        foreach ([$this->bob, $this->bManager, $this->moderator, $this->agent] as $email) {
            $this->actAs($email);
            $this->client->request('GET', $this->url());
            self::assertResponseStatusCodeSame(404, $email);
            self::assertNotSame($this->storedBytes, $this->body(), $email);
            self::assertStringNotContainsString($this->listingId, $this->body(), $email.' learns nothing about the listing');
        }
    }

    public function testAnUnknownPhotoAndAForbiddenPhotoAreIndistinguishable(): void
    {
        $this->actAs($this->bob);
        $this->client->request('GET', $this->url());
        $forbidden = [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->headers->get('Content-Type')];
        $this->client->request('GET', $this->url(Uuid::v7()->toRfc4122()));
        $unknown = [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->headers->get('Content-Type')];

        self::assertSame($unknown, $forbidden);
    }

    public function testAgencyStaffSeeTheirAgencyDraftsAndNobodyElseDoes(): void
    {
        $agencyA = $this->em->getRepository(Organization::class)->findOneBy(['slug' => 'media-a']);
        self::assertNotNull($agencyA);
        [$listingId, $mediaId] = $this->draftWithPhoto($this->user($this->agent), $agencyA);

        foreach ([$this->agent => 200, $this->assistant => 200, $this->bManager => 404, $this->alice => 404, $this->bob => 404] as $email => $status) {
            $this->actAs($email);
            $this->client->request('GET', $this->url($mediaId));
            self::assertResponseStatusCodeSame($status, $email.' on listing '.$listingId);
        }
    }

    public function testAModeratorSeesPhotosOnlyOnceTheListingLeavesTheDraftStage(): void
    {
        $this->actAs($this->moderator);
        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(404, 'drafts are private to their authors');

        $this->transition($this->listingId, ListingTransition::Submit, $this->alice);
        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->storedBytes, $this->body());
        self::assertStringContainsString('private', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testAPublishedPhotoIsPublicAndCacheableForEveryone(): void
    {
        $this->publish();

        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(200);
        $response = $this->client->getResponse();
        self::assertSame($this->storedBytes, $this->body());
        $cache = (string) $response->headers->get('Cache-Control');
        self::assertStringContainsString('public', $cache);
        self::assertStringContainsString('max-age=3600', $cache);
        self::assertStringNotContainsString('private', $cache);
        self::assertStringNotContainsString('no-store', $cache);
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        $etag = (string) $response->headers->get('ETag');
        self::assertNotSame('', $etag);

        $this->client->request('GET', $this->url(), server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);
        self::assertSame('', $this->body(), 'a revalidation sends no body');

        // Connecte, la meme photo publique reste publique.
        $this->actAs($this->bob);
        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('public', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testAPhotoDisappearsAgainWhenItsListingIsWithdrawn(): void
    {
        $this->publish();
        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(200);

        $this->transition($this->listingId, ListingTransition::Suspend, $this->moderator, 'Signalement');
        $this->actAs(null);
        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(404);

        $this->actAs($this->alice);
        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(200, 'its author still sees it');
    }

    public function testAPublishedPhotoIsNoLongerServedToThePublicOnceTheListingHasExpiredEvenBeforeTheExpiryTaskRan(): void
    {
        $this->publish();
        $this->actAs(null);
        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(200);

        // Le statut reste "published" (la tache d'expiration n'a pas tourne) mais la date de fin est passee.
        $this->connection->executeStatement("UPDATE listing SET published_at = now() - interval '91 days', expires_at = now() - interval '1 hour' WHERE id = ?", [$this->listingId]);
        $this->em->clear();
        self::assertSame('published', $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$this->listingId]));

        foreach ([null, $this->bob] as $visitor) {
            $this->actAs($visitor);
            foreach (['thumb', 'medium', 'large'] as $variant) {
                $this->client->request('GET', $this->url(null, $variant));
                self::assertResponseStatusCodeSame(404, ($visitor ?? 'anonyme').' '.$variant);
                self::assertStringNotContainsString($this->storedBytes, $this->body());
            }
        }

        // Son auteur la voit encore, mais jamais mise en cache publique.
        $this->actAs($this->alice);
        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->storedBytes, $this->body());
        $cache = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cache);
        self::assertStringNotContainsString('public', $cache);
    }

    public function testVariantsFallBackToTheStoredImageUntilTheThumbnailsExist(): void
    {
        $this->publish();

        $this->client->request('GET', $this->url($this->mediaId, 'thumb'));
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->storedBytes, $this->body(), 'thumbnails not produced yet: the stored image is served');
        $cache = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringNotContainsString('public', $cache, 'the fallback is never cached under the thumbnail URL');
        self::assertStringContainsString('no-cache', $cache);

        static::getContainer()->get(ThumbnailGenerator::class)->generate($this->mediaId);

        foreach (['thumb' => 320, 'medium' => 960] as $variant => $maxSide) {
            $this->client->request('GET', $this->url($this->mediaId, $variant));
            self::assertResponseStatusCodeSame(200);
            $size = getimagesizefromstring($this->body());
            self::assertIsArray($size);
            self::assertLessThanOrEqual($maxSide, max($size[0], $size[1]), $variant);
            self::assertStringContainsString('public', (string) $this->client->getResponse()->headers->get('Cache-Control'), $variant);
            self::assertNotSame($this->client->getResponse()->headers->get('ETag'), null);
        }
    }

    public function testADraftThumbnailFallbackIsNeverStoredByAnyCache(): void
    {
        $this->actAs($this->alice);

        $this->client->request('GET', $this->url($this->mediaId, 'thumb'));

        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->storedBytes, $this->body(), 'thumbnails not produced yet: the stored image is served');
        $cache = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cache);
        self::assertStringContainsString('no-store', $cache, 'a non-public listing photo must not be kept, even as a fallback');
        self::assertStringNotContainsString('public', $cache);
    }

    public function testAMissingFileOnDiskIsNotFoundNotAServerError(): void
    {
        $this->removeTree($this->mediaRoot);
        $this->actAs($this->alice);

        $this->client->request('GET', $this->url());

        self::assertResponseStatusCodeSame(404);
    }

    public function testMalformedOrHostileUrlsAreNotFoundAndNeverTouchTheFileSystem(): void
    {
        $this->actAs($this->alice);
        foreach ([
            '/media/not-a-uuid/large',
            '/media/'.$this->mediaId.'/original',
            '/media/'.$this->mediaId.'/large.php',
            '/media/'.$this->mediaId.'/..%2f..%2f..%2fetc%2fpasswd',
            '/media/'.$this->mediaId.'/../../../etc/passwd',
            '/media/..%2f..%2f..%2fetc%2fpasswd/large',
            '/media/'.$this->mediaId.'%00/large',
            '/media/'.str_repeat('a', 300).'/large',
            '/media//large',
            '/media/'.$this->mediaId,
            '/media/'.$this->mediaId.'/large/extra',
        ] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
            self::assertNotSame($this->storedBytes, $this->body(), $path);
        }
    }

    public function testOnlyReadingIsAllowed(): void
    {
        $this->actAs($this->alice);
        foreach (['POST', 'PUT', 'DELETE', 'PATCH'] as $method) {
            $this->client->request($method, $this->url());
            self::assertResponseStatusCodeSame(405, $method);
        }
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM listing_media WHERE id = ?', [$this->mediaId]));
    }

    // --- Donnees ---------------------------------------------------------------------------

    private ?string $loggedAs = null;

    /**
     * Change d'utilisateur (null : visiteur anonyme).
     */
    private function actAs(?string $email): void
    {
        if ($email === $this->loggedAs) {
            return;
        }
        if (null !== $this->loggedAs) {
            $this->logout();
            $this->loggedAs = null;
        }
        if (null !== $email) {
            $this->login($email);
            $this->loggedAs = $email;
        }
    }

    private function url(?string $mediaId = null, string $variant = 'large'): string
    {
        return '/media/'.($mediaId ?? $this->mediaId).'/'.$variant;
    }

    private function body(): string
    {
        return $this->client->getInternalResponse()->getContent();
    }

    private function storage(): MediaStorage
    {
        return static::getContainer()->get(MediaStorage::class);
    }

    private function media(string $id): ListingMedia
    {
        $media = $this->em->find(ListingMedia::class, Uuid::fromString($id));
        self::assertNotNull($media);

        return $media;
    }

    private function user(string $email): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user);

        return $user;
    }

    /**
     * Cree un bien complet + un brouillon complet + une photo ; retourne [id d'annonce, id de photo].
     *
     * @return array{string, string}
     */
    private function draftWithPhoto(User $owner, ?Organization $organization): array
    {
        $container = static::getContainer();
        $type = $this->em->getRepository(PropertyType::class)->findOneBy(['code' => 'apartment']);
        $city = $this->em->getRepository(City::class)->findOneBy(['code' => 'tunis-ville']);
        self::assertNotNull($type);
        self::assertNotNull($city);

        $property = $container->get(PropertyService::class)->create($owner, $organization, $type, $city);
        $container->get(PropertyService::class)->changeDetails($owner, $property, new PropertyDetails(livingArea: 90, rooms: 3, bedrooms: 2, bathrooms: 1));
        $listing = $container->get(ListingService::class)->createDraft(
            $owner,
            $property,
            Operation::Sale,
            'Bel appartement lumineux a Tunis',
            'Appartement de trois pieces au deuxieme etage, proche des commerces et des transports.',
            Price::fixed(Money::of(250_000_000 + ++$this->counter * 1_000, 'TND')),
        );
        $container->get(ListingService::class)->changeContact($owner, $listing, 'Contact Test', '+21620123456', null);
        $media = $container->get(MediaService::class)->uploadBytes($owner, $listing, ImageFixtures::jpeg(1400, 700));

        return [$listing->getId()->toRfc4122(), $media->getId()->toRfc4122()];
    }

    private function transition(string $listingId, ListingTransition $transition, ?string $actorEmail, ?string $reason = null): void
    {
        $listing = $this->em->find(Listing::class, Uuid::fromString($listingId));
        self::assertNotNull($listing);
        $actor = null === $actorEmail ? null : $this->user($actorEmail);
        static::getContainer()->get(ListingTransitionService::class)->apply($listing, $transition, $actor, $reason);
    }

    private function publish(): void
    {
        $this->transition($this->listingId, ListingTransition::Submit, $this->alice);
        $this->transition($this->listingId, ListingTransition::StartModeration, null);
        $this->transition($this->listingId, ListingTransition::Publish, $this->moderator);
    }

    private function removeTree(string $path): void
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
