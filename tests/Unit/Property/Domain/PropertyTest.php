<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Domain;

use App\Identity\Domain\User;
use App\Property\Domain\Amenity;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\PropertyDetails;
use App\Shared\Domain\I18n\TranslatedName;
use App\Tests\Support\CatalogFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PropertyTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        $this->owner = new User('proprietaire@example.test', CatalogFactory::now());
    }

    public function testADistrictMustBelongToTheCity(): void
    {
        $tunis = CatalogFactory::city('tunis-ville');
        $sousse = CatalogFactory::city('sousse-ville');
        $lac = CatalogFactory::district($tunis);

        $property = CatalogFactory::property($this->owner, city: $tunis, district: $lac);
        self::assertSame($lac, $property->getDistrict());

        $this->assertCode('property.location.district_outside_city', fn () => CatalogFactory::property($this->owner, city: $sousse, district: $lac));
        $this->assertCode('property.location.district_outside_city', fn () => $property->relocate($sousse, $lac, null, null, null, true, CatalogFactory::now()));
        self::assertSame($tunis, $property->getCity(), 'a refused relocation changes nothing');
    }

    #[DataProvider('badCoordinates')]
    public function testIncoherentCoordinatesAreRefused(?string $latitude, ?string $longitude): void
    {
        $property = CatalogFactory::property($this->owner);

        $this->assertCode('property.location.invalid_coordinates', fn () => $property->relocate($property->getCity(), null, null, $latitude, $longitude, true, CatalogFactory::now()));
        self::assertNull($property->getLatitude());
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function badCoordinates(): iterable
    {
        yield 'latitude only' => ['36.8', null];
        yield 'longitude only' => [null, '10.1'];
        yield 'latitude out of range' => ['90.5', '10.1'];
        yield 'longitude out of range' => ['36.8', '180.01'];
        yield 'not a number' => ['abc', '10.1'];
        yield 'too many decimals' => ['36.8000001', '10.1'];
        yield 'injection attempt' => ["36.8'; DROP TABLE property;--", '10.1'];
    }

    public function testExactAddressIsHiddenByDefaultAndCoordinatesAreBlurred(): void
    {
        $property = CatalogFactory::property($this->owner);
        $property->relocate($property->getCity(), null, '12 rue de Marseille', '36.806389', '10.181667', true, CatalogFactory::now());

        self::assertTrue($property->isExactAddressHidden());
        self::assertNull($property->publicAddressLine());
        self::assertSame(['latitude' => '36.81', 'longitude' => '10.18'], $property->publicCoordinates());
        self::assertSame('12 rue de Marseille', $property->getAddressLine(), 'the owner still sees the exact address');

        $property->relocate($property->getCity(), null, '12 rue de Marseille', '36.806389', '10.181667', false, CatalogFactory::now());
        self::assertSame('12 rue de Marseille', $property->publicAddressLine());
        self::assertSame(['latitude' => '36.806389', 'longitude' => '10.181667'], $property->publicCoordinates());
    }

    public function testNoCoordinatesMeansNoPublicCoordinates(): void
    {
        self::assertNull(CatalogFactory::property($this->owner)->publicCoordinates());
    }

    public function testAmenitiesAreSynchronisedWithoutDuplicates(): void
    {
        $property = CatalogFactory::property($this->owner);
        $parking = new Amenity('parking', new TranslatedName('Parking', 'موقف', 'Parking'));
        $pool = new Amenity('pool', new TranslatedName('Piscine', 'مسبح', 'Pool'));
        $now = CatalogFactory::now();

        $property->syncAmenities([$parking, $pool, $parking], $now);
        self::assertCount(2, $property->getAmenities());

        $property->syncAmenities([$pool], $now);
        self::assertSame([$pool], $property->getAmenities());

        $property->syncAmenities([], $now);
        self::assertSame([], $property->getAmenities());
    }

    #[DataProvider('badDetails')]
    public function testDetailsOutOfRangeAreRefused(callable $make): void
    {
        $this->assertCode('property.detail.invalid', $make);
    }

    /**
     * @return iterable<string, array{callable}>
     */
    public static function badDetails(): iterable
    {
        yield 'zero surface' => [static fn () => new PropertyDetails(livingArea: 0)];
        yield 'negative land area' => [static fn () => new PropertyDetails(landArea: -4)];
        yield 'too many rooms' => [static fn () => new PropertyDetails(rooms: 100)];
        yield 'year in the distant past' => [static fn () => new PropertyDetails(yearBuilt: 1500)];
        yield 'negative bathrooms' => [static fn () => new PropertyDetails(bathrooms: -1)];
    }

    public function testTranslatedNamesNeedAllThreeLanguagesAndFallBackToFrench(): void
    {
        $name = new TranslatedName('Tunisie', 'تونس', 'Tunisia');

        self::assertSame('تونس', $name->for('ar'));
        self::assertSame('Tunisia', $name->for('en'));
        self::assertSame('Tunisie', $name->for('fr'));
        self::assertSame('Tunisie', $name->for('de'), 'unknown language falls back to French');

        $this->expectException(\InvalidArgumentException::class);
        new TranslatedName('Tunisie', '', 'Tunisia');
    }

    private function assertCode(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Expected error '.$code);
        } catch (PropertyError $e) {
            self::assertSame($code, $e->getErrorCode());
        }
    }
}
