<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Moderation;

use Symfony\Component\DomCrawler\Crawler;

/**
 * Ecrans de moderation, accessibilite et lisibilite mobile (3.D) : zone defilante de la file nommee et atteignable au
 * clavier, liens d'ancrage en tete de la fiche de revue (vers des cibles qui existent), filtres compacts de la file.
 */
final class QueueAndReviewAccessibilityTest extends ModerationWebTestCase
{
    public function testTheQueueScrollAreaIsAFocusableNamedRegion(): void
    {
        $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);

        $crawler = $this->client->request('GET', '/fr/admin/moderation');

        $wrap = $crawler->filter('#moderation-table')->ancestors()->filter('.table-wrap');
        self::assertCount(1, $wrap);
        self::assertSame('0', $wrap->attr('tabindex'));
        self::assertSame('region', $wrap->attr('role'));
        $labelId = (string) $wrap->attr('aria-labelledby');
        self::assertNotSame('', $labelId);
        self::assertNotSame('', trim($crawler->filter('#'.$labelId)->text()), 'la region porte un nom accessible non vide');
        self::assertCount(1, $wrap->filter('th.data-table__action'), 'la colonne Action est reperee pour rester visible');
        self::assertCount(1, $wrap->filter('tbody tr a.btn'), 'un lien d\'action par ligne');
    }

    public function testTheQueueFiltersUseTheCompactLayout(): void
    {
        $this->loginAs($this->moderator);

        $crawler = $this->client->request('GET', '/fr/admin/moderation');

        self::assertCount(1, $crawler->filter('form#moderation-filter.filter-bar--compact'));
        self::assertCount(1, $crawler->filter('form#moderation-find.filter-bar--inline'));
    }

    public function testTheReviewSheetStartsWithAnchorLinksToChecksAndDecision(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);

        $page = $this->openReview($id);

        $jump = $page->filter('#moderation-review nav.review__jump');
        self::assertCount(1, $jump);
        $targets = $jump->filter('a[href^="#"]')->each(static fn (Crawler $a): string => substr((string) $a->attr('href'), 1));
        self::assertSame(['review-checks', 'review-actions'], $targets);
        foreach ($targets as $target) {
            self::assertCount(1, $page->filter('#'.$target), 'la cible '.$target.' existe');
        }
        self::assertNotSame('', trim($page->filter('#'.$jump->attr('aria-labelledby'))->text()), 'la navigation d\'ancrage est nommee');
        // Ordre du document : les liens precedent le contenu de la fiche.
        $html = (string) $this->client->getResponse()->getContent();
        self::assertLessThan(strpos($html, 'id="review-details"'), strpos($html, 'review__jump'));
    }

    public function testTheDashboardStatusTableIsAFocusableNamedRegionWithItsCountColumn(): void
    {
        $this->loginAs($this->moderator);

        $crawler = $this->client->request('GET', '/fr/admin/dashboard');

        $wrap = $crawler->filter('#kpi-by-status')->ancestors()->filter('.table-wrap');
        self::assertCount(1, $wrap);
        self::assertSame('0', $wrap->attr('tabindex'));
        self::assertSame('region', $wrap->attr('role'));
        self::assertNotSame('', trim($crawler->filter('#'.$wrap->attr('aria-labelledby'))->text('', false)));
        self::assertCount(1, $crawler->filter('#kpi-by-status.data-table--compact'), 'colonnes compactes : le nombre reste visible a 375 px');
        self::assertGreaterThan(0, $crawler->filter('#kpi-by-status td.data-table__num')->count());
    }
}
