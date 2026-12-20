<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property;

use App\Property\Domain\City;
use App\Property\Domain\District;
use App\Property\Domain\Region;
use App\Property\Ui\Support\ReferenceChoices;

/**
 * L4 : une ville / un quartier / un gouvernorat desactive (colonne `active`, migration 4000) n'est plus propose par les
 * formulaires d'annonce, mais une annonce qui l'utilise le garde et l'affiche toujours.
 */
final class ReferenceChoicesActiveTest extends PropertyDatabaseTestCase
{
    private function choices(): ReferenceChoices
    {
        return self::getContainer()->get(ReferenceChoices::class);
    }

    /**
     * @param list<City|District|Region> $items
     *
     * @return list<string>
     */
    private function codes(array $items): array
    {
        return array_map(static fn (City|District|Region $item): string => $item->getCode(), $items);
    }

    public function testEntitiesMapTheActiveColumnAndDefaultToActive(): void
    {
        self::assertTrue($this->city('tunis-ville')->isActive());
        self::assertTrue($this->district('tunis-lac-1')->isActive());
        self::assertTrue($this->reference(Region::class, 'TN-11')->isActive());

        $this->connection->executeStatement("UPDATE city SET active = false WHERE code = 'hammamet'");
        $this->em->clear();

        self::assertFalse($this->city('hammamet')->isActive());
    }

    public function testADeactivatedCityIsNoLongerOffered(): void
    {
        self::assertContains('hammamet', $this->codes($this->choices()->cities()));

        $this->connection->executeStatement("UPDATE city SET active = false WHERE code = 'hammamet'");
        $this->em->clear();

        $codes = $this->codes($this->choices()->cities());
        self::assertNotContains('hammamet', $codes);
        self::assertContains('tunis-ville', $codes, 'les autres villes restent proposees');
    }

    public function testADeactivatedDistrictIsNoLongerOffered(): void
    {
        self::assertContains('tunis-lac-1', $this->codes($this->choices()->districts()));

        $this->connection->executeStatement("UPDATE district SET active = false WHERE code = 'tunis-lac-1'");
        $this->em->clear();

        self::assertNotContains('tunis-lac-1', $this->codes($this->choices()->districts()));
    }

    public function testADeactivatedRegionHidesItselfItsCitiesAndTheirDistricts(): void
    {
        self::assertContains('TN-11', $this->codes($this->choices()->regions()));

        $this->connection->executeStatement("UPDATE region SET active = false WHERE code = 'TN-11'");
        $this->em->clear();

        self::assertNotContains('TN-11', $this->codes($this->choices()->regions()));
        self::assertNotContains('tunis-ville', $this->codes($this->choices()->cities()));
        self::assertNotContains('tunis-lac-1', $this->codes($this->choices()->districts()));
        self::assertContains('hammamet', $this->codes($this->choices()->cities()), 'une autre region reste proposee');
    }

    public function testADistrictOfADeactivatedCityIsNoLongerOffered(): void
    {
        $this->connection->executeStatement("UPDATE city SET active = false WHERE code = 'tunis-ville'");
        $this->em->clear();

        self::assertNotContains('tunis-lac-1', $this->codes($this->choices()->districts()));
    }

    public function testAnExistingListingKeepsDisplayingADeactivatedCityAndDistrict(): void
    {
        $property = $this->createProperty($this->alice, null, $this->city('tunis-ville'), $this->district('tunis-lac-1'));
        $propertyId = $property->getId()->toRfc4122();

        $this->connection->executeStatement("UPDATE city SET active = false WHERE code = 'tunis-ville'");
        $this->connection->executeStatement("UPDATE district SET active = false WHERE code = 'tunis-lac-1'");
        $this->em->clear();

        $reloaded = $this->em->getRepository(\App\Property\Domain\Property::class)->find($propertyId);
        self::assertNotNull($reloaded);
        self::assertSame('tunis-ville', $reloaded->getCity()->getCode());
        self::assertSame('Tunis', $reloaded->getCity()->getName()->fr());
        self::assertSame('tunis-lac-1', $reloaded->getDistrict()?->getCode());
        self::assertNotContains('tunis-ville', $this->codes($this->choices()->cities()));
    }
}
