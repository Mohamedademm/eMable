<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin\Moderation;

/**
 * Une annonce marquee « incomplete » par la fiche (ex. sans photo) ne peut pas etre publiee : le bouton est desactive avec
 * sa raison visible, et le SERVICE refuse aussi un POST force (la fiche ne decide pas seule).
 */
final class ModerationPublishBlockedTest extends ModerationWebTestCase
{
    public function testTheIncompleteSheetDisablesPublishWithAVisibleReason(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->connection->executeStatement('DELETE FROM listing_media WHERE listing_id = :id', ['id' => $id]);
        $this->loginAs($this->moderator);

        $page = $this->openReview($id);

        self::assertSame('0', $page->filter('#check-complete')->attr('data-ok'));
        self::assertCount(1, $page->filter('#form-publish button[type="submit"][disabled]'), 'Publier est desactive');
        self::assertSame('publish-blocked', $page->filter('#form-publish button')->attr('aria-describedby'));
        self::assertCount(1, $page->filter('#form-publish #publish-blocked'), 'la raison est affichee a cote du bouton');
        // Les autres decisions restent possibles (corriger / rejeter est precisement la reponse a une fiche incomplete).
        self::assertCount(1, $page->filter('#form-request_correction button[type="submit"]:not([disabled])'));
        self::assertCount(1, $page->filter('#form-reject button[type="submit"]:not([disabled])'));
    }

    public function testTheCompleteSheetKeepsPublishEnabled(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);

        $page = $this->openReview($id);

        self::assertCount(1, $page->filter('#form-publish button[type="submit"]:not([disabled])'));
        self::assertCount(0, $page->filter('#publish-blocked'));
    }

    public function testAForcedPublishOfAnIncompleteListingIsRefusedAndChangesNothing(): void
    {
        $id = $this->listingOf(self::OWNER);
        $this->loginAs($this->moderator);
        $page = $this->openReview($id);
        $token = $this->formToken($page, 'publish');
        $version = $this->formVersion($page, 'publish');
        $this->connection->executeStatement('DELETE FROM listing_media WHERE listing_id = :id', ['id' => $id]);
        $history = $this->historyCount($id);

        $this->client->request('POST', $this->reviewUrl($id).'/publish', ['_token' => $token, 'version' => $version]);
        self::assertResponseRedirects($this->reviewUrl($id));
        $fresh = $this->client->followRedirect();

        self::assertSame('in_moderation', $this->statusOf($id));
        self::assertSame($history, $this->historyCount($id));
        self::assertCount(1, $fresh->filter('.alert--error'));
        // Message propre au moderateur (pas « avant de la soumettre », adresse au proprietaire).
        self::assertStringContainsString($this->trans('admin.moderation.review.publish_blocked'), $this->flashText($fresh));
        self::assertStringNotContainsString($this->trans('property.listing.incomplete'), $this->flashText($fresh));
    }
}
