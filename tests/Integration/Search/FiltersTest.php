<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

use App\Property\Domain\Operation;

/**
 * Filtres cumulables = ET : les resultats de la base sont egaux a un calcul independant, en PHP, sur le meme jeu de donnees.
 */
final class FiltersTest extends SearchDatabaseTestCase
{
    /** @var list<array<string, mixed>> */
    private array $model = [];

    private const CITIES = ['tunis-ville', 'sfax-ville', 'la-marsa', 'sousse-ville'];
    private const DISTRICTS = ['tunis-ville' => ['tunis-lac-1', 'tunis-el-menzah'], 'sousse-ville' => ['sousse-khezama']];
    private const TYPES = ['apartment', 'villa', 'land', 'office'];
    private const AMENITIES = ['parking', 'pool', 'garden', 'elevator'];
    private const DAYS = [0, 2, 3, 5, 9, 12, 20, 40, 50];

    private function populate(): void
    {
        mt_srand(20261220);
        for ($i = 0; $i < 70; ++$i) {
            $city = self::CITIES[mt_rand(0, \count(self::CITIES) - 1)];
            $districts = self::DISTRICTS[$city] ?? [];
            $district = [] !== $districts && 0 === mt_rand(0, 1) ? $districts[mt_rand(0, \count($districts) - 1)] : null;
            $operation = 0 === mt_rand(0, 2) ? Operation::Rent : Operation::Sale;
            $fixed = mt_rand(0, 9) > 0; // 10 % sur demande
            $dinars = Operation::Rent === $operation ? mt_rand(3, 40) * 100 : mt_rand(5, 120) * 10_000;
            $type = self::TYPES[mt_rand(0, \count(self::TYPES) - 1)];
            $amenities = array_values(array_filter(self::AMENITIES, static fn (): bool => 0 === mt_rand(0, 2)));
            $state = mt_rand(0, 9);
            $row = [
                'operation' => $operation,
                'type' => $type,
                'city' => $city,
                'district' => $district,
                'price' => $fixed ? $dinars * 1000 : null,
                'area' => 0 === mt_rand(0, 9) ? null : mt_rand(2, 40) * 10,
                'rooms' => 0 === mt_rand(0, 9) ? null : mt_rand(0, 7),
                'bedrooms' => 0 === mt_rand(0, 9) ? null : mt_rand(0, 5),
                'bathrooms' => 0 === mt_rand(0, 9) ? null : mt_rand(0, 4),
                'newBuild' => 0 === mt_rand(0, 3),
                'amenities' => $amenities,
                'publishedDaysAgo' => self::DAYS[mt_rand(0, \count(self::DAYS) - 1)],
                'status' => $state < 8 ? 'published' : (8 === $state ? 'draft' : 'archived'),
                'expiresInDays' => 7 === $state ? -2 : 60,
            ];
            $row['available'] = 'published' === $row['status'] && 60 === $row['expiresInDays'];
            $listing = $this->fixtures->listing([
                'title' => 'Bien numero '.$i,
                'status' => $row['status'],
                'operation' => $operation,
                'type' => $type,
                'city' => $city,
                'district' => $district,
                'price' => $row['price'],
                'area' => $row['area'],
                'rooms' => $row['rooms'],
                'bedrooms' => $row['bedrooms'],
                'bathrooms' => $row['bathrooms'],
                'newBuild' => $row['newBuild'],
                'amenities' => $amenities,
                'publishedDaysAgo' => $row['publishedDaysAgo'],
                'expiresInDays' => $row['expiresInDays'],
            ]);
            $row['reference'] = $listing->getReference();
            $this->model[] = $row;
        }
        $this->em->clear();
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $f
     */
    private function expectedMatch(array $row, array $f): bool
    {
        if (!$row['available']) {
            return false;
        }
        if (isset($f['op']) && $row['operation'] !== ('buy' === $f['op'] ? Operation::Sale : Operation::Rent)) {
            return false;
        }
        foreach (['type', 'city', 'district'] as $key) {
            if (isset($f[$key]) && $row[$key] !== $f[$key]) {
                return false;
            }
        }
        if (isset($f['price_min']) || isset($f['price_max'])) {
            if (null === $row['price']) {
                return false;
            }
            $dinars = $row['price'] / 1000;
            if (isset($f['price_min']) && $dinars < (int) $f['price_min']) {
                return false;
            }
            if (isset($f['price_max']) && $dinars > (int) $f['price_max']) {
                return false;
            }
        }
        foreach (['area_min' => ['>=', 'area'], 'area_max' => ['<=', 'area'], 'rooms' => ['>=', 'rooms'], 'bedrooms' => ['>=', 'bedrooms'], 'bathrooms' => ['>=', 'bathrooms']] as $param => [$op, $field]) {
            if (!isset($f[$param])) {
                continue;
            }
            if (null === $row[$field]) {
                return false;
            }
            $ok = '>=' === $op ? $row[$field] >= (int) $f[$param] : $row[$field] <= (int) $f[$param];
            if (!$ok) {
                return false;
            }
        }
        if (isset($f['amenity']) && [] !== array_diff($f['amenity'], $row['amenities'])) {
            return false;
        }
        if (isset($f['new']) && !$row['newBuild']) {
            return false;
        }
        if (isset($f['since']) && $row['publishedDaysAgo'] > (int) $f['since']) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<string>
     */
    private function allPages(array $query): array
    {
        $found = [];
        for ($page = 1; $page <= 40; ++$page) {
            $refs = $this->references($query + ['page' => (string) $page, 'per_page' => '12']);
            if ([] === $refs) {
                break;
            }
            array_push($found, ...$refs);
        }

        return $found;
    }

    public function testCombinedFiltersMatchAnIndependentComputation(): void
    {
        $this->populate();
        mt_srand(77);
        $matched = 0;
        $nonEmpty = 0;

        $combos = [
            [],
            ['op' => 'buy'],
            ['op' => 'rent'],
            ['op' => 'buy', 'type' => 'villa'],
            ['city' => 'tunis-ville', 'district' => 'tunis-lac-1'],
            ['price_min' => '100000', 'price_max' => '800000'],
            ['op' => 'rent', 'price_max' => '1500'],
            ['area_min' => '100', 'area_max' => '250'],
            ['rooms' => '3', 'bedrooms' => '2', 'bathrooms' => '1'],
            ['amenity' => ['pool', 'garden']],
            ['amenity' => ['parking']],
            ['new' => '1'],
            ['since' => '7'],
            ['since' => '30', 'op' => 'buy', 'new' => '1'],
            ['op' => 'buy', 'type' => 'apartment', 'city' => 'tunis-ville', 'rooms' => '2', 'price_max' => '600000', 'amenity' => ['elevator']],
        ];
        for ($i = 0; $i < 25; ++$i) {
            $combo = [];
            if (mt_rand(0, 1)) {
                $combo['op'] = mt_rand(0, 1) ? 'buy' : 'rent';
            }
            if (mt_rand(0, 1)) {
                $combo['type'] = self::TYPES[mt_rand(0, 3)];
            }
            if (mt_rand(0, 2) > 0) {
                $combo['city'] = self::CITIES[mt_rand(0, 3)];
            }
            if (mt_rand(0, 2) > 0) {
                $combo['price_min'] = (string) (mt_rand(1, 50) * 1000);
            }
            if (mt_rand(0, 2) > 0) {
                $combo['area_min'] = (string) (mt_rand(2, 20) * 10);
            }
            if (mt_rand(0, 3) > 0) {
                $combo['rooms'] = (string) mt_rand(1, 5);
            }
            if (0 === mt_rand(0, 3)) {
                $combo['amenity'] = [self::AMENITIES[mt_rand(0, 3)]];
            }
            if (0 === mt_rand(0, 3)) {
                $combo['since'] = (string) [1, 7, 30][mt_rand(0, 2)];
            }
            $combos[] = $combo;
        }

        foreach ($combos as $combo) {
            $expected = [];
            foreach ($this->model as $row) {
                if ($this->expectedMatch($row, $combo)) {
                    $expected[] = $row['reference'];
                }
            }
            $actual = $this->allPages($combo);

            self::assertCount(\count(array_unique($actual)), $actual, 'No duplicate across pages for '.json_encode($combo));
            sort($expected);
            sort($actual);
            self::assertSame($expected, $actual, 'Filters '.json_encode($combo));
            $matched += \count($expected);
            $nonEmpty += [] === $expected ? 0 : 1;
        }

        // Le jeu discrimine vraiment : des combinaisons non vides ET des combinaisons vides ou partielles.
        self::assertGreaterThan(15, $nonEmpty);
        self::assertGreaterThan(100, $matched);
        self::assertLessThan(\count($combos) * 70, $matched);
    }

    public function testEachSortOrderIsMonotonicAndComplete(): void
    {
        $this->populate();
        $availablePrices = [];
        $availableAreas = [];
        foreach ($this->model as $row) {
            if ($row['available']) {
                $availablePrices[$row['reference']] = $row['price'];
                $availableAreas[$row['reference']] = $row['area'];
            }
        }

        $byPriceAsc = $this->allPages(['sort' => 'price_asc']);
        $byPriceDesc = $this->allPages(['sort' => 'price_desc']);
        $byArea = $this->allPages(['sort' => 'area_desc']);
        $newest = $this->allPages(['sort' => 'newest']);

        foreach ([$byPriceAsc, $byPriceDesc, $byArea, $newest] as $list) {
            self::assertCount(\count($availablePrices), $list);
            self::assertCount(\count($list), array_unique($list));
        }
        $keys = static fn (array $refs, array $map): array => array_map(static fn (string $r): ?int => $map[$r], $refs);
        $asc = $keys($byPriceAsc, $availablePrices);
        $nulls = \count(array_filter($asc, static fn ($v): bool => null === $v));
        self::assertSame(array_fill(0, $nulls, null), \array_slice($asc, \count($asc) - $nulls), 'Missing prices last');
        $priced = \array_slice($asc, 0, \count($asc) - $nulls);
        $sorted = $priced;
        sort($sorted);
        self::assertSame($sorted, $priced, 'Ascending price');
        $desc = array_values(array_filter($keys($byPriceDesc, $availablePrices), static fn ($v): bool => null !== $v));
        $sortedDesc = $desc;
        rsort($sortedDesc);
        self::assertSame($sortedDesc, $desc, 'Descending price');
        $areas = array_values(array_filter($keys($byArea, $availableAreas), static fn ($v): bool => null !== $v));
        $sortedAreas = $areas;
        rsort($sortedAreas);
        self::assertSame($sortedAreas, $areas, 'Descending area');
    }

    public function testPriceFilterIgnoresListingsInAnotherCurrencyAndFreeOnes(): void
    {
        $tnd = $this->fixtures->listing(['title' => 'En dinars', 'price' => 200_000_000]);
        $onRequest = $this->fixtures->listing(['title' => 'Sur demande', 'price' => null]);
        $this->connection->executeStatement("UPDATE listing SET price_currency = 'EUR' WHERE reference = :r", ['r' => $this->fixtures->listing(['title' => 'En euros', 'price' => 200_000_000])->getReference()]);

        $refs = $this->references(['price_min' => '1', 'price_max' => '1000000']);

        self::assertSame([$tnd->getReference()], $refs);
        self::assertContains($onRequest->getReference(), $this->references([]));
    }

    public function testTheBoundingBoxUsesRoundedCoordinatesSoItCannotLocateAHiddenAddress(): void
    {
        $hidden = $this->fixtures->listing(['title' => 'Adresse masquee', 'lat' => '36.806512', 'lng' => '10.181533', 'hideAddress' => true]);

        // Le bien est a (36.806512, 10.181533) : le public ne connait que la cellule arrondie (36.81 / 10.18). Un rectangle tres fin
        // autour de la position EXACTE ne contient pas le point arrondi : il ne "decouvre" rien ; seul un rectangle qui couvre la cellule trouve le bien.
        self::assertSame([$hidden->getReference()], $this->references(['bbox' => '10.175,36.805,10.185,36.815']));
        self::assertSame([$hidden->getReference()], $this->references(['bbox' => '10.18,36.81,10.19,36.82']));
        self::assertSame([], $this->references(['bbox' => '10.1815,36.8065,10.1816,36.8066']), 'A box around the exact point finds nothing');
        self::assertSame([], $this->references(['bbox' => '10.1815,36.8060,10.1816,36.8070']));
        self::assertSame([], $this->references(['bbox' => '10.185,36.805,10.2,36.8055']));
    }
}
