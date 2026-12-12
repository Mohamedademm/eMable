<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Media;

use App\Property\Media\Domain\MediaError;
use App\Property\Media\Domain\MediaPolicy;
use App\Property\Media\Infrastructure\Image\GdImageProcessor;
use App\Property\Media\Infrastructure\Image\ImageInspector;
use App\Property\Media\Infrastructure\Image\InspectedImage;
use App\Property\Media\Infrastructure\Image\MimeDetector;
use App\Tests\Support\Media\ImageFixtures;
use PHPUnit\Framework\TestCase;

/**
 * Le fichier stocke est une PRODUCTION de GD : metadonnees, EXIF/GPS et octets ajoutes ne survivent pas.
 */
final class GdImageProcessorTest extends TestCase
{
    private GdImageProcessor $processor;
    private ImageInspector $inspector;

    protected function setUp(): void
    {
        $this->processor = new GdImageProcessor();
        $this->inspector = new ImageInspector(new MimeDetector());
    }

    public function testExifAndGpsAreRemovedFromTheStoredJpeg(): void
    {
        $input = ImageFixtures::jpegWithGps();
        // Le test est significatif : l'entree contient bien l'EXIF, les coordonnees GPS et le commentaire.
        self::assertContains(0xE1, ImageFixtures::jpegMarkers($input));
        self::assertStringContainsString("Exif\0\0", $input);
        self::assertStringContainsString(ImageFixtures::gpsLatitudeBytes(), $input);
        self::assertStringContainsString(ImageFixtures::SECRET_COMMENT, $input);

        $output = $this->normalize($input)->bytes;

        $markers = ImageFixtures::jpegMarkers($output);
        self::assertNotContains(0xE1, $markers, 'no APP1 (Exif/XMP) segment');
        foreach ($markers as $marker) {
            self::assertTrue(!($marker >= 0xE1 && $marker <= 0xEF), 'no application segment other than JFIF');
        }
        self::assertStringNotContainsString('Exif', $output);
        self::assertStringNotContainsString(ImageFixtures::gpsLatitudeBytes(), $output);
        self::assertStringNotContainsString(ImageFixtures::SECRET_COMMENT, $output);
        self::assertNotFalse(imagecreatefromstring($output), 'the output is a decodable image');
    }

    public function testPngTextAndExifChunksAreRemoved(): void
    {
        $input = ImageFixtures::pngWithMetadata();
        self::assertContains('tEXt', ImageFixtures::pngChunkTypes($input));
        self::assertContains('eXIf', ImageFixtures::pngChunkTypes($input));

        $output = $this->normalize($input)->bytes;

        foreach (['tEXt', 'iTXt', 'zTXt', 'eXIf'] as $type) {
            self::assertNotContains($type, ImageFixtures::pngChunkTypes($output), $type);
        }
        self::assertStringNotContainsString(ImageFixtures::SECRET_COMMENT, $output);
    }

    public function testCodeAppendedToAnImageOrHiddenInItsCommentsDoesNotSurvive(): void
    {
        foreach ([ImageFixtures::polyglotJpeg(), ImageFixtures::jpegWithPhpComment()] as $input) {
            self::assertStringContainsString('<?php', $input);

            $output = $this->normalize($input)->bytes;

            self::assertStringNotContainsString('<?php', $output);
            self::assertStringNotContainsString('system(', $output);
            self::assertSame('image/jpeg', (new MimeDetector())->withSignature($output));
        }
    }

    public function testTheExifOrientationIsAppliedBeforeItIsDropped(): void
    {
        // Entree 80x40 : rouge haut-gauche, vert haut-droite, bleu bas-gauche, jaune bas-droite.
        // Orientation 6 = pour afficher l'image il faut la tourner de 90 degres dans le sens horaire :
        // le rouge (haut-gauche) passe en haut-droite, le bleu (bas-gauche) en haut-gauche ; image 40x80.
        $rotated = $this->normalize(ImageFixtures::jpegWithGps(6));
        self::assertSame([40, 80], [$rotated->width, $rotated->height]);
        $image = $this->decode($rotated->bytes);
        self::assertSame('blue', $this->colorAt($image, 10, 10), 'top-left');
        self::assertSame('red', $this->colorAt($image, 30, 10), 'top-right');
        self::assertSame('yellow', $this->colorAt($image, 10, 70), 'bottom-left');
        self::assertSame('green', $this->colorAt($image, 30, 70), 'bottom-right');

        // Orientation 8 = 90 degres anti-horaire : le rouge passe en bas-gauche.
        $counter = $this->decode($this->normalize(ImageFixtures::jpegWithGps(8))->bytes);
        self::assertSame('green', $this->colorAt($counter, 10, 10));
        self::assertSame('red', $this->colorAt($counter, 10, 70));

        // Orientation 3 = 180 degres : le rouge passe en bas-droite, dimensions inchangees.
        $half = $this->normalize(ImageFixtures::jpegWithGps(3));
        self::assertSame([80, 40], [$half->width, $half->height]);
        self::assertSame('red', $this->colorAt($this->decode($half->bytes), 70, 30));

        // Orientation 1 / absente : rien ne bouge.
        $upright = $this->decode($this->normalize(ImageFixtures::jpegWithGps(1))->bytes);
        self::assertSame('red', $this->colorAt($upright, 10, 10));
    }

    public function testALargeImageIsScaledDownKeepingItsRatioAndASmallOneIsNeverEnlarged(): void
    {
        $large = $this->normalize(ImageFixtures::jpeg(2800, 600));
        self::assertSame([MediaPolicy::STORED_MAX_SIDE, 549], [$large->width, $large->height]);

        $small = $this->normalize(ImageFixtures::jpeg(100, 50));
        self::assertSame([100, 50], [$small->width, $small->height]);

        $thumb = $this->processor->resize($large->bytes, 'image/jpeg', 320);
        self::assertSame([320, 69], [$thumb->width, $thumb->height]);
        $untouched = $this->processor->resize($small->bytes, 'image/jpeg', 320);
        self::assertSame([100, 50], [$untouched->width, $untouched->height], 'no upscaling');
    }

    public function testTheFormatIsKeptAndTransparencySurvives(): void
    {
        foreach (['image/png' => ImageFixtures::png(), 'image/webp' => ImageFixtures::webp(), 'image/jpeg' => ImageFixtures::jpeg()] as $mime => $input) {
            $out = $this->normalize($input);
            self::assertSame($mime, $out->mimeType);
            self::assertSame($mime, (new MimeDetector())->withSignature($out->bytes));
        }

        $png = $this->decode($this->normalize(ImageFixtures::transparentPng())->bytes);
        imagesavealpha($png, true);
        self::assertSame(127, (imagecolorat($png, 5, 5) >> 24) & 0x7F, 'the top half stays transparent');
        self::assertSame(0, (imagecolorat($png, 5, 35) >> 24) & 0x7F, 'the bottom half stays opaque');

        $scaled = $this->processor->resize($this->normalize(ImageFixtures::transparentPng(400, 400))->bytes, 'image/png', 100);
        $image = $this->decode($scaled->bytes);
        self::assertSame(127, (imagecolorat($image, 10, 10) >> 24) & 0x7F, 'transparency kept when scaling');
    }

    public function testADamagedImageIsRefusedNotStored(): void
    {
        foreach ([ImageFixtures::truncated(ImageFixtures::jpeg(400, 300)), ImageFixtures::truncated(ImageFixtures::png(400, 300))] as $damaged) {
            try {
                $this->processor->normalize($damaged, new InspectedImage(str_starts_with($damaged, "\xFF\xD8") ? 'image/jpeg' : 'image/png', 400, 300));
                self::fail('A damaged image must be refused.');
            } catch (MediaError $error) {
                self::assertSame('property.media.unreadable', $error->getErrorCode());
            }
        }
    }

    private function normalize(string $bytes): \App\Property\Media\Infrastructure\Image\ProcessedImage
    {
        return $this->processor->normalize($bytes, $this->inspector->inspect($bytes));
    }

    private function decode(string $bytes): \GdImage
    {
        $image = imagecreatefromstring($bytes);
        self::assertInstanceOf(\GdImage::class, $image);

        return $image;
    }

    /**
     * Couleur dominante (tolerance JPEG) : red, green, blue, yellow ou other.
     */
    private function colorAt(\GdImage $image, int $x, int $y): string
    {
        $rgb = imagecolorat($image, $x, $y);
        [$r, $g, $b] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];

        return match (true) {
            $r > 200 && $g < 60 && $b < 60 => 'red',
            $g > 200 && $r < 60 && $b < 60 => 'green',
            $b > 200 && $r < 60 && $g < 60 => 'blue',
            $r > 200 && $g > 200 && $b < 60 => 'yellow',
            default => \sprintf('other(%d,%d,%d)', $r, $g, $b),
        };
    }
}
