<?php

declare(strict_types=1);

namespace App\Tests\Integration\Map;

use App\Search\Domain\MapResult;
use App\Search\Infrastructure\DbalMapPoints;
use App\Tests\Integration\Search\SearchDatabaseTestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * Points de la carte (L4-g) sur la base de TEST : plafond, drapeau `truncated`, ordre total, rectangle obligatoire.
 */
final class MapPointsTest extends SearchDatabaseTestCase
{
    private const BBOX = '10.05,36.70,10.30,36.90';

    private function points(int $max = MapResult::MAX_POINTS): DbalMapPoints
    {
        return new DbalMapPoints($this->connection, new NativeClock(), $max);
    }

    public function testPointCapSetsTruncatedAndKeepsTheMostRecentlyPublished(): void
    {
        $references = [];
        foreach ([5, 4, 3, 2, 1] as $daysAgo) {
            $references[$daysAgo] = $this->fixtures->listing(['lat' => '36.80', 'lng' => '10.18', 'publishedDaysAgo' => $daysAgo])->getReference();
        }

        $capped = $this->points(3)->within($this->criteria(['bbox' => self::BBOX]));
        self::assertTrue($capped->truncated, 'More listings than the cap: truncated');
        self::assertCount(3, $capped->points);
        // Ordre total : les 3 plus recentes (publiees il y a 1, 2 et 3 jours), toujours le meme extrait.
        self::assertSame([$references[1], $references[2], $references[3]], array_map(static fn ($p) => $p->reference, $capped->points));

        $exact = $this->points(5)->within($this->criteria(['bbox' => self::BBOX]));
        self::assertFalse($exact->truncated, 'Exactly the cap: not truncated');
        self::assertCount(5, $exact->points);

        $roomy = $this->points(6)->within($this->criteria(['bbox' => self::BBOX]));
        self::assertFalse($roomy->truncated);
    }

    public function testTheCapNeverExceedsFiveHundredWhateverTheConfiguration(): void
    {
        $property = new \ReflectionProperty(DbalMapPoints::class, 'maxPoints');
        self::assertSame(500, $property->getValue($this->points(100_000)));
        self::assertSame(1, $property->getValue($this->points(0)));
        self::assertSame(500, MapResult::MAX_POINTS);
    }

    public function testABoundingBoxIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->points()->within($this->criteria([]));
    }

    public function testPointsAreZonesNeverExactPositions(): void
    {
        $this->fixtures->listing(['lat' => '36.806512', 'lng' => '10.181534', 'hideAddress' => true, 'addressLine' => '1 rue Cachee']);
        $this->fixtures->listing(['lat' => '-0.004999', 'lng' => '10.005000', 'hideAddress' => false]);

        $positions = [];
        foreach ($this->points()->within($this->criteria(['bbox' => '9.9,36.0,10.4,37.0']))->points as $point) {
            $positions[] = [$point->location->latitude, $point->location->longitude, $point->location->radiusMeters];
        }
        foreach ($this->points()->within($this->criteria(['bbox' => '9.9,-1.0,10.4,1.0']))->points as $point) {
            $positions[] = [$point->location->latitude, $point->location->longitude, $point->location->radiusMeters];
        }
        self::assertSame([[36.81, 10.18, 800], [0.0, 10.01, 800]], $positions);
    }
}
