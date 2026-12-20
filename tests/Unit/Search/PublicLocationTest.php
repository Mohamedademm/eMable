<?php

declare(strict_types=1);

namespace App\Tests\Unit\Search;

use App\Search\Domain\PublicLocation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Vie privee de la localisation (L4-c) : coordonnees TOUJOURS arrondies a 0,01 degre, jamais plus precises.
 */
final class PublicLocationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, float, float}>
     */
    public static function rounding(): iterable
    {
        yield 'tunis' => ['36.806500', '10.181500', 36.81, 10.18];
        yield 'half up' => ['36.805000', '10.185000', 36.81, 10.19];
        yield 'below half' => ['36.804999', '10.184999', 36.8, 10.18];
        yield 'negative half away from zero' => ['-33.865000', '-151.205000', -33.87, -151.21];
        yield 'integers' => ['36', '10', 36.0, 10.0];
        yield 'short' => ['36.8', '10.1', 36.8, 10.1];
        yield 'precise' => ['36.123456', '10.987654', 36.12, 10.99];
    }

    #[DataProvider('rounding')]
    public function testCoordinatesAreRoundedToAKilometreCell(string $lat, string $lng, float $expectedLat, float $expectedLng): void
    {
        $location = PublicLocation::degrade($lat, $lng);

        self::assertNotNull($location);
        self::assertEqualsWithDelta($expectedLat, $location->latitude, 0.0000001);
        self::assertEqualsWithDelta($expectedLng, $location->longitude, 0.0000001);
        self::assertSame(PublicLocation::AREA_RADIUS_METERS, $location->radiusMeters);
        // Aucune valeur n'a plus de 2 decimales.
        self::assertSame((string) round($location->latitude, 2), (string) $location->latitude);
        self::assertSame((string) round($location->longitude, 2), (string) $location->longitude);
    }

    public function testMissingOrInvalidCoordinatesGiveNoLocation(): void
    {
        self::assertNull(PublicLocation::degrade(null, null));
        self::assertNull(PublicLocation::degrade('36.8', null));
        self::assertNull(PublicLocation::degrade('', ''));
        self::assertNull(PublicLocation::degrade('abc', '10.1'));
    }

    public function testTheDtoHasNoExactCoordinateAndNoAddress(): void
    {
        $properties = array_map(static fn (\ReflectionProperty $p): string => $p->getName(), (new \ReflectionClass(PublicLocation::class))->getProperties());

        self::assertEqualsCanonicalizing(['latitude', 'longitude', 'radiusMeters'], $properties);
    }
}
