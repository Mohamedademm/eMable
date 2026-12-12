<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property\Media;

use App\Property\Domain\ListingStatus;
use App\Property\Media\Application\MediaStorage;
use App\Property\Media\Application\MediaStorageException;
use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaVariant;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

/**
 * Suppression sure, ordre, photo principale, legendes : droits, perimetre (IDOR), coherence en base.
 */
final class MediaManagementTest extends MediaDatabaseTestCase
{
    public function testDeletingAPhotoRemovesTheRowAndEveryFile(): void
    {
        $listing = $this->draft();
        $keep = $this->upload($this->alice, $listing);
        $gone = $this->upload($this->alice, $listing);
        $this->thumbnails()->generate($gone->getId()->toRfc4122());
        self::assertCount(4, $this->storedFiles(), '2 originals + 2 variants of the second');

        $this->mediaService()->delete($this->alice, $listing, $gone->getId()->toRfc4122());

        self::assertSame([$keep->storageKey(MediaVariant::Large)], $this->storedFiles());
        self::assertSame(0, $this->countRows('listing_media', 'id', $gone->getId()->toRfc4122()));
        self::assertSame(1, $this->countAuditFor('property.media.deleted', $listing));
    }

    public function testTheFilesAreRemovedOnlyAfterTheRowIsGone(): void
    {
        $listing = $this->draft();
        $media = $this->upload($this->alice, $listing);
        $rowsWhenFilesWereDeleted = [];
        $real = $this->storage();
        $spy = new class($real, $this->connection, $media->getId()->toRfc4122(), $rowsWhenFilesWereDeleted) implements MediaStorage {
            /** @param list<int> $seen */
            public function __construct(private MediaStorage $inner, private \Doctrine\DBAL\Connection $connection, private string $id, private array &$seen)
            {
            }

            public function write(string $key, string $contents): void
            {
                $this->inner->write($key, $contents);
            }

            public function read(string $key): string
            {
                return $this->inner->read($key);
            }

            public function stream(string $key)
            {
                return $this->inner->stream($key);
            }

            public function size(string $key): int
            {
                return $this->inner->size($key);
            }

            public function exists(string $key): bool
            {
                return $this->inner->exists($key);
            }

            public function delete(string $key): void
            {
                $this->seen[] = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM listing_media WHERE id = ?', [$this->id]);
                $this->inner->delete($key);
            }
        };

        $this->mediaServiceWith($spy)->delete($this->alice, $listing, $media->getId()->toRfc4122());

        self::assertCount(3, $rowsWhenFilesWereDeleted, 'one deletion per variant');
        self::assertSame([0, 0, 0], $rowsWhenFilesWereDeleted, 'the row was already deleted when each file was removed');
        self::assertSame([], $this->storedFiles());
    }

    public function testAFailingFileDeletionNeverBringsTheRowBack(): void
    {
        $listing = $this->draft();
        $media = $this->upload($this->alice, $listing);
        $failing = new class($this->storage()) implements MediaStorage {
            public function __construct(private readonly MediaStorage $inner)
            {
            }

            public function write(string $key, string $contents): void
            {
                $this->inner->write($key, $contents);
            }

            public function read(string $key): string
            {
                return $this->inner->read($key);
            }

            public function stream(string $key)
            {
                return $this->inner->stream($key);
            }

            public function size(string $key): int
            {
                return $this->inner->size($key);
            }

            public function exists(string $key): bool
            {
                return $this->inner->exists($key);
            }

            public function delete(string $key): void
            {
                throw new MediaStorageException('disk error');
            }
        };

        $this->mediaServiceWith($failing)->delete($this->alice, $listing, $media->getId()->toRfc4122());

        self::assertSame(0, $this->countRows('listing_media', 'id', $media->getId()->toRfc4122()), 'the row is gone (the orphan file is a maintenance matter)');
    }

    public function testDeletingRenumbersThePhotosAndPromotesANewPrimary(): void
    {
        $listing = $this->draft();
        $a = $this->upload($this->alice, $listing);
        $b = $this->upload($this->alice, $listing);
        $c = $this->upload($this->alice, $listing);

        $this->mediaService()->delete($this->alice, $listing, $b->getId()->toRfc4122());
        self::assertSame([
            ['id' => $a->getId()->toRfc4122(), 'position' => 0, 'primary' => true, 'caption' => null],
            ['id' => $c->getId()->toRfc4122(), 'position' => 1, 'primary' => false, 'caption' => null],
        ], $this->rows($listing));

        $this->mediaService()->delete($this->alice, $listing, $a->getId()->toRfc4122());
        self::assertSame([['id' => $c->getId()->toRfc4122(), 'position' => 0, 'primary' => true, 'caption' => null]], $this->rows($listing));

        $this->mediaService()->delete($this->alice, $listing, $c->getId()->toRfc4122());
        self::assertSame([], $this->rows($listing));
    }

    public function testAPhotoOfAnotherListingCanNeverBeReachedThroughMyListing(): void
    {
        $mine = $this->draft($this->alice);
        $theirs = $this->draft($this->bob);
        $secret = $this->upload($this->bob, $theirs, null, 'Prive');
        $own = $this->upload($this->alice, $mine);

        foreach ([
            'delete' => fn () => $this->mediaService()->delete($this->alice, $mine, $secret->getId()->toRfc4122()),
            'setPrimary' => fn () => $this->mediaService()->setPrimary($this->alice, $mine, $secret->getId()->toRfc4122()),
            'changeCaption' => fn () => $this->mediaService()->changeCaption($this->alice, $mine, $secret->getId()->toRfc4122(), 'Pirate'),
            'reorder' => fn () => $this->mediaService()->reorder($this->alice, $mine, [$secret->getId()->toRfc4122()]),
            'unknown id' => fn () => $this->mediaService()->delete($this->alice, $mine, Uuid::v7()->toRfc4122()),
            'not an id' => fn () => $this->mediaService()->delete($this->alice, $mine, '../../etc/passwd'),
        ] as $label => $action) {
            try {
                $action();
                self::fail($label.' must be refused');
            } catch (MediaError $error) {
                self::assertContains($error->getErrorCode(), ['property.media.not_found', 'property.media.order_invalid'], $label);
            }
        }

        self::assertSame(1, $this->countRows('listing_media', 'id', $secret->getId()->toRfc4122()));
        $this->em->refresh($secret);
        self::assertSame('Prive', $secret->getCaption());
        self::assertTrue($secret->isPrimary());
        self::assertSame(1, $this->countRows('listing_media', 'id', $own->getId()->toRfc4122()));
    }

    public function testNobodyElseCanChangeDeleteOrReorderMyPhotos(): void
    {
        $listing = $this->draft($this->alice);
        $first = $this->upload($this->alice, $listing);
        $second = $this->upload($this->alice, $listing);
        $ids = [$second->getId()->toRfc4122(), $first->getId()->toRfc4122()];
        $before = $this->rows($listing);

        foreach ([$this->bob, $this->moderator, $this->bManager, $this->aManager] as $stranger) {
            foreach ([
                fn () => $this->mediaService()->delete($stranger, $listing, $first->getId()->toRfc4122()),
                fn () => $this->mediaService()->reorder($stranger, $listing, $ids),
                fn () => $this->mediaService()->setPrimary($stranger, $listing, $second->getId()->toRfc4122()),
                fn () => $this->mediaService()->changeCaption($stranger, $listing, $first->getId()->toRfc4122(), 'x'),
                fn () => $this->upload($stranger, $listing),
            ] as $action) {
                try {
                    $action();
                    self::fail('A stranger must be refused.');
                } catch (AccessDeniedException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        self::assertSame($before, $this->rows($listing));
        self::assertCount(2, $this->storedFiles());
    }

    public function testReorderingIsAPermutationOfAllThePhotos(): void
    {
        $listing = $this->draft();
        $a = $this->upload($this->alice, $listing);
        $b = $this->upload($this->alice, $listing);
        $c = $this->upload($this->alice, $listing);
        [$ida, $idb, $idc] = [$a->getId()->toRfc4122(), $b->getId()->toRfc4122(), $c->getId()->toRfc4122()];

        $this->mediaService()->reorder($this->alice, $listing, [$idc, $ida, $idb]);

        self::assertSame([$idc, $ida, $idb], array_column($this->rows($listing), 'id'));
        self::assertSame([0, 1, 2], array_column($this->rows($listing), 'position'));
        self::assertSame(1, $this->countAuditFor('property.media.reordered', $listing));

        $before = $this->rows($listing);
        foreach ([
            'missing one' => [$ida, $idb],
            'duplicate' => [$ida, $ida, $idb],
            'extra unknown' => [$ida, $idb, $idc, Uuid::v7()->toRfc4122()],
            'unknown replaces one' => [$ida, $idb, Uuid::v7()->toRfc4122()],
            'empty' => [],
        ] as $label => $order) {
            try {
                $this->mediaService()->reorder($this->alice, $listing, $order);
                self::fail($label.' must be refused');
            } catch (MediaError $error) {
                self::assertSame('property.media.order_invalid', $error->getErrorCode(), $label);
            }
        }
        self::assertSame($before, $this->rows($listing), 'a refused order changes nothing');
    }

    public function testThereIsExactlyOnePrimaryPhotoAndItCanChange(): void
    {
        $listing = $this->draft();
        $a = $this->upload($this->alice, $listing);
        $b = $this->upload($this->alice, $listing);
        $c = $this->upload($this->alice, $listing);

        $this->mediaService()->setPrimary($this->alice, $listing, $c->getId()->toRfc4122());

        self::assertSame([false, false, true], array_column($this->rows($listing), 'primary'));
        self::assertSame($c->getId()->toRfc4122(), $this->mediaRepository()->findPrimary($listing)?->getId()->toRfc4122());
        self::assertSame(1, $this->countAuditFor('property.media.primary_changed', $listing));

        $this->mediaService()->setPrimary($this->alice, $listing, $c->getId()->toRfc4122());
        self::assertSame(1, $this->countAuditFor('property.media.primary_changed', $listing), 'nothing to do, nothing audited');

        $this->mediaService()->setPrimary($this->alice, $listing, $a->getId()->toRfc4122());
        self::assertSame([true, false, false], array_column($this->rows($listing), 'primary'));
        self::assertSame($b->getId()->toRfc4122(), $this->rows($listing)[1]['id']);
    }

    public function testCaptionsCanBeSetClearedAndAreValidated(): void
    {
        $listing = $this->draft();
        $media = $this->upload($this->alice, $listing);

        $this->mediaService()->changeCaption($this->alice, $listing, $media->getId()->toRfc4122(), '  Cuisine equipee ');
        self::assertSame('Cuisine equipee', $this->rows($listing)[0]['caption']);

        $this->mediaService()->changeCaption($this->alice, $listing, $media->getId()->toRfc4122(), '');
        self::assertNull($this->rows($listing)[0]['caption']);
        self::assertSame(2, $this->countAuditFor('property.media.caption_changed', $listing));

        foreach (['Voir https://example.test', str_repeat('x', 201), "a\nb"] as $caption) {
            try {
                $this->mediaService()->changeCaption($this->alice, $listing, $media->getId()->toRfc4122(), $caption);
                self::fail('Caption must be refused');
            } catch (MediaError $error) {
                self::assertSame('property.media.caption_invalid', $error->getErrorCode());
            }
        }

        try {
            $this->upload($this->alice, $listing, null, 'Voir www.example.test');
            self::fail('Upload caption must be validated before anything is stored');
        } catch (MediaError) {
            self::assertCount(1, $this->storedFiles());
        }
    }

    public function testPhotosAreFrozenOnceTheListingLeavesTheDraftStage(): void
    {
        $listing = $this->draft();
        $media = $this->upload($this->alice, $listing);
        $this->bring($listing, ListingStatus::Submitted, $this->alice);

        foreach ([
            fn () => $this->mediaService()->delete($this->alice, $listing, $media->getId()->toRfc4122()),
            fn () => $this->mediaService()->reorder($this->alice, $listing, [$media->getId()->toRfc4122()]),
            fn () => $this->mediaService()->setPrimary($this->alice, $listing, $media->getId()->toRfc4122()),
            fn () => $this->mediaService()->changeCaption($this->alice, $listing, $media->getId()->toRfc4122(), 'x'),
        ] as $action) {
            try {
                $action();
                self::fail('Photos of a submitted listing are locked.');
            } catch (MediaError $error) {
                self::assertSame('property.media.locked', $error->getErrorCode());
            }
        }
        self::assertCount(1, $this->storedFiles());
    }
}
