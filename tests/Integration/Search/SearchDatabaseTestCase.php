<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

use App\Identity\Domain\User;
use App\Search\Domain\SearchCriteria;
use App\Search\Domain\SearchCriteriaParser;
use App\Search\Infrastructure\DbalCityStats;
use App\Search\Infrastructure\DbalListingSearch;
use App\Search\Infrastructure\DbalPublicListingQuery;
use App\Search\Infrastructure\DbalSimilarListings;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\Search\SearchFixtures;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;

/**
 * Base des tests du module Search sur la base de TEST (transaction annulee a la fin). Les services sont construits a la main
 * (horloge reelle, cache en memoire) : ils ne dependent que de la connexion.
 */
abstract class SearchDatabaseTestCase extends DatabaseTestCase
{
    protected SearchFixtures $fixtures;
    protected DbalListingSearch $search;
    protected DbalPublicListingQuery $query;
    protected DbalSimilarListings $similar;
    protected DbalCityStats $cityStats;
    protected SearchCriteriaParser $parser;
    protected User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seller = $this->newUser('search-seller');
        $this->em->flush();
        $clock = new NativeClock();
        $this->fixtures = new SearchFixtures($this->em, $this->connection, $this->seller);
        $this->search = new DbalListingSearch($this->connection, $clock, new ArrayAdapter());
        $this->query = new DbalPublicListingQuery($this->connection, $clock);
        $this->similar = new DbalSimilarListings($this->connection, $clock);
        $this->cityStats = new DbalCityStats($this->connection, $clock);
        $this->parser = new SearchCriteriaParser();
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<string> references des resultats de la page demandee, dans l'ordre
     */
    protected function references(array $query = [], string $locale = 'fr'): array
    {
        return array_map(static fn ($card) => $card->reference, $this->search->search($this->parser->parse($query), $locale)->items);
    }

    /**
     * @param array<string, mixed> $query
     */
    protected function criteria(array $query = []): SearchCriteria
    {
        return $this->parser->parse($query);
    }
}
