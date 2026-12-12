<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property\Media;

use App\Property\Domain\ListingStatus;
use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaPolicy;
use App\Property\Media\Domain\MediaVariant;
use App\Tests\Support\Media\ImageFixtures;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Envoi securise (L2-g) : type reel, taille, EXIF/GPS, nom aleatoire, limite de 20, droits, etat de l'annonce.
 */
final class MediaUploadTest extends MediaDatabaseTestCase
{
    public function testAnUploadStoresAReEncodedFileUnderARandomKeyAndRecordsTheRowAndTheAudit(): void
    {
        $listing = $this->draft();

        $media = $this->upload($this->alice, $listing, ImageFixtures::jpeg(120, 60), 'Salon');

        self::assertSame('image/jpeg', $media->getMimeType());
        self::assertSame([120, 60], [$media->getWidth(), $media->getHeight()]);
        self::assertSame(0, $media->getPosition());
        self::assertTrue($media->isPrimary(), 'the first photo is the primary one');
        self::assertSame('Salon', $media->getCaption());
        self::assertFalse($media->areThumbnailsReady());

        $files = $this->storedFiles();
        self::assertCount(1, $files);
        self::assertSame($media->storageKey(MediaVariant::Large), $files[0]);
        self::assertMatchesRegularExpression('#^[0-9a-f]{2}/[0-9a-f]{32}\.jpg$#', $files[0]);
        self::assertSame($media->getSizeBytes(), $this->storage()->size($files[0]));

        $row = $this->connection->fetchAssociative('SELECT mime_type, width, height, size_bytes, position, is_primary, caption FROM listing_media WHERE id = ?', [$media->getId()->toRfc4122()]);
        self::assertSame(['image/jpeg', 120, 60, $media->getSizeBytes(), 0, true, 'Salon'], array_values((array) $row));
        self::assertSame(1, $this->countAuditFor('property.media.added', $listing));
        $audit = (string) $this->connection->fetchOne("SELECT context::text FROM audit_log WHERE action = 'property.media.added' AND subject_id = ?", [$listing->getId()->toRfc4122()]);
        self::assertStringContainsString($media->getId()->toRfc4122(), $audit);
        self::assertStringNotContainsString($files[0], $audit, 'the storage key is not copied into the audit trail');
    }

    public function testASecondPhotoGoesLastAndIsNotPrimary(): void
    {
        $listing = $this->draft();
        $first = $this->upload($this->alice, $listing);
        $second = $this->upload($this->alice, $listing, ImageFixtures::png());

        self::assertSame([0, 1], [$first->getPosition(), $second->getPosition()]);
        self::assertSame([true, false], [$first->isPrimary(), $second->isPrimary()]);
        self::assertSame('png', $second->getExtension());
        self::assertNotSame($first->getFileKey(), $second->getFileKey());
    }

    public function testAPhpScriptRenamedJpgIsRefusedAndNothingIsStored(): void
    {
        $listing = $this->draft();
        $path = ImageFixtures::tempFile(ImageFixtures::phpScript(), 'photo-appartement.jpg');
        try {
            $this->expectRefusal('property.media.type_not_allowed', fn () => $this->mediaService()->upload($this->alice, $listing, $path));
        } finally {
            ImageFixtures::removeTempFile($path);
        }

        self::assertSame([], $this->storedFiles());
        self::assertSame(0, $this->countRows('listing_media', 'listing_id', $listing->getId()->toRfc4122()));
        self::assertSame(0, $this->countAuditFor('property.media.added', $listing));
        self::assertSame([], $this->queuedThumbnailMessages());
    }

    public function testOtherHostileOrUnsupportedFilesAreRefused(): void
    {
        $listing = $this->draft();
        foreach ([
            'property.media.type_not_allowed' => [ImageFixtures::svgWithScript(), ImageFixtures::gif(), '<html><script>alert(1)</script></html>'],
            'property.media.empty' => [''],
            'property.media.unreadable' => [ImageFixtures::truncated(ImageFixtures::jpeg(400, 300)), "\xFF\xD8\xFF\xE0garbage"],
            'property.media.dimensions_too_large' => [ImageFixtures::pngDeclaring(60_000, 60_000)],
        ] as $code => $files) {
            foreach ($files as $bytes) {
                $this->expectRefusal($code, fn () => $this->mediaService()->uploadBytes($this->alice, $listing, $bytes));
            }
        }

        self::assertSame([], $this->storedFiles());
        self::assertSame(0, $this->countRows('listing_media', 'listing_id', $listing->getId()->toRfc4122()));
    }

    public function testTheRealTypeDecidesNotTheFileName(): void
    {
        $listing = $this->draft();
        $path = ImageFixtures::tempFile(ImageFixtures::png(), 'virus.php');
        try {
            $media = $this->mediaService()->upload($this->alice, $listing, $path);
        } finally {
            ImageFixtures::removeTempFile($path);
        }

        self::assertSame('image/png', $media->getMimeType());
        self::assertMatchesRegularExpression('#^[0-9a-f]{2}/[0-9a-f]{32}\.png$#', $this->storedFiles()[0]);
        self::assertStringNotContainsString('virus', $this->storedFiles()[0]);
    }

    public function testAFileOverEightMegabytesIsRefusedWhetherGivenAsAPathOrAsBytes(): void
    {
        $listing = $this->draft();
        $oversized = ImageFixtures::oversizedJpeg(1);
        $path = ImageFixtures::tempFile($oversized, 'enorme.jpg');
        try {
            $this->expectRefusal('property.media.too_large', fn () => $this->mediaService()->upload($this->alice, $listing, $path));
        } finally {
            ImageFixtures::removeTempFile($path);
        }

        $this->expectRefusal('property.media.too_large', fn () => $this->mediaService()->uploadBytes($this->alice, $listing, $oversized));
        unset($oversized);
        self::assertSame([], $this->storedFiles());
        self::assertSame(0, $this->countRows('listing_media', 'listing_id', $listing->getId()->toRfc4122()));
    }

    public function testAMissingOrUnreadablePathIsRefused(): void
    {
        $listing = $this->draft();
        $this->expectRefusal('property.media.unreadable', fn () => $this->mediaService()->upload($this->alice, $listing, $this->mediaRoot.'/does-not-exist.jpg'));
        $this->expectRefusal('property.media.unreadable', fn () => $this->mediaService()->upload($this->alice, $listing, sys_get_temp_dir()));
    }

    public function testExifAndGpsNeverReachTheStoredFile(): void
    {
        $listing = $this->draft();
        $input = ImageFixtures::jpegWithGps();
        self::assertStringContainsString(ImageFixtures::gpsLatitudeBytes(), $input, 'the test photo does carry GPS coordinates');

        $media = $this->upload($this->alice, $listing, $input);
        $stored = $this->storage()->read($media->storageKey(MediaVariant::Large));

        self::assertStringNotContainsString(ImageFixtures::gpsLatitudeBytes(), $stored);
        self::assertStringNotContainsString('Exif', $stored);
        self::assertStringNotContainsString(ImageFixtures::SECRET_COMMENT, $stored);
        self::assertNotContains(0xE1, ImageFixtures::jpegMarkers($stored));
    }

    public function testAPolyglotImageIsStoredWithoutItsCode(): void
    {
        $listing = $this->draft();

        $media = $this->upload($this->alice, $listing, ImageFixtures::polyglotJpeg());
        $other = $this->upload($this->alice, $listing, ImageFixtures::jpegWithPhpComment());

        foreach ([$media, $other] as $item) {
            $stored = $this->storage()->read($item->storageKey(MediaVariant::Large));
            self::assertStringNotContainsString('<?php', $stored);
            self::assertStringNotContainsString('system(', $stored);
        }
    }

    public function testAThumbnailMessageIsQueuedForEachStoredPhoto(): void
    {
        $listing = $this->draft();
        $first = $this->upload($this->alice, $listing);
        $second = $this->upload($this->alice, $listing);

        $queued = array_map(static fn ($message) => $message->mediaId, $this->queuedThumbnailMessages());
        self::assertSame([$first->getId()->toRfc4122(), $second->getId()->toRfc4122()], $queued);
    }

    public function testAListingNeverHoldsMoreThanTwentyPhotos(): void
    {
        $listing = $this->draft();
        for ($i = 0; $i < MediaPolicy::MAX_PER_LISTING; ++$i) {
            $this->upload($this->alice, $listing, ImageFixtures::jpeg(16, 16));
        }
        self::assertCount(20, $this->storedFiles());

        $this->expectRefusal('property.media.limit_reached', fn () => $this->upload($this->alice, $listing));

        self::assertCount(20, $this->storedFiles(), 'the refused photo left no file behind');
        self::assertSame(20, $this->countRows('listing_media', 'listing_id', $listing->getId()->toRfc4122()));
    }

    public function testAPhotoWhoseListingChangedMeanwhileIsRefusedAndItsFileIsRemoved(): void
    {
        $listing = $this->draft();
        // L'annonce est soumise par quelqu'un d'autre APRES que cet objet a ete charge : l'etat en memoire est perime.
        $this->connection->executeStatement("UPDATE listing SET status = 'submitted' WHERE id = ?", [$listing->getId()->toRfc4122()]);
        self::assertSame(ListingStatus::Draft, $listing->getStatus());

        $this->expectRefusal('property.media.locked', fn () => $this->upload($this->alice, $listing));

        self::assertSame([], $this->storedFiles(), 'the file written before the locked check is removed');
        self::assertSame(0, $this->countRows('listing_media', 'listing_id', $listing->getId()->toRfc4122()));
    }

    public function testPhotosCanOnlyChangeWhileTheListingIsEditable(): void
    {
        $statuses = [ListingStatus::Submitted, ListingStatus::InModeration, ListingStatus::Published, ListingStatus::Rejected, ListingStatus::Reserved, ListingStatus::Suspended, ListingStatus::Archived];
        foreach ($statuses as $status) {
            $listing = $this->draft();
            // Ligne seule (aucun fichier) : la soumission exige une photo, ce test n'etudie que le refus d'envoi.
            $this->em->persist(\App\Property\Media\Domain\ListingMedia::create($listing, 'ab/'.bin2hex(random_bytes(16)), 'image/jpeg', 800, 600, 1000, 0, true, null, new \DateTimeImmutable()));
            $this->em->flush();
            $this->bring($listing, $status, $this->alice);

            $this->expectRefusal('property.media.locked', fn () => $this->upload($this->alice, $listing), $status->value);
        }
        self::assertSame([], $this->storedFiles());

        $correction = $this->draft();
        $this->em->persist(\App\Property\Media\Domain\ListingMedia::create($correction, 'cd/'.bin2hex(random_bytes(16)), 'image/jpeg', 800, 600, 1000, 0, true, null, new \DateTimeImmutable()));
        $this->em->flush();
        $this->bring($correction, ListingStatus::NeedsCorrection, $this->alice);
        $this->upload($this->alice, $correction);
        self::assertSame(2, $this->countRows('listing_media', 'listing_id', $correction->getId()->toRfc4122()), 'a listing sent back for correction accepts photos');
    }

    public function testOnlyPeopleWhoManageTheListingCanUpload(): void
    {
        $private = $this->draft($this->alice);
        $agencyProperty = $this->createProperty($this->aManager, $this->agencyA);
        $agencyListing = $this->createDraft($this->aManager, $agencyProperty, withPhoto: false);

        foreach ([
            'another individual' => [$this->bob, $private],
            'moderator on a draft' => [$this->moderator, $private],
            'agency B manager on agency A listing' => [$this->bManager, $agencyListing],
            'agency A manager on an individual listing' => [$this->aManager, $private],
            'agency assistant (read only)' => [$this->aAssistant, $agencyListing],
            'individual outside the agency' => [$this->alice, $agencyListing],
        ] as $label => [$actor, $listing]) {
            try {
                $this->upload($actor, $listing);
                self::fail($label.' must be refused');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([], $this->storedFiles());

        foreach ([$this->aOwner, $this->aManager, $this->aAgent] as $member) {
            $this->upload($member, $agencyListing);
        }
        $this->upload($this->alice, $private);
        self::assertSame(3, $this->countRows('listing_media', 'listing_id', $agencyListing->getId()->toRfc4122()), 'agency staff may upload');
        self::assertSame(1, $this->countRows('listing_media', 'listing_id', $private->getId()->toRfc4122()));
    }

    /**
     * @param callable(): mixed $action
     */
    private function expectRefusal(string $code, callable $action, string $label = ''): void
    {
        try {
            $action();
            self::fail('Expected '.$code.' '.$label);
        } catch (MediaError $error) {
            self::assertSame($code, $error->getErrorCode(), $label);
        }
    }
}
