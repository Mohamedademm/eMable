<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Moderation;

use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Property\Application\ListingModerationService;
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
use App\Tests\Functional\Admin\Shell\AdminWebTestCase;
use App\Tests\Support\Media\ImageFixtures;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * Base des tests des ecrans de moderation (Lot 3.C1), sur la base de TEST (transaction annulee a la fin).
 * Acteurs fictifs en @example.test : un moderateur (MFA actif), un second moderateur, un agent de support, deux
 * particuliers. Les annonces sont creees par les services du domaine (comme le feraient les ecrans du Lot 2) ;
 * les pages sont lues dans leur CONTENU (HTML), jamais seulement par leur code HTTP.
 */
abstract class ModerationWebTestCase extends AdminWebTestCase
{
    protected const OWNER = 'owner-mod@example.test';
    protected const OTHER_OWNER = 'other-owner-mod@example.test';

    protected User $moderator;
    protected User $moderatorB;
    protected string $mediaRoot;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = (string) static::getContainer()->getParameter('app.media_dir');
        self::assertStringContainsString('media_test_', $this->mediaRoot);
        $this->removeTree($this->mediaRoot);

        $this->createUser(self::OWNER);
        $this->createUser(self::OTHER_OWNER);
        $this->moderator = $this->createPlatformUser('moderator-a-mod@example.test', [RoleCatalog::ROLE_MODERATOR]);
        $this->moderatorB = $this->createPlatformUser('moderator-b-mod@example.test', [RoleCatalog::ROLE_MODERATOR]);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->mediaRoot);
        $this->client->restart();
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function user(string $email): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user, $email);

        return $user;
    }

    /**
     * Annonce complete (photo comprise) amenee a "soumise" (ou "en moderation") ; `draft` la laisse en brouillon.
     * Le prix change a chaque appel : une meme empreinte chez un meme proprietaire est refusee comme doublon (L2-h).
     *
     * @param array{title?: string, description?: string, price?: int, state?: string, city?: string, photo?: bool} $options state : draft | submitted | in_moderation
     */
    protected function listingOf(string $ownerEmail, array $options = []): string
    {
        $container = static::getContainer();
        $owner = $this->user($ownerEmail);
        ++$this->sequence;

        $type = $this->em->getRepository(PropertyType::class)->findOneBy(['code' => 'apartment']);
        $cityCode = $options['city'] ?? 'tunis-ville';
        $city = $this->em->getRepository(City::class)->findOneBy(['code' => $cityCode]);
        $district = 'tunis-ville' === $cityCode ? $this->em->getRepository(District::class)->findOneBy(['code' => 'tunis-lac-1']) : null;
        self::assertNotNull($type);
        self::assertNotNull($city);

        $property = $container->get(PropertyService::class)->create($owner, null, $type, $city, $district);
        $container->get(PropertyService::class)->changeDetails($owner, $property, new PropertyDetails(livingArea: 90, rooms: 3, bedrooms: 2, bathrooms: 1));
        $listing = $container->get(ListingService::class)->createDraft(
            $owner,
            $property,
            Operation::Sale,
            $options['title'] ?? 'Bel appartement lumineux a Tunis '.$this->sequence,
            $options['description'] ?? 'Appartement de trois pieces au deuxieme etage, proche des commerces et des transports.',
            Price::fixed(Money::of($options['price'] ?? (250_000_000 + $this->sequence * 1_000), 'TND')),
        );
        $container->get(ListingService::class)->changeContact($owner, $listing, 'Contact Test', '+21620123456', null);
        if ($options['photo'] ?? true) {
            $container->get(MediaService::class)->uploadBytes($owner, $listing, ImageFixtures::jpeg(1400, 700));
        }

        $id = $listing->getId()->toRfc4122();
        $state = $options['state'] ?? 'in_moderation';
        if ('draft' !== $state) {
            $this->apply($id, ListingTransition::Submit, $owner);
        }
        if ('in_moderation' === $state) {
            $this->apply($id, ListingTransition::StartModeration, null);
        }

        return $id;
    }

    protected function apply(string $listingId, ListingTransition $transition, ?User $actor, ?string $reason = null): void
    {
        $listing = $this->em->find(Listing::class, Uuid::fromString($listingId));
        self::assertNotNull($listing);
        static::getContainer()->get(ListingTransitionService::class)->apply($listing, $transition, $actor, $reason);
    }

    /**
     * Decision par le SERVICE (second moderateur, simulation d'une course).
     */
    protected function publishAs(User $moderator, string $listingId): void
    {
        $listing = $this->em->find(Listing::class, Uuid::fromString($listingId));
        self::assertNotNull($listing);
        static::getContainer()->get(ListingModerationService::class)->publish($listing, $moderator, $listing->getVersion());
    }

    /**
     * @return array<string, mixed>
     */
    protected function listingRow(string $listingId): array
    {
        $row = $this->row('SELECT * FROM listing WHERE id = :id', ['id' => $listingId]);
        self::assertIsArray($row, 'annonce '.$listingId);

        return $row;
    }

    protected function statusOf(string $listingId): string
    {
        return (string) $this->listingRow($listingId)['status'];
    }

    protected function historyCount(string $listingId): int
    {
        return $this->countRows('SELECT COUNT(*) FROM listing_status_history WHERE listing_id = :id', ['id' => $listingId]);
    }

    protected function reviewUrl(string $listingId): string
    {
        return '/fr/admin/moderation/'.$listingId;
    }

    protected function openReview(string $listingId): Crawler
    {
        return $this->client->request('GET', $this->reviewUrl($listingId));
    }

    protected function formToken(Crawler $page, string $action): string
    {
        $node = $page->filter('#form-'.$action.' input[name="_token"]');
        self::assertCount(1, $node, 'formulaire '.$action.' absent de la fiche');

        return (string) $node->attr('value');
    }

    protected function formVersion(Crawler $page, string $action): string
    {
        return (string) $page->filter('#form-'.$action.' input[name="version"]')->attr('value');
    }

    protected function body(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * Texte de la page (sans balises) tel que le voit le moderateur.
     */
    protected function pageText(): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $this->client->getCrawler()->filter('body')->text('', true)));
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
