<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Media;

use App\Identity\Domain\User;
use App\Property\Domain\Listing;
use App\Property\Media\Domain\ListingMedia;
use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaPolicy;
use App\Property\Media\Domain\MediaVariant;
use App\Tests\Support\CatalogFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListingMediaTest extends TestCase
{
    private const KEY = 'ab/0123456789abcdef0123456789abcdef';

    private Listing $listing;

    protected function setUp(): void
    {
        $owner = new User('proprietaire@example.test', CatalogFactory::now());
        $this->listing = CatalogFactory::listing(CatalogFactory::property($owner));
    }

    public function testStorageKeysAreDerivedFromTheRandomKeyOnly(): void
    {
        $media = $this->media();

        self::assertSame(self::KEY.'.jpg', $media->storageKey(MediaVariant::Large));
        self::assertSame(self::KEY.'-thumb.jpg', $media->storageKey(MediaVariant::Thumb));
        self::assertSame(self::KEY.'-medium.jpg', $media->storageKey(MediaVariant::Medium));
        self::assertCount(3, $media->allStorageKeys());
        self::assertSame('png', $this->media(mime: 'image/png')->getExtension());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badKeys(): iterable
    {
        yield 'traversee' => ['../../etc/passwd'];
        yield 'extension' => ['ab/0123456789abcdef0123456789abcdef.php'];
        yield 'majuscules' => ['AB/0123456789ABCDEF0123456789ABCDEF'];
        yield 'trop court' => ['ab/0123'];
        yield 'octet nul' => ["ab/0123456789abcdef0123456789abcdef\0"];
        yield 'saut de ligne final' => ["ab/0123456789abcdef0123456789abcdef\n"];
        yield 'nom client' => ['photo-appartement.jpg'];
    }

    #[DataProvider('badKeys')]
    public function testOnlyTheApplicationGeneratedKeyShapeIsAccepted(string $key): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ListingMedia::create($this->listing, $key, 'image/jpeg', 10, 10, 100, 0, true, null, CatalogFactory::now());
    }

    public function testOnlyAllowedTypesAndPositionsAreAccepted(): void
    {
        foreach (['image/gif', 'image/svg+xml', 'application/x-php', 'text/html'] as $mime) {
            try {
                $this->media(mime: $mime);
                self::fail($mime.' must be refused');
            } catch (MediaError $error) {
                self::assertSame('property.media.type_not_allowed', $error->getErrorCode(), $mime);
            }
        }
        foreach ([-1, MediaPolicy::MAX_PER_LISTING] as $position) {
            try {
                $this->media(position: $position);
                self::fail('position '.$position.' must be refused');
            } catch (MediaError $error) {
                self::assertSame('property.media.limit_reached', $error->getErrorCode());
            }
        }
    }

    public function testCaptionIsTrimmedEmptyBecomesNullAndHostileTextIsRefused(): void
    {
        self::assertSame('Salon', $this->media(caption: '  Salon  ')->getCaption());
        self::assertNull($this->media(caption: '   ')->getCaption());
        self::assertNull($this->media(caption: null)->getCaption());
        self::assertSame('<b>Salon</b> & cuisine', $this->media(caption: '<b>Salon</b> & cuisine')->getCaption(), 'plain text: escaping is done by Twig (L2-i)');
        self::assertSame('صالون واسع', $this->media(caption: 'صالون واسع')->getCaption());
        self::assertSame(str_repeat('é', MediaPolicy::CAPTION_MAX), $this->media(caption: str_repeat('é', MediaPolicy::CAPTION_MAX))->getCaption());

        foreach ([
            'trop long' => str_repeat('a', MediaPolicy::CAPTION_MAX + 1),
            'controle' => "Salon\x00",
            'saut de ligne' => "Salon\nCuisine",
            'lien http' => 'Voir https://example.test',
            'lien www' => 'www.example.test',
            'domaine nu' => 'contactez agence.com',
            'utf-8 invalide' => "Salon \xC3\x28",
        ] as $label => $caption) {
            try {
                $this->media(caption: $caption);
                self::fail($label.' must be refused');
            } catch (MediaError $error) {
                self::assertSame('property.media.caption_invalid', $error->getErrorCode(), $label);
            }
        }
    }

    public function testPrimaryOrderAndThumbnailsStateChangeThroughExplicitMethods(): void
    {
        $media = $this->media(primary: false);
        self::assertFalse($media->isPrimary());
        self::assertFalse($media->areThumbnailsReady());

        $media->markPrimary();
        $media->moveTo(5);
        $media->markThumbnailsReady(CatalogFactory::now());

        self::assertTrue($media->isPrimary());
        self::assertSame(5, $media->getPosition());
        self::assertTrue($media->areThumbnailsReady());

        $media->unmarkPrimary();
        self::assertFalse($media->isPrimary());

        $this->expectException(MediaError::class);
        $media->moveTo(MediaPolicy::MAX_PER_LISTING);
    }

    private function media(string $mime = 'image/jpeg', int $position = 0, bool $primary = true, ?string $caption = null): ListingMedia
    {
        return ListingMedia::create($this->listing, self::KEY, $mime, 80, 40, 1234, $position, $primary, $caption, CatalogFactory::now());
    }
}
