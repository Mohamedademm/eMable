<?php

declare(strict_types=1);

namespace App\Tests\Integration\Moderation;

use App\Identity\Domain\OrganizationRole;
use App\Property\Application\ListingModerationService;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Moteur de moderation (Lot 3.B, L3-a / L3-b) : garde "pas sa propre annonce", motif, version, concurrence, file.
 */
final class ModerationServiceTest extends ModerationDatabaseTestCase
{
    public function testAModeratorCannotModerateHisOwnListing(): void
    {
        $own = $this->listingIn(ListingStatus::InModeration, $this->moderator);

        // Un moderateur membre de l'agence du bien est dans le meme cas (conflit d'interets).
        $this->newMembership($this->moderatorB, $this->agencyA, OrganizationRole::Agent);
        $this->em->flush();
        $agencyListing = $this->bring($this->createDraft($this->aManager, $this->createProperty($this->aManager, $this->agencyA)), ListingStatus::InModeration, $this->aManager);

        $attempts = [
            'publish' => fn (Listing $l) => $this->moderation()->publish($l, $this->moderator, $l->getVersion()),
            'reject' => fn (Listing $l) => $this->moderation()->reject($l, $this->moderator, 'Motif suffisamment long.', $l->getVersion()),
            'correction' => fn (Listing $l) => $this->moderation()->requestCorrection($l, $this->moderator, 'Motif suffisamment long.', $l->getVersion()),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $attempt($own);
                self::fail(\sprintf('A moderator must not %s his own listing.', $name));
            } catch (AccessDeniedException $e) {
                self::assertSame(ListingModerationService::OWN_LISTING, $e->getMessage(), $name);
            }
        }
        try {
            $this->moderation()->publish($agencyListing, $this->moderatorB, $agencyListing->getVersion());
            self::fail('A moderator who is a member of the agency must not moderate its listings.');
        } catch (AccessDeniedException $e) {
            self::assertSame(ListingModerationService::OWN_LISTING, $e->getMessage());
        }

        self::assertSame('in_moderation', $this->dbStatus($own));
        self::assertSame('in_moderation', $this->dbStatus($agencyListing));
        self::assertSame([], $this->notificationsOf($this->moderator));
        self::assertSame(0, $this->countAudit('property.listing.publish', $own));
    }

    public function testTakeOverOfOwnListingIsRefusedToo(): void
    {
        $own = $this->listingIn(ListingStatus::Submitted, $this->moderator);

        try {
            $this->moderation()->takeOver($own, $this->moderator, $own->getVersion());
            self::fail('A moderator must not take over his own listing.');
        } catch (AccessDeniedException $e) {
            self::assertSame(ListingModerationService::OWN_LISTING, $e->getMessage());
        }
        self::assertSame('submitted', $this->dbStatus($own));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function badReasons(): iterable
    {
        yield 'blank' => ['   ', 'property.listing.reason_required', 'blank'];
        yield 'too short' => ['Non.', 'property.moderation.reason_length', 'short'];
        yield 'too long' => [str_repeat('a', 2001), 'property.moderation.reason_length', 'long'];
        yield 'http link' => ['Voir http://exemple.test pour le detail', 'property.moderation.reason_links', 'link'];
        yield 'www link' => ['Voir www.exemple.test pour le detail', 'property.moderation.reason_links', 'www'];
        yield 'bare domain' => ['Contactez annonces-rapides.com pour plus', 'property.moderation.reason_links', 'domain'];
        yield 'bidi control' => ["Motif avec \u{202E}texte inverse", 'property.moderation.reason_links', 'bidi'];
    }

    #[DataProvider('badReasons')]
    public function testReasonIsRequiredToRejectAndToAskForCorrection(string $reason, string $code, string $label): void
    {
        $listing = $this->inModerationListing();
        $published = $this->listingIn(ListingStatus::Published, $this->bob);

        foreach ([
            fn () => $this->moderation()->reject($listing, $this->moderator, $reason, $listing->getVersion()),
            fn () => $this->moderation()->requestCorrection($listing, $this->moderator, $reason, $listing->getVersion()),
            fn () => $this->moderation()->suspend($published, $this->moderator, $reason, $published->getVersion()),
        ] as $i => $attempt) {
            try {
                $attempt();
                self::fail(\sprintf('The reason "%s" must be refused (attempt %d).', $label, $i));
            } catch (PropertyError $e) {
                self::assertSame($code, $e->getErrorCode(), $label);
            }
        }

        self::assertSame('in_moderation', $this->dbStatus($listing));
        self::assertSame('published', $this->dbStatus($published));
        self::assertSame([], $this->notificationsOf($this->alice));
        self::assertSame(0, $this->countAudit('property.listing.reject', $listing));
    }

    public function testAValidReasonIsKeptAndShownToTheOwner(): void
    {
        $listing = $this->inModerationListing();

        $this->moderation()->reject($listing, $this->moderator, "Photos non conformes.\nMerci de les remplacer.", $listing->getVersion());

        self::assertSame(ListingStatus::Rejected, $listing->getStatus());
        self::assertSame("Photos non conformes.\nMerci de les remplacer.", $listing->getModerationReason());
    }

    public function testPublishIsRefusedWhenTheListingIsIncompleteAndNothingIsWritten(): void
    {
        $listing = $this->inModerationListing();
        // La photo disparait apres la soumission (fichier retire, ligne supprimee) : la fiche de revue la signale « incomplete ».
        $this->connection->executeStatement('DELETE FROM listing_media WHERE listing_id = ?', [$listing->getId()->toRfc4122()]);

        try {
            $this->moderation()->publish($listing, $this->moderator, $listing->getVersion());
            self::fail('An incomplete listing (no photo) must not be published.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.incomplete', $e->getErrorCode());
            self::assertStringContainsString('media', (string) ($e->getParameters()['fields'] ?? ''));
        }

        self::assertSame('in_moderation', $this->dbStatus($listing));
        self::assertSame(0, $this->countAudit('property.listing.publish', $listing));
        self::assertSame(0, $this->countHistory($listing, 'publish'));
        self::assertSame([], $this->notificationsOf($this->alice));
        self::assertSame([], $this->queuedDecisionEmails());
        // Refus metier : l'EntityManager reste utilisable (le worker enchaine).
        self::assertTrue($this->em->isOpen());

        // Une decision de correction reste possible sur une annonce incomplete (c'est le but de la fiche).
        $this->moderation()->requestCorrection($listing, $this->moderator, 'Ajoutez au moins une photo.', $listing->getVersion());
        self::assertSame('needs_correction', $this->dbStatus($listing));
    }

    public function testStaleVersionDecisionIsRefused(): void
    {
        $listing = $this->submittedListing();
        $displayedVersion = $listing->getVersion();

        $this->moderation()->takeOver($listing, $this->moderator, $displayedVersion);
        self::assertGreaterThan($displayedVersion, $listing->getVersion());

        // Le second moderateur decide sur la version qu'il a AFFICHEE (perimee) : refuse, rien n'est ecrit.
        try {
            $this->moderation()->publish($listing, $this->moderatorB, $displayedVersion);
            self::fail('A decision on a stale version must be refused.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.concurrent_modification', $e->getErrorCode());
        }
        self::assertSame('in_moderation', $this->dbStatus($listing));
        self::assertSame(0, $this->countAudit('property.listing.publish', $listing));
        self::assertSame([], $this->notificationsOf($this->alice));

        // Avec la version courante, la meme decision passe.
        $this->moderation()->publish($listing, $this->moderatorB, $listing->getVersion());
        self::assertSame('published', $this->dbStatus($listing));
    }

    public function testConcurrentTakeoverLetsOnlyOneModeratorWin(): void
    {
        $listing = $this->submittedListing();
        $id = $listing->getId();

        // Second "processus" : autre gestionnaire d'entites, qui charge l'annonce AVANT la prise en charge du premier.
        $em2 = $this->secondEntityManager();
        $stale = $em2->find(Listing::class, $id);
        $moderatorB = $em2->find(\App\Identity\Domain\User::class, $this->moderatorB->getId());
        self::assertInstanceOf(Listing::class, $stale);
        self::assertInstanceOf(\App\Identity\Domain\User::class, $moderatorB);
        self::assertSame(ListingStatus::Submitted, $stale->getStatus());
        $moderationB = $this->moderationOn($em2);

        $this->moderation()->takeOver($listing, $this->moderator, $listing->getVersion());

        try {
            $moderationB->takeOver($stale, $moderatorB, $stale->getVersion());
            self::fail('The second moderator must lose the race.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.concurrent_modification', $e->getErrorCode());
        }

        self::assertSame(1, $this->countHistory($listing, 'start_moderation'), 'only one takeover is recorded');
        self::assertSame(
            $this->moderator->getId()->toRfc4122(),
            $this->connection->fetchOne("SELECT actor_id FROM listing_status_history WHERE listing_id = ? AND transition = 'start_moderation'", [$id->toRfc4122()]),
        );
        self::assertSame(1, $this->countAudit('property.listing.start_moderation', $listing));
    }

    public function testTakingOverAnAlreadyTakenListingIsRefusedWithTheConflictMessage(): void
    {
        $listing = $this->inModerationListing();

        try {
            $this->moderation()->takeOver($listing, $this->moderatorB, $listing->getVersion());
            self::fail('Already taken.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.concurrent_modification', $e->getErrorCode());
        }
    }

    public function testADecisionWithoutTheModeratePermissionIsRefused(): void
    {
        $listing = $this->inModerationListing($this->bob);

        foreach ([$this->alice, $this->aOwner, $this->aManager, $this->bManager] as $user) {
            foreach ([
                fn () => $this->moderation()->publish($listing, $user, $listing->getVersion()),
                fn () => $this->moderation()->reject($listing, $user, 'Motif suffisamment long.', $listing->getVersion()),
                fn () => $this->moderation()->takeOver($other = $this->submittedListing($this->alice), $user, $other->getVersion()),
            ] as $attempt) {
                try {
                    $attempt();
                    self::fail('Only moderators decide.');
                } catch (AccessDeniedException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        self::assertSame('in_moderation', $this->dbStatus($listing));
        self::assertSame([], $this->notificationsOf($this->bob));
    }

    public function testEveryDecisionWritesHistoryAndAuditForTheModerator(): void
    {
        $listing = $this->submittedListing();
        $this->moderation()->takeOver($listing, $this->moderator, $listing->getVersion());
        $this->moderation()->requestCorrection($listing, $this->moderator, 'Ajoutez la surface exacte.', $listing->getVersion());

        self::assertSame(1, $this->countHistory($listing, 'request_correction'));
        self::assertSame(1, $this->countAudit('property.listing.request_correction', $listing));
        self::assertSame($this->moderator->getId()->toRfc4122(), $this->connection->fetchOne("SELECT actor_id FROM audit_log WHERE action = 'property.listing.request_correction' AND subject_id = ?", [$listing->getId()->toRfc4122()]));
    }

    // --- File --------------------------------------------------------------------------

    public function testTheQueueNeverContainsDraftsOrListingsInOtherStates(): void
    {
        $submitted = $this->submittedListing($this->alice);
        $inModeration = $this->inModerationListing($this->bob);
        $draft = $this->createDraft($this->bob, $this->createProperty($this->bob));
        $published = $this->listingIn(ListingStatus::Published, $this->alice);
        $rejected = $this->listingIn(ListingStatus::Rejected, $this->bob);

        foreach ([[], ['status' => 'draft'], ['status' => 'published'], ['status' => "submitted' OR 1=1 --"]] as $filters) {
            $ids = $this->ids($this->moderation()->queuePage($this->moderator, $filters)['items']);
            self::assertContains($submitted->getId()->toRfc4122(), $ids);
            self::assertContains($inModeration->getId()->toRfc4122(), $ids);
            foreach ([$draft, $published, $rejected] as $other) {
                self::assertNotContains($other->getId()->toRfc4122(), $ids, json_encode($filters, \JSON_THROW_ON_ERROR));
            }
        }
    }

    public function testQueueFiltersByStatusTypeCityAndAge(): void
    {
        $oldVilla = $this->submittedListingOf($this->alice, 'villa', 'la-marsa');
        $newApartment = $this->submittedListingOf($this->bob, 'apartment', 'tunis-ville');
        $taken = $this->inModerationListing($this->bob);
        $this->setSubmittedAt($oldVilla, '-40 days');
        $this->setSubmittedAt($newApartment, '-3 days');
        $this->setSubmittedAt($taken, '-2 days');

        $queue = fn (array $filters): array => $this->ids($this->moderation()->queuePage($this->moderator, $filters)['items']);
        [$v, $a, $t] = [$oldVilla->getId()->toRfc4122(), $newApartment->getId()->toRfc4122(), $taken->getId()->toRfc4122()];

        self::assertSame([$v, $a, $t], array_values(array_intersect($queue([]), [$v, $a, $t])), 'oldest first');
        self::assertSame([$t, $a, $v], array_values(array_intersect($queue(['sort' => 'newest']), [$v, $a, $t])));
        self::assertContains($t, $queue(['status' => 'in_moderation']));
        self::assertNotContains($v, $queue(['status' => 'in_moderation']));
        self::assertContains($v, $queue(['status' => 'submitted']));
        self::assertNotContains($t, $queue(['status' => 'submitted']));
        self::assertSame([$v], array_values(array_intersect($queue(['type' => 'villa']), [$v, $a, $t])));
        self::assertSame([$a], array_values(array_intersect($queue(['city' => 'tunis-ville', 'type' => 'apartment', 'status' => 'submitted']), [$v, $a, $t])));
        // Anciennete relative a l'horloge du conteneur (dates calculees, jamais figees).
        $old = $queue(['older_than_days' => 30]);
        self::assertContains($v, $old);
        self::assertNotContains($a, $old);
        self::assertNotContains($t, $old);
        self::assertContains($a, $queue(['older_than_days' => 'not-a-number']), 'an invalid age filter is ignored');
    }

    public function testNewestFirstBreaksTiesByIdDescendingAndOldestFirstByIdAscending(): void
    {
        // Quatre annonces soumises a la MEME seconde : seul l'identifiant (UUID v7, chronologique) les departage.
        $ids = [];
        foreach (range(1, 4) as $unused) {
            $listing = $this->submittedListing($this->bob);
            $this->setSubmittedAt($listing, '-2 days');
            $ids[] = $listing->getId()->toRfc4122();
        }
        sort($ids);

        $queue = fn (string $sort): array => array_values(array_intersect($this->ids($this->moderation()->queuePage($this->moderator, ['sort' => $sort], 1, 100)['items']), $ids));

        self::assertSame($ids, $queue('oldest'));
        self::assertSame(array_reverse($ids), $queue('newest'), 'Plus recentes d\'abord : l\'egalite de date est departagee par id DESC.');
    }

    public function testQueueIsPaginatedInSqlAndNeverContainsTheModeratorsOwnListings(): void
    {
        $own = $this->listingIn(ListingStatus::Submitted, $this->moderator);
        $this->newMembership($this->moderator, $this->agencyA, OrganizationRole::Agent);
        $this->em->flush();
        $agency = $this->bring($this->createDraft($this->aManager, $this->createProperty($this->aManager, $this->agencyA)), ListingStatus::Submitted, $this->aManager);
        $others = [];
        for ($i = 0; $i < 3; ++$i) {
            $others[] = $this->submittedListing($this->bob);
        }

        $all = $this->moderation()->queuePage($this->moderator, [], 1, 100);
        self::assertNotContains($own->getId()->toRfc4122(), $this->ids($all['items']));
        self::assertNotContains($agency->getId()->toRfc4122(), $this->ids($all['items']));

        $first = $this->moderation()->queuePage($this->moderator, [], 1, 2);
        self::assertCount(2, $first['items']);
        self::assertSame($all['total'], $first['total']);
        self::assertSame((int) ceil($all['total'] / 2), $first['pages']);
        $last = $this->moderation()->queuePage($this->moderator, [], 999, 2);
        self::assertSame($first['pages'], $last['page'], 'a page beyond the end is clamped');
        self::assertNotSame($this->ids($first['items']), $this->ids($last['items']));
    }

    public function testOnlyAModeratorReadsTheFilteredQueue(): void
    {
        foreach ([$this->alice, $this->aOwner, $this->aManager, $this->bob] as $user) {
            try {
                $this->moderation()->queuePage($user);
                self::fail('The queue is reserved to moderators.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // --- Utilitaires --------------------------------------------------------------------

    private function submittedListingOf(\App\Identity\Domain\User $owner, string $type, string $city): Listing
    {
        $property = $this->createProperty($owner, null, $this->city($city), null, $this->type($type));

        return $this->listingIn(ListingStatus::Submitted, $owner, $property);
    }

    /**
     * @param list<Listing> $listings
     *
     * @return list<string>
     */
    private function ids(array $listings): array
    {
        return array_map(static fn (Listing $l): string => $l->getId()->toRfc4122(), $listings);
    }

    private function setSubmittedAt(Listing $listing, string $relative): void
    {
        $this->connection->executeStatement('UPDATE listing SET submitted_at = ? WHERE id = ?', [(new \DateTimeImmutable($relative))->format('Y-m-d H:i:s'), $listing->getId()->toRfc4122()]);
    }
}
