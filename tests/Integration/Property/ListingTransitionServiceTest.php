<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property;

use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\ListingTransition as T;
use App\Property\Domain\Operation;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Le service est le SEUL chemin des changements de statut : garde d'etat, garde d'acteur (Voter),
 * garde de soumission, puis historique + audit dans la meme transaction.
 */
final class ListingTransitionServiceTest extends PropertyDatabaseTestCase
{
    public function testFullLifeFromDraftToSoldWritesOneHistoryRowAndOneAuditRowPerTransition(): void
    {
        $listing = $this->createDraft($this->alice, $this->createProperty($this->alice));

        $steps = [
            [T::Submit, $this->alice, ListingStatus::Submitted],
            [T::StartModeration, null, ListingStatus::InModeration],
            [T::Publish, $this->moderator, ListingStatus::Published],
            [T::Reserve, $this->alice, ListingStatus::Reserved],
            [T::ReleaseReservation, $this->alice, ListingStatus::Published],
            [T::MarkSold, $this->alice, ListingStatus::Sold],
            [T::Archive, $this->alice, ListingStatus::Archived],
        ];

        foreach ($steps as $i => [$transition, $actor, $expected]) {
            $history = $this->transitions()->apply($listing, $transition, $actor);

            self::assertSame($expected, $listing->getStatus(), $transition->value);
            self::assertSame($expected, $history->getToStatus());
            self::assertSame(1, $this->countAudit($transition->auditAction(), $listing), 'audit row for '.$transition->value);
            self::assertSame($i + 2, $this->countRows('listing_status_history', 'listing_id', $listing->getId()->toRfc4122()), 'history rows after '.$transition->value);
        }

        $this->em->clear();
        $reloaded = $this->em->getRepository(Listing::class)->find($listing->getId());
        self::assertNotNull($reloaded);
        self::assertSame(ListingStatus::Archived, $reloaded->getStatus());
        self::assertCount(8, $reloaded->getStatusHistory(), 'creation + 7 transitions, persisted');
        self::assertSame([null, 'draft', 'submitted', 'in_moderation', 'published', 'reserved', 'published', 'sold'], array_map(
            static fn ($h): ?string => $h->getFromStatus()?->value,
            $reloaded->getStatusHistory(),
        ));
    }

    public function testTheAuditRowRecordsActorOrganizationFromToAndTheSystemFlag(): void
    {
        $property = $this->createProperty($this->aManager, $this->agencyA);
        $listing = $this->createDraft($this->aManager, $property);

        $this->transitions()->apply($listing, T::Submit, $this->aManager);
        $this->transitions()->apply($listing, T::StartModeration, null);

        $submit = $this->connection->fetchAssociative('SELECT * FROM audit_log WHERE action = ? AND subject_id = ?', ['property.listing.submit', $listing->getId()->toRfc4122()]);
        self::assertIsArray($submit);
        self::assertSame($this->aManager->getId()->toRfc4122(), $submit['actor_id']);
        self::assertSame($this->agencyA->getId()->toRfc4122(), $submit['organization_id']);
        $context = json_decode((string) $submit['context'], true, flags: \JSON_THROW_ON_ERROR);
        ksort($context);
        self::assertSame(['from' => 'draft', 'reason' => null, 'reference' => $listing->getReference(), 'system' => false, 'to' => 'submitted'], $context);

        $intake = $this->connection->fetchAssociative('SELECT * FROM audit_log WHERE action = ? AND subject_id = ?', ['property.listing.start_moderation', $listing->getId()->toRfc4122()]);
        self::assertIsArray($intake);
        self::assertNull($intake['actor_id']);
        self::assertTrue(json_decode((string) $intake['context'], true, flags: \JSON_THROW_ON_ERROR)['system']);
    }

    public function testAForbiddenTransitionLeavesNoTraceAnywhere(): void
    {
        $listing = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::Published, $this->alice);
        $history = $this->countRows('listing_status_history', 'listing_id', $listing->getId()->toRfc4122());
        $audit = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM audit_log WHERE subject_id = ?', [$listing->getId()->toRfc4122()]);

        foreach ([T::Submit, T::Publish, T::Delete, T::Resubmit, T::Restore, T::Renew] as $transition) {
            try {
                $this->transitions()->apply($listing, $transition, $this->alice);
                self::fail($transition->value.' must be refused from published.');
            } catch (PropertyError|AccessDeniedException $e) {
                // refuse soit par l'etat, soit (publish) par l'acteur : dans les deux cas, rien n'est ecrit
                self::assertNotSame('', $e->getMessage());
            }
        }

        self::assertSame(ListingStatus::Published, $listing->getStatus());
        self::assertSame($history, $this->countRows('listing_status_history', 'listing_id', $listing->getId()->toRfc4122()));
        self::assertSame($audit, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM audit_log WHERE subject_id = ?', [$listing->getId()->toRfc4122()]));
    }

    public function testTheStateGuardRaisesATestableDomainErrorForAnAuthorisedActor(): void
    {
        $listing = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::Sold, $this->alice);

        try {
            $this->transitions()->apply($listing, T::Reserve, $this->alice);
            self::fail('A sold listing cannot be reserved.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.transition_forbidden', $e->getErrorCode());
            self::assertSame(['from' => 'sold', 'transition' => 'reserve'], $e->getParameters());
        }
    }

    public function testActorsWithoutThePermissionAreRefused(): void
    {
        $individual = $this->createDraft($this->alice, $this->createProperty($this->alice));
        $agency = $this->createDraft($this->aManager, $this->createProperty($this->aManager, $this->agencyA));

        $refused = [
            'stranger submits alice listing' => [$individual, T::Submit, $this->bob],
            'agency manager B submits agency A listing' => [$agency, T::Submit, $this->bManager],
            'agency agent cannot submit (publish permission)' => [$agency, T::Submit, $this->aAgent],
            'agency assistant cannot submit' => [$agency, T::Submit, $this->aAssistant],
            'moderator cannot submit' => [$individual, T::Submit, $this->moderator],
            'alice cannot delete agency listing' => [$agency, T::Delete, $this->alice],
            'moderator cannot delete a draft' => [$individual, T::Delete, $this->moderator],
        ];
        foreach ($refused as $label => [$listing, $transition, $actor]) {
            try {
                $this->transitions()->apply($listing, $transition, $actor);
                self::fail($label.' should be refused');
            } catch (AccessDeniedException) {
                self::assertSame(ListingStatus::Draft, $listing->getStatus(), $label);
            }
        }
    }

    public function testAuthorisedActorsPass(): void
    {
        $individual = $this->createDraft($this->alice, $this->createProperty($this->alice));
        $agency = $this->createDraft($this->aAgent, $this->createProperty($this->aAgent, $this->agencyA));

        $this->transitions()->apply($individual, T::Submit, $this->alice);
        $this->transitions()->apply($agency, T::Submit, $this->aManager);
        self::assertSame(ListingStatus::Submitted, $individual->getStatus());
        self::assertSame(ListingStatus::Submitted, $agency->getStatus());
    }

    public function testOwnersAndAgenciesCannotModerateThemselves(): void
    {
        $listing = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::InModeration, $this->alice);

        foreach ([T::Publish, T::Reject, T::RequestCorrection] as $transition) {
            foreach ([$this->alice, $this->bob, $this->aOwner] as $actor) {
                $this->expectDenied(fn () => $this->transitions()->apply($listing, $transition, $actor, 'Motif'));
            }
        }
        self::assertSame(ListingStatus::InModeration, $listing->getStatus());
    }

    public function testAutomaticTransitionsAreTheOnlyOnesWithoutAnActor(): void
    {
        $listing = $this->createDraft($this->alice, $this->createProperty($this->alice));

        foreach (T::cases() as $transition) {
            if ($transition->isSystemAllowed()) {
                continue;
            }
            try {
                $this->transitions()->apply($listing, $transition, null, 'Motif');
                self::fail($transition->value.' needs an actor.');
            } catch (PropertyError $e) {
                self::assertSame('property.listing.actor_required', $e->getErrorCode(), $transition->value);
            }
        }
        self::assertSame(ListingStatus::Draft, $listing->getStatus());
    }

    public function testSubmittingAnIncompleteListingIsRefusedWithTheMissingFields(): void
    {
        $property = $this->properties()->create($this->alice, null, $this->type(), $this->city());
        $listing = $this->listings()->createDraft($this->alice, $property, Operation::Sale, 'Court', 'Trop court', \App\Property\Domain\Price::onRequest());

        try {
            $this->transitions()->apply($listing, T::Submit, $this->alice);
            self::fail('Incomplete listing must not be submitted.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.incomplete', $e->getErrorCode());
            $fields = explode(',', (string) $e->getParameters()['fields']);
            sort($fields);
            self::assertSame(['area', 'contact', 'description', 'media', 'rooms', 'title'], $fields);
        }
        self::assertSame(ListingStatus::Draft, $listing->getStatus());
    }

    public function testSubmittingWithoutAnyPhotoIsRefusedEvenWhenEverythingElseIsComplete(): void
    {
        $listing = $this->createDraft($this->alice, $this->createProperty($this->alice), withPhoto: false);

        try {
            $this->transitions()->apply($listing, T::Submit, $this->alice);
            self::fail('A listing without photo must not be submitted.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.incomplete', $e->getErrorCode());
            self::assertSame('media', $e->getParameters()['fields']);
        }
        self::assertSame(ListingStatus::Draft, $listing->getStatus());
    }

    public function testAnExactDuplicateOfTheSameOwnerIsBlockedButAnotherOwnerIsNot(): void
    {
        $first = $this->createDraft($this->alice, $this->createProperty($this->alice));
        $second = $this->createDraft($this->alice, $this->createProperty($this->alice));
        $strangers = $this->createDraft($this->bob, $this->createProperty($this->bob));

        $this->transitions()->apply($first, T::Submit, $this->alice);

        try {
            $this->transitions()->apply($second, T::Submit, $this->alice);
            self::fail('The exact duplicate must be blocked.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.duplicate', $e->getErrorCode());
        }
        self::assertSame(ListingStatus::Draft, $second->getStatus());

        $this->transitions()->apply($strangers, T::Submit, $this->bob);
        self::assertSame(ListingStatus::Submitted, $strangers->getStatus(), 'same attributes, other owner: not a duplicate');
    }

    public function testADuplicateIsNoLongerBlockingOnceTheFirstListingIsRetired(): void
    {
        $first = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::Published, $this->alice);
        $second = $this->createDraft($this->alice, $this->createProperty($this->alice));

        $this->transitions()->apply($first, T::Archive, $this->alice);
        $this->transitions()->apply($second, T::Submit, $this->alice);

        self::assertSame(ListingStatus::Submitted, $second->getStatus());
    }

    public function testRestoringOrRenewingIsRefusedWhileAnotherListingHoldsTheSlot(): void
    {
        $property = $this->createProperty($this->alice);
        $old = $this->bring($this->createDraft($this->alice, $property), ListingStatus::Archived, $this->alice);
        $this->createDraft($this->alice, $property); // nouvelle vente active

        try {
            $this->transitions()->apply($old, T::Restore, $this->alice);
            self::fail('Restore must be refused: the slot is taken.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.active_exists', $e->getErrorCode());
        }
        self::assertSame(ListingStatus::Archived, $old->getStatus());

        $other = $this->createProperty($this->alice, null, $this->city('sfax-ville'));
        $expired = $this->bring($this->createDraft($this->alice, $other), ListingStatus::Expired, $this->alice);
        $this->createDraft($this->alice, $other);
        try {
            $this->transitions()->apply($expired, T::Renew, $this->alice);
            self::fail('Renew must be refused: the slot is taken.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.active_exists', $e->getErrorCode());
        }
    }

    public function testACreationRaceOnTheSlotIsAlsoRefusedCleanly(): void
    {
        $property = $this->createProperty($this->alice);
        $this->createDraft($this->alice, $property);

        try {
            $this->createDraft($this->alice, $property);
            self::fail('Only one active sale listing per property.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.active_exists', $e->getErrorCode());
        }
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM listing WHERE property_id = ?', [$property->getId()->toRfc4122()]));
    }

    public function testTwoConcurrentTransitionsCannotBothWin(): void
    {
        $listing = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::InModeration, $this->alice);
        $id = $listing->getId()->toRfc4122();
        $history = $this->countRows('listing_status_history', 'listing_id', $id);
        $audit = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM audit_log WHERE subject_id = ?', [$id]);

        // un autre processus (autre moderateur) a deja modifie l'annonce : sa version a change en base
        $this->connection->executeStatement("UPDATE listing SET status = 'rejected', version = version + 1 WHERE id = ?", [$id]);

        try {
            $this->transitions()->apply($listing, T::Publish, $this->moderator);
            self::fail('The stale transition must lose.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.concurrent_modification', $e->getErrorCode());
        }

        self::assertSame('rejected', $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$id]), 'the first writer wins');
        self::assertSame($history, $this->countRows('listing_status_history', 'listing_id', $id), 'no history row for the lost transition');
        self::assertSame($audit, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM audit_log WHERE subject_id = ?', [$id]), 'no audit row for the lost transition');
    }

    public function testExpiryTaskExpiresOnlyPublishedListingsWhoseEndHasPassed(): void
    {
        $due = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::Published, $this->alice);
        $running = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob)), ListingStatus::Published, $this->bob);
        $reservedDue = $this->bring($this->createDraft($this->aManager, $this->createProperty($this->aManager, $this->agencyA)), ListingStatus::Reserved, $this->aManager);
        $this->connection->executeStatement("UPDATE listing SET published_at = now() - interval '100 days', expires_at = now() - interval '10 days' WHERE id IN (?, ?)", [$due->getId()->toRfc4122(), $reservedDue->getId()->toRfc4122()]);
        $this->em->clear();

        $result = $this->transitions()->expireDue();

        self::assertSame(1, $result->expired);
        self::assertSame(0, $result->skipped);
        self::assertFalse($result->interrupted);
        self::assertSame('expired', $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$due->getId()->toRfc4122()]));
        self::assertSame('published', $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$running->getId()->toRfc4122()]));
        self::assertSame('reserved', $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$reservedDue->getId()->toRfc4122()]), 'a reservation is never expired behind its back');
        self::assertSame(1, $this->countAudit('property.listing.expire', $due));
        self::assertNull($this->connection->fetchOne('SELECT actor_id FROM listing_status_history WHERE listing_id = ? AND transition = ?', [$due->getId()->toRfc4122(), 'expire']));
    }

    public function testExpiryRunSkipsAListingThatTurnsOutNotToBeExpirableAndKeepsGoing(): void
    {
        $first = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::Archived, $this->alice);
        $second = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob)), ListingStatus::Published, $this->bob);
        $firstId = $first->getId()->toRfc4122();
        $secondId = $second->getId()->toRfc4122();
        $this->em->clear();
        // Charge (donc "archivee" en memoire) AVANT qu'un autre processus la republie en base : la requete d'expiration la retrouve, l'etat du domaine la refuse.
        $this->em->find(Listing::class, $firstId);
        $this->connection->executeStatement("UPDATE listing SET status = 'published', published_at = now() - interval '100 days', expires_at = now() - interval '20 days' WHERE id = ?", [$firstId]);
        $this->connection->executeStatement("UPDATE listing SET published_at = now() - interval '100 days', expires_at = now() - interval '10 days' WHERE id = ?", [$secondId]);

        $result = $this->transitions()->expireDue();

        self::assertSame(1, $result->skipped, 'the first listing is skipped');
        self::assertSame(1, $result->expired, 'the loop keeps going after the skipped one');
        self::assertFalse($result->interrupted);
        self::assertSame('expired', $this->connection->fetchOne('SELECT status FROM listing WHERE id = ?', [$secondId]));
    }

    public function testExpiryRunStopsCleanlyWhenALostRaceClosesTheEntityManager(): void
    {
        $loser = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::Published, $this->alice);
        $other = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob)), ListingStatus::Published, $this->bob);
        $loserId = $loser->getId()->toRfc4122();
        $otherId = $other->getId()->toRfc4122();
        $this->em->clear();
        $this->em->find(Listing::class, $loserId);
        $this->connection->executeStatement("UPDATE listing SET published_at = now() - interval '100 days', expires_at = now() - interval '20 days', version = version + 1 WHERE id = ?", [$loserId]);
        $this->connection->executeStatement("UPDATE listing SET published_at = now() - interval '100 days', expires_at = now() - interval '10 days' WHERE id = ?", [$otherId]);

        // Un autre processus a modifie l'annonce chargee : le flush echoue (version perimee) et Doctrine ferme l'EntityManager.
        $result = $this->transitions()->expireDue();

        self::assertTrue($result->interrupted, 'the run reports that it stopped early instead of crashing');
        self::assertSame(1, $result->skipped);
        self::assertSame(0, $result->expired);
        self::assertFalse($this->em->isOpen());
    }

    public function testResubmittingAfterACorrectionRequestKeepsTheReasonUntilPublication(): void
    {
        $listing = $this->bring($this->createDraft($this->alice, $this->createProperty($this->alice)), ListingStatus::NeedsCorrection, $this->alice);
        self::assertSame('Motif de test', $listing->getModerationReason());

        $this->listings()->editContent($this->alice, $listing, 'Appartement corrige et complete a Tunis', 'Description corrigee : ajout de la surface exacte et de l\'etage, proche des transports.');
        $this->transitions()->apply($listing, T::Resubmit, $this->alice);
        $this->transitions()->apply($listing, T::StartModeration, null);
        self::assertSame('Motif de test', $listing->getModerationReason());

        $this->transitions()->apply($listing, T::Publish, $this->moderator);
        self::assertNull($listing->getModerationReason());
        self::assertSame(ListingStatus::Published, $listing->getStatus());
    }

    private function expectDenied(callable $call): void
    {
        try {
            $call();
            self::fail('AccessDeniedException expected.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
    }
}
