<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Moderation;

use App\Tests\Functional\Admin\Support\TestLabels;

/**
 * Fiche de revue : surface avec son unite, dates localisees, et contenus saisis par les utilisateurs (titre, description,
 * motif, auteur) en dir="auto" pour qu'un texte arabe dans une page latine (ou l'inverse) garde son sens de lecture.
 */
final class ReviewSheetReadabilityTest extends ModerationWebTestCase
{
    use TestLabels;

    public function testAreaHasItsUnitAndDatesAreLocalised(): void
    {
        $this->addTestLabels(['admin.unit.area' => 'AREA {area, number}']);
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);

        $page = $this->openReview($id);

        self::assertSame('AREA 90', trim($page->filter('#review-details dd')->reduce(static fn ($n): bool => str_starts_with(trim($n->text()), 'AREA'))->first()->text()));
        $submitted = $page->filter('#review-details time')->first();
        self::assertDoesNotMatchRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', trim($submitted->text()));
        self::assertNotNull($submitted->attr('datetime'));
        $history = $page->filter('#history-table time')->first();
        self::assertDoesNotMatchRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', trim($history->text()));
    }

    public function testUserTextIsRenderedWithDirAuto(): void
    {
        $id = $this->listingOf(self::OWNER, ['title' => 'شقة جميلة في تونس العاصمة', 'description' => 'وصف الشقة بالعربية، قريبة من وسائل النقل والمتاجر الكبرى في المدينة.']);
        $this->loginAs($this->moderator);
        $page = $this->openReview($id);
        $token = $this->formToken($page, 'reject');
        $this->client->request('POST', $this->reviewUrl($id).'/reject', ['_token' => $token, 'version' => $this->formVersion($page, 'reject'), 'reason' => 'الصور غير مطابقة، يرجى استبدالها.']);
        $page = $this->openReview($id);

        self::assertSame('auto', $page->filter('#moderation-review-title')->attr('dir'));
        self::assertSame('auto', $page->filter('#review-description .prose')->attr('dir'));
        self::assertSame('auto', $page->filter('[data-moderation-reason]')->attr('dir'));
        self::assertSame('auto', $page->filter('#history-table td[dir]')->last()->attr('dir'), 'motif dans l\'historique');
        self::assertStringContainsString('الصور غير مطابقة', $page->filter('[data-moderation-reason]')->text());
    }

    public function testTheQueueTitleIsDirAuto(): void
    {
        $this->listingOf(self::OWNER, ['title' => 'شقة جميلة في تونس العاصمة']);
        $this->loginAs($this->moderator);

        $crawler = $this->client->request('GET', '/fr/admin/moderation');

        self::assertSame('auto', $crawler->filter('td[data-label]')->reduce(static fn ($n): bool => str_contains($n->text(), 'شقة'))->first()->attr('dir'));
    }
}
