<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property\Media;

use App\Property\Media\Application\GenerateThumbnails;
use App\Property\Media\Application\GenerateThumbnailsHandler;
use App\Property\Media\Application\MediaStorageException;
use App\Property\Media\Domain\MediaVariant;
use App\Tests\Support\Media\ImageFixtures;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * Miniatures asynchrones : produites a partir de l'image stockee, idempotentes, tolerantes aux suppressions.
 */
final class ThumbnailGenerationTest extends MediaDatabaseTestCase
{
    public function testThumbnailsAreProducedMarkedReadyAndNeverLargerThanTheirLimit(): void
    {
        $listing = $this->draft();
        $media = $this->upload($this->alice, $listing, ImageFixtures::jpeg(2000, 1000));

        self::assertTrue($this->thumbnails()->generate($media->getId()->toRfc4122()));

        self::assertTrue($media->areThumbnailsReady());
        self::assertNotNull($this->connection->fetchOne('SELECT thumbnails_ready_at FROM listing_media WHERE id = ?', [$media->getId()->toRfc4122()]));
        foreach ([[MediaVariant::Thumb, 320, 160], [MediaVariant::Medium, 960, 480]] as [$variant, $width, $height]) {
            $bytes = $this->storage()->read($media->storageKey($variant));
            $size = getimagesizefromstring($bytes);
            self::assertIsArray($size);
            self::assertSame([$width, $height], [$size[0], $size[1]], $variant->value);
            self::assertStringNotContainsString('Exif', $bytes);
        }
        self::assertSame([2000, 1000], \array_slice((array) getimagesizefromstring($this->storage()->read($media->storageKey(MediaVariant::Large))), 0, 2), 'the stored original is untouched');
    }

    public function testGenerationIsIdempotent(): void
    {
        $media = $this->upload($this->alice, $this->draft());
        $id = $media->getId()->toRfc4122();

        self::assertTrue($this->thumbnails()->generate($id));
        $thumb = $this->storage()->read($media->storageKey(MediaVariant::Thumb));

        self::assertFalse($this->thumbnails()->generate($id), 'second run: nothing to do');
        self::assertSame($thumb, $this->storage()->read($media->storageKey(MediaVariant::Thumb)));
        self::assertCount(3, $this->storedFiles());
    }

    public function testAMissingVariantIsRegeneratedEvenIfThePhotoIsMarkedReady(): void
    {
        $media = $this->upload($this->alice, $this->draft());
        $id = $media->getId()->toRfc4122();
        $this->thumbnails()->generate($id);
        $this->storage()->delete($media->storageKey(MediaVariant::Medium));

        self::assertTrue($this->thumbnails()->generate($id));
        self::assertTrue($this->storage()->exists($media->storageKey(MediaVariant::Medium)));
    }

    public function testAPhotoDeletedBeforeTheTaskRunsIsSimplyIgnored(): void
    {
        $listing = $this->draft();
        $media = $this->upload($this->alice, $listing);
        $id = $media->getId()->toRfc4122();
        $this->mediaService()->delete($this->alice, $listing, $id);

        self::assertFalse($this->thumbnails()->generate($id));
        self::assertFalse($this->thumbnails()->generate(Uuid::v7()->toRfc4122()));
        self::assertFalse($this->thumbnails()->generate('not-a-uuid'));
        self::assertSame([], $this->storedFiles(), 'no thumbnail is resurrected for a deleted photo');
    }

    public function testAMissingOriginalIsATransientFailureThatMessengerWillRetry(): void
    {
        $media = $this->upload($this->alice, $this->draft());
        $this->storage()->delete($media->storageKey(MediaVariant::Large));

        $this->expectException(MediaStorageException::class);
        $this->thumbnails()->generate($media->getId()->toRfc4122());
    }

    public function testAnUndecodableStoredImageIsAPermanentFailure(): void
    {
        $media = $this->upload($this->alice, $this->draft());
        $this->storage()->write($media->storageKey(MediaVariant::Large), 'not an image any more');

        $handler = new GenerateThumbnailsHandler($this->thumbnails());
        $this->expectException(UnrecoverableMessageHandlingException::class);
        $handler(new GenerateThumbnails($media->getId()->toRfc4122()));
    }

    public function testTheHandlerProducesTheThumbnailsOfTheQueuedMessage(): void
    {
        $media = $this->upload($this->alice, $this->draft());
        $queued = $this->queuedThumbnailMessages();
        self::assertCount(1, $queued);

        (new GenerateThumbnailsHandler($this->thumbnails()))($queued[0]);

        self::assertTrue($media->areThumbnailsReady());
        self::assertTrue($this->storage()->exists($media->storageKey(MediaVariant::Thumb)));
    }

    public function testTheMessageIsRoutedToTheAsyncTransportWithRetry(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $before = \count($transport->getSent());

        $this->upload($this->alice, $this->draft());

        self::assertCount($before + 1, $transport->getSent());
        $message = $transport->getSent()[$before]->getMessage();
        self::assertInstanceOf(GenerateThumbnails::class, $message);
        $config = file_get_contents(\dirname(__DIR__, 4).'/config/packages/messenger.yaml');
        self::assertStringContainsString('App\Property\Media\Application\GenerateThumbnails: async', (string) $config);
        self::assertStringContainsString('max_retries: 3', (string) $config, 'the async transport retries before the failure transport');
    }
}
