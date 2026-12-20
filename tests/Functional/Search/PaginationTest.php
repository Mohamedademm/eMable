<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

/**
 * Plafond de page cote HTTP : au-dela de la page 40, 404 (anti-aspiration) ; en deca, le catalogue repond.
 */
final class PaginationTest extends SearchWebTestCase
{
    public function testPageBeyondTheCapIs404AndOrderIsTotal(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $this->fixtures->listing(['title' => 'Annonce numero '.$i, 'price' => 100_000_000, 'publishedDaysAgo' => 3]);
        }
        $this->connection->executeStatement("UPDATE listing SET published_at = '2026-12-10 08:00:00', expires_at = '2027-12-10 08:00:00'");

        $titles = [];
        foreach ([1, 2, 3] as $page) {
            $crawler = $this->get('/fr/listings', ['per_page' => '12', 'page' => (string) $page, 'sort' => 'price_asc']);
            self::assertResponseIsSuccessful();
            foreach ($crawler->filter('article[data-card="public-listing"] .listing-card__title a') as $link) {
                $titles[] = $link->textContent;
            }
        }
        self::assertCount(30, $titles);
        self::assertCount(30, array_unique($titles), 'No duplicate across pages');

        $this->get('/fr/listings', ['page' => '41']);
        self::assertResponseStatusCodeSame(404);
        $this->get('/fr/listings', ['page' => '1000']);
        self::assertResponseStatusCodeSame(404);
        $this->get('/fr/listings', ['page' => '40', 'per_page' => '48']);
        self::assertResponseIsSuccessful();
    }

    public function testPaginationLinksAreCanonicalAndBounded(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $this->fixtures->listing(['title' => 'Annonce numero '.$i]);
        }

        $crawler = $this->get('/fr/listings', ['per_page' => '12', 'op' => 'buy', 'zzz' => '1']);
        $links = $crawler->filter('nav.pagination a')->each(static fn ($a): string => (string) $a->attr('href'));

        self::assertNotEmpty($links);
        foreach ($links as $href) {
            self::assertStringStartsWith('/fr/listings?', $href);
            self::assertStringNotContainsString('zzz', $href, 'An ignored parameter never reaches the links');
            self::assertStringContainsString('op=buy', $href);
            self::assertMatchesRegularExpression('/page=[2-3]\b/', $href);
        }
        self::assertSelectorExists('nav.pagination [aria-current="page"]');
    }
}
