<?php

declare(strict_types=1);

namespace App\Tests\Functional\Seo;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Canoniques et indexabilite (Lot 4.S, L4-m) : balises lues dans le DOM, UNE seule balise robots par page.
 */
final class CanonicalTest extends SeoWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures->listing(['title' => 'Appartement canonique', 'city' => 'tunis-ville', 'type' => 'apartment', 'price' => 150_000_000]);
        $this->fixtures->listing(['title' => 'Villa canonique', 'city' => 'tunis-ville', 'type' => 'villa', 'price' => 900_000_000]);
    }

    /**
     * @return iterable<string, array{string, string}> [chemin demande, canonique attendue (chemin + requete)]
     */
    public static function noindexPages(): iterable
    {
        yield 'price filter' => ['/fr/listings?op=buy&type=apartment&price_max=200000', '/fr/listings?op=buy&type=apartment'];
        yield 'sort' => ['/fr/listings?op=buy&sort=price_asc', '/fr/listings?op=buy'];
        yield 'page 2' => ['/fr/listings?op=buy&type=villa&page=2', '/fr/listings?op=buy&type=villa'];
        yield 'text query' => ['/fr/listings?op=buy&q=villa', '/fr/listings?op=buy'];
        yield 'view and bbox' => ['/fr/listings?op=buy&view=list&bbox=10,36,11,37', '/fr/listings?op=buy'];
        yield 'rooms and amenity' => ['/fr/listings?op=buy&type=apartment&city=tunis-ville&rooms=3', '/fr/listings?city=tunis-ville&op=buy&type=apartment'];
        yield 'no operation' => ['/fr/listings?type=villa', '/fr/listings'];
        yield 'per page' => ['/fr/listings?op=buy&per_page=12', '/fr/listings?op=buy'];
    }

    #[DataProvider('noindexPages')]
    public function testFilteredSortedAndPaginatedPagesAreNoindexWithCleanCanonical(string $path, string $expectedCanonical): void
    {
        $this->getPath($path);

        // Pas de 200 exige ici pour une page vide : seul compte ce que le robot lit.
        self::assertContains($this->client->getResponse()->getStatusCode(), [200], $path);
        self::assertSame(['noindex,follow'], $this->robotsMeta(), $path.': exactly one robots tag, noindex,follow');
        $canonical = (string) $this->canonical();
        self::assertSame(self::ORIGIN.$expectedCanonical, $canonical, $path);
        self::assertSame([], $this->alternates(), $path);
        // La canonique est elle-meme indexable : pas de chaine de canoniques ni de canonique vers une page noindex.
        $this->getPath($this->localPath($canonical));
        self::assertSame([], $this->robotsMeta(), $canonical.' (the canonical target) must be indexable');
        self::assertSame($canonical, $this->canonical());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function indexablePages(): iterable
    {
        yield 'operation' => ['/fr/listings?op=buy'];
        yield 'operation and type' => ['/fr/listings?op=buy&type=villa'];
        yield 'operation, type, city' => ['/fr/listings?city=tunis-ville&op=buy&type=villa'];
        yield 'home' => ['/fr'];
        yield 'home with a tab' => ['/fr?transaction=rent'];
        yield 'city' => ['/fr/cities/tunis-ville'];
    }

    #[DataProvider('indexablePages')]
    public function testCleanBasesAreIndexableWithTheirOwnCanonical(string $path): void
    {
        $this->getPath($path);

        self::assertResponseStatusCodeSame(200, $path);
        self::assertSame([], $this->robotsMeta(), $path);
        $expected = self::ORIGIN.('/fr?transaction=rent' === $path ? '/fr' : $path);
        self::assertSame($expected, $this->canonical(), $path);
    }

    public function testUnknownParametersAreDroppedFromTheCanonicalUrl(): void
    {
        // Un parametre inconnu est ignore par le parseur : la page EST la base indexable, et sa canonique n'en garde aucune trace.
        $this->getPath('/fr/listings?op=buy&utm_source=news&fbclid=abc');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::ORIGIN.'/fr/listings?op=buy', $this->canonical());
        self::assertSame([], $this->robotsMeta());
    }

    public function testACatalogWithoutResultsIsNotIndexable(): void
    {
        $this->getPath('/fr/listings?op=rent&type=land');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['noindex,follow'], $this->robotsMeta());
    }

    public function testAgencySecondPageIsNoindexWithCanonicalToTheFirstPage(): void
    {
        $organization = $this->createOrganization('agence-pagination');
        $this->connection->executeStatement('UPDATE organization SET public_profile_enabled = true WHERE id = ?', [$organization->getId()->toRfc4122()]);

        $this->getPath('/fr/agencies/agence-pagination?page=2');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['noindex,follow'], $this->robotsMeta());
        self::assertSame(self::ORIGIN.'/fr/agencies/agence-pagination', $this->canonical());
    }

    public function testListingCanonicalIsStableWhateverTheRequestedKey(): void
    {
        $listing = $this->fixtures->listing(['title' => 'Villa stable']);
        $reference = $listing->getReference();

        $this->getPath('/ar/listings/'.$reference.'-villa-stable?utm_source=x&ref=y');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::ORIGIN.'/ar/listings/'.$reference.'-villa-stable', $this->canonical());
        self::assertSame([], $this->robotsMeta());
    }

    public function testReservedListingIsNoindexButStillHasItsCanonical(): void
    {
        $listing = $this->fixtures->listing(['status' => 'reserved', 'title' => 'Reservee visible']);

        $this->getPath('/fr/listings/'.$listing->getReference().'-reservee-visible');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['noindex,follow'], $this->robotsMeta());
        self::assertSame(self::ORIGIN.'/fr/listings/'.$listing->getReference().'-reservee-visible', $this->canonical());
    }

    public function testPageWithItsOwnRobotsTagNeverGetsASecondOne(): void
    {
        // Gabarit prive (aucun SEO calcule) et page publique noindex : une seule balise robots dans les deux cas.
        $this->getPath('/fr/login');
        self::assertCount(1, $this->robotsMeta());

        $this->getPath('/fr/listings?op=buy&sort=price_asc');
        self::assertCount(1, $this->robotsMeta());
    }
}
