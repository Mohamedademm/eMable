<?php

declare(strict_types=1);

namespace App\Tests\Functional\Public\City;

use App\Property\Domain\Operation;
use App\Tests\Functional\Public\PublicWebTestCase;

/**
 * Pages ville et ville + type (Lot 4.B, L4-j) : donnees REELLES (decompte, fourchette de prix, annonces), noindex sans annonce disponible.
 */
final class CityPageTest extends PublicWebTestCase
{
    public function testCityWithoutPublishedListingsIsNoindex(): void
    {
        // Carthage n'a que des annonces non disponibles : la page existe (ville connue) mais n'est pas indexable.
        foreach (['draft', 'suspended', 'sold', 'rejected'] as $status) {
            $this->fixtures->listing(['city' => 'carthage', 'status' => $status]);
        }
        $this->fixtures->listing(['city' => 'carthage', 'expiresInDays' => -1, 'publishedDaysAgo' => 20]);

        $this->get('/fr/cities/carthage');

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorExists('meta[name="robots"][content="noindex,follow"]');
        self::assertSelectorExists('#city-empty a[href="/fr/listings"]');
        self::assertSelectorNotExists('#city-price-ranges');
        self::assertSelectorNotExists('article[data-card]');
        self::assertStringContainsString('<bdi>0</bdi>', $this->body());
    }

    public function testCityWithPublishedListingsIsIndexableAndShowsRealData(): void
    {
        $this->fixtures->listing(['city' => 'tunis-ville', 'title' => 'Vente 100', 'price' => 100_000_000, 'type' => 'apartment']);
        $this->fixtures->listing(['city' => 'tunis-ville', 'title' => 'Vente 300', 'price' => 300_000_000, 'type' => 'villa']);
        $this->fixtures->listing(['city' => 'tunis-ville', 'title' => 'Location 900', 'operation' => Operation::Rent, 'price' => 900_000, 'type' => 'apartment']);
        $hidden = [
            $this->fixtures->listing(['city' => 'tunis-ville', 'status' => 'draft', 'title' => 'Brouillon', 'price' => 5_000_000_000]),
            $this->fixtures->listing(['city' => 'tunis-ville', 'status' => 'suspended', 'title' => 'Suspendue']),
            $this->fixtures->listing(['city' => 'tunis-ville', 'expiresInDays' => -1, 'publishedDaysAgo' => 20, 'title' => 'Perimee']),
            $this->fixtures->listing(['city' => 'ariana-ville', 'title' => 'Autre ville']),
        ];

        $this->get('/fr/cities/tunis-ville');

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorNotExists('meta[name="robots"]');
        self::assertSame('3', $this->client->getCrawler()->filter('#city-count bdi')->text());
        self::assertSelectorCount(3, '#city-listings article[data-card="public-listing"]');
        foreach ($hidden as $listing) {
            self::assertStringNotContainsString($listing->getReference(), $this->body());
        }
        // Fourchettes calculees sur les seules annonces disponibles (millimes -> dinars) : vente 100 000 a 300 000, location 900.
        self::assertSelectorExists('#city-price-ranges [data-operation="sale"]');
        self::assertSelectorExists('#city-price-ranges [data-operation="rent"]');
        self::assertStringNotContainsString('5000000', $this->body());
        // Lien vers le catalogue filtre sur la ville.
        self::assertSelectorExists('#city-see-all[href*="city=tunis-ville"]');
        // Types proposes : ceux du referentiel actif, vers la page ville + type.
        self::assertSelectorExists('#city-types a[href="/fr/cities/tunis-ville/villa"]');
        self::assertSame('no-cache, private', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertFalse($this->client->getResponse()->headers->has('Set-Cookie'));
    }

    public function testCityAndTypePageCountsOnlyThatType(): void
    {
        $villa = $this->fixtures->listing(['city' => 'tunis-ville', 'type' => 'villa', 'title' => 'Une villa']);
        $flat = $this->fixtures->listing(['city' => 'tunis-ville', 'type' => 'apartment', 'title' => 'Un appartement']);

        $this->get('/fr/cities/tunis-ville/villa');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('1', $this->client->getCrawler()->filter('#city-count bdi')->text());
        self::assertStringContainsString($villa->getReference(), $this->body());
        self::assertStringNotContainsString($flat->getReference(), $this->body());

        // Une ville + un type sans annonce : page valide mais noindex.
        $this->get('/fr/cities/tunis-ville/farm');
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorExists('meta[name="robots"][content="noindex,follow"]');
    }

    public function testUnknownCityTypeAndMalformedCodesAre404(): void
    {
        foreach (['/fr/cities/ville-inconnue', '/fr/cities/tunis-ville/type-inconnu', '/fr/cities/TUNIS', '/fr/cities/<script>alert(1)</script>', '/fr/cities/tunis-ville/..%2Fadmin', '/fr/cities/tunis-ville%0d%0a'] as $path) {
            $this->get($path);
            self::assertResponseStatusCodeSame(404, $path);
            self::assertStringNotContainsString('<script>alert', $this->body());
        }
    }

    public function testDeactivatedTypeHasNoCityPage(): void
    {
        $this->connection->executeStatement("UPDATE property_type SET active = false WHERE code = 'warehouse'");
        $this->client->getContainer()->get('cache.app')->clear();

        $this->get('/fr/cities/tunis-ville/warehouse');
        self::assertResponseStatusCodeSame(404);
    }
}
