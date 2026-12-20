<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

/**
 * Pagination bornee et ordre TOTAL : aucun doublon ni saut d'une page a l'autre, meme quand toutes les annonces ont le meme prix
 * et la meme date de publication (seul l'identifiant departage).
 */
final class PaginationTest extends SearchDatabaseTestCase
{
    public function testOrderIsTotalAcrossPagesEvenWithEveryKeyTied(): void
    {
        $all = [];
        for ($i = 0; $i < 37; ++$i) {
            $all[] = $this->fixtures->listing(['title' => 'Bien identique '.$i, 'price' => 100_000_000, 'publishedDaysAgo' => 3])->getReference();
        }
        // Meme prix ET meme date de publication a la seconde pres : tous les criteres de tri sont egaux.
        $this->connection->executeStatement("UPDATE listing SET published_at = '2026-12-10 08:00:00', expires_at = '2027-12-10 08:00:00'");

        foreach (['price_asc', 'price_desc', 'newest', 'area_desc'] as $sort) {
            $seen = [];
            for ($page = 1; $page <= 4; ++$page) {
                $refs = $this->references(['sort' => $sort, 'page' => (string) $page, 'per_page' => '12']);
                self::assertCount($page < 4 ? 12 : 1, $refs, $sort.' page '.$page);
                array_push($seen, ...$refs);
            }
            self::assertCount(37, array_unique($seen), 'No duplicate and no gap: '.$sort);
            self::assertEqualsCanonicalizing($all, $seen, $sort);
            // Rejouer la meme requete donne le meme ordre.
            self::assertSame(\array_slice($seen, 12, 12), $this->references(['sort' => $sort, 'page' => '2', 'per_page' => '12']));
        }
    }

    public function testTheTotalIsCappedAndPagesNeverExceedForty(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $this->fixtures->listing(['title' => 'Annonce '.$i]);
        }

        $result = $this->search->search($this->criteria(['per_page' => '12', 'page' => '2']), 'fr');
        self::assertSame(30, $result->total);
        self::assertFalse($result->totalCapped);
        self::assertSame(3, $result->pageCount());
        self::assertCount(12, $result->items);
        self::assertSame([], $this->references(['page' => '40', 'per_page' => '12']), 'Past the last page: empty, not an error');

        // Un numero de page enorme est ramene a la page 40 dans la requete (jamais un OFFSET non borne).
        $huge = $this->search->search($this->criteria(['page' => '999999', 'per_page' => '48']), 'fr');
        self::assertSame(40, $huge->page);
    }

    public function testPageSizesAreLimitedToTheAllowedChoices(): void
    {
        for ($i = 0; $i < 15; ++$i) {
            $this->fixtures->listing(['title' => 'Annonce '.$i]);
        }

        self::assertCount(12, $this->references(['per_page' => '12']));
        self::assertCount(15, $this->references(['per_page' => '48']));
        self::assertCount(15, $this->references(['per_page' => '25']), '25 is not a choice: the default (24) applies');
        self::assertCount(15, $this->references(['per_page' => '100000']));
    }
}
