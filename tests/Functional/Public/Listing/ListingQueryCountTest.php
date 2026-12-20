<?php

declare(strict_types=1);

namespace App\Tests\Functional\Public\Listing;

use App\Tests\Functional\Search\SearchWebTestCase;

/** Nombre de requetes SQL borne et constant (L4-o) : fiche <= 8, quel que soit le nombre de photos et d'annonces similaires. */
final class ListingQueryCountTest extends SearchWebTestCase
{
    public function testListingPageUsesABoundedNumberOfQueries(): void
    {
        $few = $this->fixtures->listing(['title' => 'Annonce comptee', 'district' => 'tunis-lac-1', 'amenities' => ['pool'], 'photos' => 1]);
        $path = '/fr/listings/'.$few->getReference().'-annonce-comptee';
        $alone = $this->sqlCountOf(fn () => $this->get($path));
        self::assertResponseStatusCodeSame(200);

        for ($i = 0; $i < 10; ++$i) {
            $this->fixtures->listing(['title' => 'Voisine '.$i, 'photos' => 2]);
        }
        $many = $this->fixtures->listing(['title' => 'Annonce avec voisines', 'district' => 'tunis-lac-1', 'amenities' => ['pool', 'garden'], 'photos' => 12]);
        $count = $this->sqlCountOf(fn () => $this->get('/fr/listings/'.$many->getReference().'-annonce-avec-voisines'));

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorCount(6, '#listing-similar article[data-card="public-listing"]');
        self::assertSelectorCount(12, '#listing-gallery .gallery__thumbs li');
        self::assertGreaterThanOrEqual(3, $count, 'the query journal is active (debug kernel)');
        self::assertLessThanOrEqual(8, $count, 'Listing page: at most 8 SQL queries (L4-o)');
        self::assertSame($alone, $count, 'Same number of queries with 1 photo / 0 similar and 12 photos / 6 similar');
    }
}
