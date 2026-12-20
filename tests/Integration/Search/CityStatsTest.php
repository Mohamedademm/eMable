<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

use App\Property\Domain\Operation;
use App\Property\Domain\RentPeriod;

final class CityStatsTest extends SearchDatabaseTestCase
{
    public function testCountsAndPriceRangesComeFromAvailableListingsOnly(): void
    {
        $this->fixtures->listing(['price' => 100_000_000]);
        $this->fixtures->listing(['price' => 300_000_000]);
        $this->fixtures->listing(['price' => 900_000_000, 'status' => 'draft']);
        $this->fixtures->listing(['price' => 800_000_000, 'status' => 'published', 'expiresInDays' => -1, 'publishedDaysAgo' => 5]);
        $this->fixtures->listing(['operation' => Operation::Rent, 'price' => 800_000, 'rentPeriod' => RentPeriod::Month]);
        $this->fixtures->listing(['operation' => Operation::Rent, 'price' => 50_000, 'rentPeriod' => RentPeriod::Day]);
        $this->fixtures->listing(['price' => null]);
        $this->fixtures->listing(['city' => 'sfax-ville']);

        $stats = $this->cityStats->forCity('tunis-ville', null, 'fr');

        self::assertNotNull($stats);
        self::assertSame(5, $stats->publishedCount); // 2 ventes a prix fixe + 1 vente sur demande + 2 locations
        self::assertSame(['count' => 2, 'min' => 100_000_000, 'max' => 300_000_000], $stats->priceRange(Operation::Sale));
        self::assertSame(['count' => 1, 'min' => 800_000, 'max' => 800_000], $stats->priceRange(Operation::Rent), 'Only monthly rents are comparable');
        self::assertSame('Tunis', $stats->cityName);
        self::assertSame(2, $this->cityStats->forCity('tunis-ville', 'apartment', 'fr')?->priceRange(Operation::Sale)['count'] ?? 0);
        self::assertSame(0, $this->cityStats->forCity('tunis-ville', 'villa', 'fr')?->publishedCount);
    }

    public function testACityWithoutListingsHasAZeroCountAndAnUnknownCodeHasNothing(): void
    {
        self::assertSame(0, $this->cityStats->forCity('bizerte-ville', null, 'fr')?->publishedCount);
        self::assertNull($this->cityStats->forCity('atlantide', null, 'fr'));
        self::assertNull($this->cityStats->forCity("x'; DROP TABLE city;--", null, 'fr'));
    }
}
