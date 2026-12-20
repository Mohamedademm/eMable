<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Identity\Domain\User;
use App\Tests\Functional\Identity\IdentityWebTestCase;
use App\Tests\Support\Search\SearchFixtures;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Base des tests fonctionnels des pages publiques de recherche (Lot 4.A) : base de TEST, transaction annulee a la fin, adresses en.
 *
 * @example.test. Les pages sont lues dans leur CONTENU (HTML complet), pas seulement leur code HTTP.
 */
abstract class SearchWebTestCase extends IdentityWebTestCase
{
    protected SearchFixtures $fixtures;
    protected User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seller = $this->createUser('search-seller@example.test');
        $this->fixtures = new SearchFixtures($this->em, $this->connection, $this->seller);
    }

    /**
     * @param array<string, string|list<string>> $query
     * @param array<string, string>              $server
     */
    protected function get(string $path, array $query = [], array $server = []): Crawler
    {
        return $this->client->request('GET', $path, $query, [], $server);
    }

    protected function body(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    /** Corps sans les nonces de CSP (propres a chaque requete) : permet de comparer deux reponses octet pour octet. */
    protected function bodyWithoutNonces(): string
    {
        return (string) preg_replace('/(nonce=")[^"]*(")|(<meta name="csp-nonce" content=")[^"]*(")/', '$1$2', $this->body());
    }

    /**
     * Nombre de requetes SQL executees par la derniere requete HTTP (journal de debug de Doctrine).
     */
    protected function sqlCountOf(callable $request): int
    {
        $holder = static::getContainer()->get('doctrine.debug_data_holder');
        // Le journal est vide avant la requete (les requetes des donnees de test n'y figurent pas) ; le noyau le reinitialise aussi au debut de chaque requete.
        $holder->reset();
        $request();

        return \count($holder->getData()['default'] ?? []);
    }
}
