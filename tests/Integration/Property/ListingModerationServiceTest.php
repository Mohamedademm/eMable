<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property;

use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\Property;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Parcours de moderation du cahier §5.4, sans ecran : le service est ce que le Lot 3 branchera.
 */
final class ListingModerationServiceTest extends PropertyDatabaseTestCase
{
    public function testOnlyAModeratorReadsTheQueue(): void
    {
        foreach ([$this->alice, $this->aOwner, $this->aManager, $this->bob] as $user) {
            try {
                $this->moderation()->queue($user);
                self::fail('The queue is reserved to moderators.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }

        $admin = $this->newUser('admin');
        $admin->grantPlatformRole('ROLE_ADMIN');
        $this->em->flush();
        $submitted = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob)), ListingStatus::Submitted, $this->bob);
        foreach ([$admin, $this->moderator] as $staff) {
            $ids = array_map(static fn ($l): string => $l->getId()->toRfc4122(), $this->moderation()->queue($staff));
            self::assertContains($submitted->getId()->toRfc4122(), $ids, 'admin inherits the moderator role');
        }
    }

    public function testTheQueueNeverContainsTheModeratorsOwnListings(): void
    {
        $property = $this->createProperty($this->moderator);
        $own = $this->bring($this->createDraft($this->moderator, $property), ListingStatus::Submitted, $this->moderator);
        $others = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob)), ListingStatus::Submitted, $this->bob);

        $queue = array_map(static fn ($l): string => $l->getId()->toRfc4122(), $this->moderation()->queue($this->moderator));

        self::assertNotContains($own->getId()->toRfc4122(), $queue);
        self::assertContains($others->getId()->toRfc4122(), $queue);
    }

    public function testAModeratorCannotPublishHisOwnListing(): void
    {
        $own = $this->bring($this->createDraft($this->moderator, $this->createProperty($this->moderator)), ListingStatus::InModeration, $this->moderator);

        $this->expectException(AccessDeniedException::class);
        try {
            $this->moderation()->publish($own, $this->moderator, $own->getVersion());
        } finally {
            self::assertSame(ListingStatus::InModeration, $own->getStatus());
        }
    }

    public function testPublishSetsThePublicationWindowAndNotifiesNothingYetButAudits(): void
    {
        $listing = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::Submitted, $this->alice);
        self::assertNull($listing->getPublishedAt());

        $this->moderation()->intake($listing);
        self::assertSame(ListingStatus::InModeration, $listing->getStatus());
        $this->moderation()->publish($listing, $this->moderator, $listing->getVersion());

        self::assertSame(ListingStatus::Published, $listing->getStatus());
        self::assertNotNull($listing->getPublishedAt());
        self::assertEquals($listing->getPublishedAt()->modify('+90 days'), $listing->getExpiresAt());
        self::assertSame(1, $this->countAudit('property.listing.publish', $listing));
        self::assertSame($this->moderator->getId()->toRfc4122(), $this->connection->fetchOne("SELECT actor_id FROM audit_log WHERE action = 'property.listing.publish' AND subject_id = ?", [$listing->getId()->toRfc4122()]));
    }

    public function testCorrectionLoopKeepsTheReasonForTheAuthor(): void
    {
        $listing = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::InModeration, $this->alice);

        $this->moderation()->requestCorrection($listing, $this->moderator, 'Precisez le prix et ajoutez des photos.', $listing->getVersion());
        self::assertSame(ListingStatus::NeedsCorrection, $listing->getStatus());
        self::assertSame('Precisez le prix et ajoutez des photos.', $listing->getModerationReason());

        $history = $listing->getStatusHistory();
        self::assertSame('Precisez le prix et ajoutez des photos.', array_slice($history, -1)[0]->getReason());
        self::assertSame(1, $this->countAudit('property.listing.request_correction', $listing));
    }

    public function testRejectionAndSuspensionNeedAReasonAndTheListingKeepsItsStatusOtherwise(): void
    {
        $inModeration = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::InModeration, $this->alice);
        $published = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob)), ListingStatus::Published, $this->bob);

        foreach ([[fn () => $this->moderation()->reject($inModeration, $this->moderator, '  ', $inModeration->getVersion()), $inModeration, ListingStatus::InModeration], [fn () => $this->moderation()->suspend($published, $this->moderator, '', $published->getVersion()), $published, ListingStatus::Published]] as [$call, $listing, $status]) {
            try {
                $call();
                self::fail('A reason is required.');
            } catch (PropertyError $e) {
                self::assertSame('property.listing.reason_required', $e->getErrorCode());
                self::assertSame($status, $listing->getStatus());
            }
        }

        $this->moderation()->reject($inModeration, $this->moderator, 'Annonce frauduleuse.', $inModeration->getVersion());
        $this->moderation()->suspend($published, $this->moderator, 'Signalement en cours.', $published->getVersion());
        self::assertSame(ListingStatus::Rejected, $inModeration->getStatus());
        self::assertSame(ListingStatus::Suspended, $published->getStatus());

        $this->moderation()->reactivate($published, $this->moderator, $published->getVersion());
        self::assertSame(ListingStatus::Published, $published->getStatus());
        self::assertNull($published->getModerationReason());
    }

    public function testNobodyOutsideModerationReactivatesASuspendedListing(): void
    {
        $listing = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::Suspended, $this->alice);

        foreach ([$this->alice, $this->bob, $this->aOwner] as $user) {
            try {
                $this->moderation()->reactivate($listing, $user, $listing->getVersion());
                self::fail('Only moderation reactivates.');
            } catch (AccessDeniedException) {
                self::assertSame(ListingStatus::Suspended, $listing->getStatus());
            }
        }
    }

    public function testIntakeCannotBeUsedOnAnythingButASubmittedListing(): void
    {
        $draft = $this->createDraft($this->alice, $this->createProperty($this->alice));
        $published = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob)), ListingStatus::Published, $this->bob);

        foreach ([$draft, $published] as $listing) {
            try {
                $this->moderation()->intake($listing);
                self::fail('Intake only applies to submitted listings.');
            } catch (PropertyError $e) {
                self::assertSame('property.listing.transition_forbidden', $e->getErrorCode());
            }
        }
        self::assertInstanceOf(Property::class, $draft->getProperty());
    }
}
