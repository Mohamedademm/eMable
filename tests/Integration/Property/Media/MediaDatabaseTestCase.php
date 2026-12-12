<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property\Media;

use App\Identity\Domain\User;
use App\Property\Application\ActorAccess;
use App\Property\Domain\Listing;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Media\Application\GenerateThumbnails;
use App\Property\Media\Application\MediaService;
use App\Property\Media\Application\MediaStorage;
use App\Property\Media\Application\ThumbnailGenerator;
use App\Property\Media\Domain\ListingMedia;
use App\Property\Media\Infrastructure\Doctrine\ListingMediaRepository;
use App\Property\Media\Infrastructure\Image\GdImageProcessor;
use App\Property\Media\Infrastructure\Image\ImageInspector;
use App\Shared\Domain\Money\Money;
use App\Shared\Infrastructure\Audit\AuditLogger;
use App\Tests\Integration\Property\PropertyDatabaseTestCase;
use App\Tests\Support\Media\ImageFixtures;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Base des tests de medias : base de TEST (transaction annulee) + dossier de medias de TEST (vide avant et apres chaque test).
 */
abstract class MediaDatabaseTestCase extends PropertyDatabaseTestCase
{
    protected string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = (string) self::getContainer()->getParameter('app.media_dir');
        self::assertStringContainsString('media_test_', $this->mediaRoot, 'tests never touch the development storage');
        $this->removeTree($this->mediaRoot);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->mediaRoot);
        parent::tearDown();
    }

    protected function mediaService(): MediaService
    {
        return self::getContainer()->get(MediaService::class);
    }

    protected function storage(): MediaStorage
    {
        return self::getContainer()->get(MediaStorage::class);
    }

    protected function mediaRepository(): ListingMediaRepository
    {
        return self::getContainer()->get(ListingMediaRepository::class);
    }

    protected function thumbnails(): ThumbnailGenerator
    {
        return self::getContainer()->get(ThumbnailGenerator::class);
    }

    /**
     * Un service de medias identique au vrai, mais avec UN autre stockage (ex. un stockage qui echoue ou qui espionne).
     */
    protected function mediaServiceWith(MediaStorage $storage): MediaService
    {
        $container = self::getContainer();

        return new MediaService(
            $this->em,
            $this->mediaRepository(),
            $storage,
            $container->get(ImageInspector::class),
            $container->get(GdImageProcessor::class),
            $container->get(ActorAccess::class),
            $container->get(AuditLogger::class),
            $container->get(ClockInterface::class),
            $container->get(MessageBusInterface::class),
            new NullLogger(),
        );
    }

    private int $drafts = 0;

    /**
     * Brouillon complet d'un NOUVEAU bien ; le prix change a chaque appel (sinon l'empreinte anti-doublon bloque la soumission).
     */
    protected function draft(?User $owner = null): Listing
    {
        $owner ??= $this->alice;
        $price = Price::fixed(Money::of(250_000_000 + ++$this->drafts * 1_000, 'TND'));

        return $this->createDraft($owner, $this->createProperty($owner), Operation::Sale, $price, withPhoto: false);
    }

    protected function upload(User $actor, Listing $listing, ?string $bytes = null, ?string $caption = null): ListingMedia
    {
        return $this->mediaService()->uploadBytes($actor, $listing, $bytes ?? ImageFixtures::jpeg(), $caption);
    }

    /**
     * @return list<string> fichiers stockes (chemins relatifs a la racine, separateur "/")
     */
    protected function storedFiles(): array
    {
        $files = [];
        if (!is_dir($this->mediaRoot)) {
            return [];
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->mediaRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), \strlen($this->mediaRoot) + 1));
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @return list<array{id: string, position: int, primary: bool, caption: ?string}> lignes REELLES de la base, dans l'ordre
     */
    protected function rows(Listing $listing): array
    {
        /** @var list<array{id: string, position: int|string, is_primary: bool, caption: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT id, position, is_primary, caption FROM listing_media WHERE listing_id = ? ORDER BY position, created_at, id', [$listing->getId()->toRfc4122()]);

        return array_map(static fn (array $row): array => ['id' => (string) $row['id'], 'position' => (int) $row['position'], 'primary' => (bool) $row['is_primary'], 'caption' => $row['caption']], $rows);
    }

    /**
     * @return list<GenerateThumbnails>
     */
    protected function queuedThumbnailMessages(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $messages = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof GenerateThumbnails) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    protected function countAuditFor(string $action, Listing $listing): int
    {
        return $this->countAudit($action, $listing);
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
