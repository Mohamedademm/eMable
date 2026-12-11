<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property;

use App\Property\Domain\Amenity;
use App\Property\Domain\City;
use App\Property\Domain\Country;
use App\Property\Domain\District;
use App\Property\Domain\ReferenceId;
use App\Property\Domain\Region;
use App\Property\Infrastructure\ReferenceData\ReferenceData;
use App\Property\Infrastructure\ReferenceData\ReferenceDataLoader;

/**
 * Geographie traduite et referentiels : 24 gouvernorats reels, noms FR/AR/EN exacts, chargement idempotent.
 */
final class ReferenceDataTest extends PropertyDatabaseTestCase
{
    /** Les 24 gouvernorats de Tunisie (ISO 3166-2:TN), ecrits ICI independamment de ReferenceData. */
    private const GOVERNORATES = [
        'TN-11' => ['Tunis', 'تونس', 'Tunis'],
        'TN-12' => ['Ariana', 'أريانة', 'Ariana'],
        'TN-13' => ['Ben Arous', 'بن عروس', 'Ben Arous'],
        'TN-14' => ['La Manouba', 'منوبة', 'Manouba'],
        'TN-21' => ['Nabeul', 'نابل', 'Nabeul'],
        'TN-22' => ['Zaghouan', 'زغوان', 'Zaghouan'],
        'TN-23' => ['Bizerte', 'بنزرت', 'Bizerte'],
        'TN-31' => ['Béja', 'باجة', 'Beja'],
        'TN-32' => ['Jendouba', 'جندوبة', 'Jendouba'],
        'TN-33' => ['Le Kef', 'الكاف', 'El Kef'],
        'TN-34' => ['Siliana', 'سليانة', 'Siliana'],
        'TN-41' => ['Kairouan', 'القيروان', 'Kairouan'],
        'TN-42' => ['Kasserine', 'القصرين', 'Kasserine'],
        'TN-43' => ['Sidi Bouzid', 'سيدي بوزيد', 'Sidi Bouzid'],
        'TN-51' => ['Sousse', 'سوسة', 'Sousse'],
        'TN-52' => ['Monastir', 'المنستير', 'Monastir'],
        'TN-53' => ['Mahdia', 'المهدية', 'Mahdia'],
        'TN-61' => ['Sfax', 'صفاقس', 'Sfax'],
        'TN-71' => ['Gafsa', 'قفصة', 'Gafsa'],
        'TN-72' => ['Tozeur', 'توزر', 'Tozeur'],
        'TN-73' => ['Kébili', 'قبلي', 'Kebili'],
        'TN-81' => ['Gabès', 'قابس', 'Gabes'],
        'TN-82' => ['Médenine', 'مدنين', 'Medenine'],
        'TN-83' => ['Tataouine', 'تطاوين', 'Tataouine'],
    ];

    public function testTheMigrationSeededExactlyTheTwentyFourGovernoratesWithExactNames(): void
    {
        $regions = $this->em->getRepository(Region::class)->findAll();

        self::assertCount(24, $regions);
        $found = [];
        foreach ($regions as $region) {
            $found[$region->getCode()] = [$region->getName()->fr(), $region->getName()->ar(), $region->getName()->en()];
            self::assertSame('TN', $region->getCountry()->getCode());
        }
        ksort($found);
        self::assertSame(self::GOVERNORATES, $found);
    }

    public function testCountryAndTranslatedLookup(): void
    {
        $country = $this->em->getRepository(Country::class)->findOneBy(['code' => 'TN']);

        self::assertNotNull($country);
        self::assertSame('Tunisie', $country->getName()->for('fr'));
        self::assertSame('تونس', $country->getName()->for('ar'));
        self::assertSame('Tunisia', $country->getName()->for('en'));
    }

    public function testDemoCitiesAndDistrictsAreLinkedToTheRightParents(): void
    {
        $lac = $this->district('tunis-lac-1');
        self::assertSame('tunis-ville', $lac->getCity()->getCode());
        self::assertSame('TN-11', $lac->getCity()->getRegion()->getCode());
        self::assertSame('البحيرة 1', $lac->getName()->ar());

        self::assertSame('TN-51', $this->city('hammam-sousse')->getRegion()->getCode());
        self::assertSame('الحمامات', $this->city('hammamet')->getName()->ar());
    }

    public function testPropertyTypesAndAmenitiesCarryThreeLanguages(): void
    {
        $types = $this->em->getRepository(\App\Property\Domain\PropertyType::class)->findAll();
        self::assertGreaterThanOrEqual(10, \count($types));
        foreach ($types as $type) {
            self::assertTrue($type->isActive());
            self::assertNotSame('', $type->getName()->ar());
            self::assertNotSame($type->getName()->fr(), $type->getName()->ar());
        }
        self::assertSame('Appartement', $this->type('apartment')->getName()->fr());
        self::assertSame('Terrain', $this->type('land')->getName()->fr());
        self::assertSame('Local commercial', $this->type('shop')->getName()->fr());

        $amenities = $this->em->getRepository(Amenity::class)->findAll();
        self::assertCount(\count(ReferenceData::AMENITIES), $amenities);
    }

    public function testLoadingTwiceChangesNothing(): void
    {
        $counts = fn (): array => array_map(
            fn (string $table): int => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table),
            ['country' => 'country', 'region' => 'region', 'city' => 'city', 'district' => 'district', 'property_type' => 'property_type', 'amenity' => 'amenity'],
        );
        $ids = fn (): array => $this->connection->fetchFirstColumn('SELECT id::text FROM region ORDER BY code');

        $before = $counts();
        $idsBefore = $ids();
        $loader = self::getContainer()->get(ReferenceDataLoader::class);

        $loader->load();
        $loader->load();

        self::assertSame($before, $counts());
        self::assertSame($idsBefore, $ids());
    }

    public function testLoadingRestoresNamesButKeepsManualFlags(): void
    {
        $this->connection->executeStatement("UPDATE property_type SET active = false, name_fr = 'Modifie' WHERE code = 'villa'");
        $this->connection->executeStatement("DELETE FROM district WHERE code = 'tunis-lac-1'");

        self::getContainer()->get(ReferenceDataLoader::class)->load();

        self::assertSame('Villa', $this->connection->fetchOne("SELECT name_fr FROM property_type WHERE code = 'villa'"));
        self::assertFalse((bool) $this->connection->fetchOne("SELECT active FROM property_type WHERE code = 'villa'"), 'the active flag is managed by hand and never overwritten');
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM district WHERE code = 'tunis-lac-1'"), 'a missing row comes back');
    }

    public function testIdentifiersAreDeterministicAcrossEnvironments(): void
    {
        $tunis = $this->em->getRepository(Region::class)->findOneBy(['code' => 'TN-11']);

        self::assertNotNull($tunis);
        self::assertTrue(ReferenceId::for('region', 'TN-11')->equals($tunis->getId()));
        self::assertFalse(ReferenceId::for('city', 'TN-11')->equals($tunis->getId()), 'the kind is part of the identifier');
    }

    public function testEveryDemoParentExists(): void
    {
        foreach (ReferenceData::CITIES as $city) {
            self::assertNotNull($this->em->getRepository(City::class)->findOneBy(['code' => $city['code']]), $city['code']);
        }
        foreach (ReferenceData::DISTRICTS as $district) {
            self::assertNotNull($this->em->getRepository(District::class)->findOneBy(['code' => $district['code']]), $district['code']);
        }
    }
}
