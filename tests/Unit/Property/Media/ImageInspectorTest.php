<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Media;

use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaPolicy;
use App\Property\Media\Infrastructure\Image\ImageInspector;
use App\Property\Media\Infrastructure\Image\MimeDetector;
use App\Tests\Support\Media\ImageFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Controle d'un envoi AVANT tout decodage : type reel, taille, dimensions (anti decompression bomb).
 */
final class ImageInspectorTest extends TestCase
{
    private ImageInspector $inspector;

    protected function setUp(): void
    {
        $this->inspector = new ImageInspector(new MimeDetector());
    }

    public function testRealImagesOfTheThreeAllowedTypesAreAccepted(): void
    {
        foreach ([
            'image/jpeg' => ImageFixtures::jpeg(64, 32),
            'image/png' => ImageFixtures::png(64, 32),
            'image/webp' => ImageFixtures::webp(64, 32),
        ] as $mime => $bytes) {
            $inspected = $this->inspector->inspect($bytes);
            self::assertSame($mime, $inspected->mimeType);
            self::assertSame([64, 32], [$inspected->width, $inspected->height], $mime);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function disguisedFiles(): iterable
    {
        yield 'script PHP (renomme .jpg)' => [ImageFixtures::phpScript()];
        yield 'SVG avec script' => [ImageFixtures::svgWithScript()];
        yield 'GIF (vrai format image, non autorise)' => [ImageFixtures::gif()];
        yield 'HTML' => ['<html><script>alert(1)</script></html>'];
        yield 'texte brut' => [str_repeat('hello ', 50)];
        yield 'executable Windows' => ["MZ\x90\x00\x03\x00\x00\x00".str_repeat("\0", 64)];
    }

    #[DataProvider('disguisedFiles')]
    public function testAFileWhoseRealTypeIsNotAnAllowedImageIsRefusedWhateverItsName(string $bytes): void
    {
        $this->expectRefusal('property.media.type_not_allowed', $bytes);
    }

    public function testAnEmptyFileIsRefused(): void
    {
        $this->expectRefusal('property.media.empty', '');
    }

    public function testAFileOverEightMegabytesIsRefusedEvenIfItIsAValidImage(): void
    {
        $this->expectRefusal('property.media.too_large', ImageFixtures::oversizedJpeg(1));
    }

    public function testAFileOfExactlyEightMegabytesIsNotRefusedForItsSize(): void
    {
        $bytes = ImageFixtures::oversizedJpeg(0);
        self::assertSame(MediaPolicy::MAX_BYTES, \strlen($bytes));
        self::assertSame('image/jpeg', $this->inspector->inspect($bytes)->mimeType);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function bombs(): iterable
    {
        yield 'trop de pixels (60 000 x 60 000)' => [60_000, 60_000];
        yield 'cote trop long (10 001 x 10)' => [10_001, 10];
        yield 'hauteur trop longue (10 x 10 001)' => [10, 10_001];
        yield 'trop de pixels, cotes permis (9 000 x 9 000)' => [9_000, 9_000];
    }

    #[DataProvider('bombs')]
    public function testDeclaredDimensionsAreCheckedFromTheHeaderBeforeAnyDecoding(int $width, int $height): void
    {
        $bomb = ImageFixtures::pngDeclaring($width, $height);
        self::assertLessThan(200, \strlen($bomb), 'the bomb is tiny: only its header lies');

        $before = memory_get_peak_usage(true);
        $this->expectRefusal('property.media.dimensions_too_large', $bomb);
        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage(true) - $before, 'nothing close to width*height*4 bytes was allocated');
    }

    public function testDimensionsAtTheLimitAreAccepted(): void
    {
        $inspected = $this->inspector->inspect(ImageFixtures::pngDeclaring(MediaPolicy::MAX_SIDE, 10));
        self::assertSame([MediaPolicy::MAX_SIDE, 10], [$inspected->width, $inspected->height]);
    }

    public function testACorruptHeaderIsUnreadable(): void
    {
        $this->expectRefusal('property.media.unreadable', "\xFF\xD8\xFF\xE0garbage-not-a-jpeg");
        // Signature PNG sans en-tete : finfo n'y voit plus un PNG (type refuse), le repli par signature oui (illisible) : refus dans les deux cas.
        try {
            $this->inspector->inspect("\x89PNG\r\n\x1A\nnot-a-real-png");
            self::fail('A PNG signature without a header must be refused.');
        } catch (MediaError $error) {
            self::assertContains($error->getErrorCode(), ['property.media.unreadable', 'property.media.type_not_allowed']);
        }
    }

    public function testTheTypeAnnouncedByTheContentMustBeTheTypeOfTheImageHeader(): void
    {
        // Un detecteur qui annonce "png" pour un vrai JPEG : le recoupement avec l'en-tete refuse le fichier.
        $liar = new class extends MimeDetector {
            public function detect(string $bytes): string
            {
                return 'image/png';
            }
        };

        try {
            (new ImageInspector($liar))->inspect(ImageFixtures::jpeg());
            self::fail('A content/header mismatch must be refused.');
        } catch (MediaError $error) {
            self::assertSame('property.media.type_not_allowed', $error->getErrorCode());
        }
    }

    public function testTheMemoryGuardRefusesWhatTheMemoryLimitCannotHold(): void
    {
        $previous = (string) ini_get('memory_limit');
        try {
            ini_set('memory_limit', '-1');
            self::assertTrue(ImageInspector::memoryAllows(MediaPolicy::MAX_PIXELS));

            ini_set('memory_limit', '256M');
            self::assertTrue(ImageInspector::memoryAllows(1_000), 'a thumbnail-sized image fits');
            self::assertFalse(ImageInspector::memoryAllows(MediaPolicy::MAX_PIXELS * 2), 'twice the maximum cannot fit in 256 MB');
        } finally {
            ini_set('memory_limit', $previous);
        }
    }

    private function expectRefusal(string $code, string $bytes): void
    {
        try {
            $this->inspector->inspect($bytes);
            self::fail('The file should have been refused with '.$code);
        } catch (MediaError $error) {
            self::assertSame($code, $error->getErrorCode());
        }
    }
}
