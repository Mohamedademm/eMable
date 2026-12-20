<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

/**
 * Aucun N+1 (L4-o) : le nombre de requetes SQL d'une page de catalogue ne depend pas du nombre de resultats.
 * Une page = lignes + comptage (omis quand la premiere page n'est pas pleine) + listes de filtres (une requete, mises en cache) : 6 au plus.
 */
final class QueryCountTest extends SearchWebTestCase
{
    private function populate(int $from, int $to): void
    {
        for ($i = $from; $i < $to; ++$i) {
            $this->fixtures->listing(['title' => 'Annonce '.$i, 'photos' => 2, 'district' => 'tunis-lac-1', 'amenities' => ['pool', 'garden'], 'city' => 'tunis-ville']);
        }
        $this->client->getContainer()->get('cache.app')->clear();
    }

    public function testCatalogQueryCountDoesNotGrowWithResults(): void
    {
        $this->populate(0, 1);
        $one = $this->sqlCountOf(fn () => $this->get('/fr/listings'));
        $oneWithText = $this->sqlCountOf(fn () => $this->get('/fr/listings', ['q' => 'annonce', 'city' => 'tunis-ville']));
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, 'article[data-card="public-listing"]');

        // Deux pages pleines de tailles tres differentes : meme nombre de requetes.
        $this->populate(1, 25);
        $full = $this->sqlCountOf(fn () => $this->get('/fr/listings'));
        self::assertSelectorCount(24, 'article[data-card="public-listing"]');
        $this->populate(25, 80);
        $fuller = $this->sqlCountOf(fn () => $this->get('/fr/listings'));
        self::assertSelectorCount(24, 'article[data-card="public-listing"]');
        $fullerPerPage = $this->sqlCountOf(fn () => $this->get('/fr/listings', ['q' => 'annonce', 'city' => 'tunis-ville', 'district' => 'tunis-lac-1', 'amenity' => ['pool', 'garden'], 'sort' => 'relevance', 'per_page' => '48']));
        self::assertSelectorCount(48, 'article[data-card="public-listing"]');

        self::assertSame($full, $fuller, 'Same number of queries for 25 and 80 matching listings');
        self::assertLessThanOrEqual(6, $full);
        self::assertLessThanOrEqual(6, $fullerPerPage);
        self::assertLessThanOrEqual(6, $one);
        self::assertLessThanOrEqual(6, $oneWithText);
        self::assertGreaterThanOrEqual(2, $full);
        // 48 cartes avec un filtre de ville (une requete de quartiers de plus) ne coutent pas plus : la photo et l'agence sont lues par jointure.
        self::assertLessThanOrEqual($full + 1, $fullerPerPage);
    }
}
