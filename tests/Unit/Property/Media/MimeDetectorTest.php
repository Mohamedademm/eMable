<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Media;

use App\Property\Media\Infrastructure\Image\MimeDetector;
use App\Tests\Support\Media\ImageFixtures;
use PHPUnit\Framework\TestCase;

/**
 * Le type vient du CONTENU. Les deux strategies (signatures binaires, finfo) sont testees separement : finfo
 * seulement si l'extension fileinfo est chargee (php -d extension=fileinfo), sinon seul le repli est exerce.
 */
final class MimeDetectorTest extends TestCase
{
    public function testTheSignatureStrategyReadsTheContent(): void
    {
        $detector = new MimeDetector();

        self::assertSame('image/jpeg', $detector->withSignature(ImageFixtures::jpeg()));
        self::assertSame('image/png', $detector->withSignature(ImageFixtures::png()));
        self::assertSame('image/webp', $detector->withSignature(ImageFixtures::webp()));
        self::assertNull($detector->withSignature(ImageFixtures::gif()));
        self::assertNull($detector->withSignature(ImageFixtures::phpScript()));
        self::assertNull($detector->withSignature(ImageFixtures::svgWithScript()));
        self::assertNull($detector->withSignature(''));
        self::assertNull($detector->withSignature('RIFF'), 'a truncated RIFF header is not WebP');
    }

    public function testAPolyglotIsClassifiedByItsHeaderNotByTheCodeItCarries(): void
    {
        self::assertSame('image/jpeg', (new MimeDetector())->withSignature(ImageFixtures::polyglotJpeg()));
    }

    public function testFinfoStrategyAgreesWithTheSignatureStrategyWhenTheExtensionIsLoaded(): void
    {
        if (!class_exists(\finfo::class)) {
            self::markTestSkipped('ext-fileinfo is not loaded: run phpunit with "php -d extension=fileinfo" to exercise finfo.');
        }
        $detector = new MimeDetector();

        self::assertSame('image/jpeg', $detector->withFinfo(ImageFixtures::jpeg()));
        self::assertSame('image/png', $detector->withFinfo(ImageFixtures::png()));
        self::assertSame('image/webp', $detector->withFinfo(ImageFixtures::webp()));
        self::assertSame('image/gif', $detector->withFinfo(ImageFixtures::gif()));
        self::assertNotSame('image/jpeg', $detector->withFinfo(ImageFixtures::phpScript()), 'a PHP script is never an image, whatever its file name');
        self::assertSame($detector->withFinfo(ImageFixtures::jpeg()), $detector->detect(ImageFixtures::jpeg()), 'detect() uses finfo when available');
    }
}
