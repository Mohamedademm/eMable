<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Media;

use App\Property\Media\Infrastructure\Image\ExifOrientation;
use App\Tests\Support\Media\ImageFixtures;
use PHPUnit\Framework\TestCase;

final class ExifOrientationTest extends TestCase
{
    public function testItReadsTheOrientationOfAnExifJpeg(): void
    {
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $orientation) {
            self::assertSame($orientation, ExifOrientation::read(ImageFixtures::jpegWithGps($orientation)));
        }
    }

    public function testItReadsBigEndianExifToo(): void
    {
        $tiff = 'MM'.pack('nN', 42, 8).pack('n', 1).pack('nnNnn', 0x0112, 3, 1, 6, 0).pack('N', 0);
        $payload = "Exif\0\0".$tiff;
        $jpeg = "\xFF\xD8\xFF\xE1".pack('n', \strlen($payload) + 2).$payload.substr(ImageFixtures::jpeg(), 2);

        self::assertSame(6, ExifOrientation::read($jpeg));
    }

    public function testAnythingUnusualFallsBackToNormalOrientation(): void
    {
        self::assertSame(1, ExifOrientation::read(ImageFixtures::jpeg()), 'no EXIF');
        self::assertSame(1, ExifOrientation::read(''), 'empty');
        self::assertSame(1, ExifOrientation::read(ImageFixtures::png()), 'not a JPEG');
        self::assertSame(1, ExifOrientation::read(ImageFixtures::jpegWithGps(9)), 'value out of range');
        self::assertSame(1, ExifOrientation::read(ImageFixtures::jpegWithGps(0)), 'value out of range');

        $jpeg = ImageFixtures::jpegWithGps(6);
        for ($cut = 2; $cut < 60; $cut += 3) {
            self::assertContains(ExifOrientation::read(substr($jpeg, 0, $cut)), [1, 6], 'a truncated file never reads outside its bounds (cut at '.$cut.')');
        }
        self::assertSame(1, ExifOrientation::read("\xFF\xD8\xFF\xE1\x00\x08Exif\0\0"), 'segment too short for a TIFF header');
        self::assertSame(1, ExifOrientation::read("\xFF\xD8\xFF\xE1\xFF\xFFExif"), 'segment longer than the file');
    }
}
