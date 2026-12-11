<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Domain;

use App\Identity\Domain\User;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus as S;
use App\Property\Domain\ListingTransition as T;
use App\Property\Domain\Operation;
use App\Tests\Support\CatalogFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Cycle de vie du cahier §5.1. La matrice ci-dessous est ECRITE A LA MAIN, independamment de
 * ListingTransition : si l'enum change, ce test doit changer aussi (et le changement doit etre voulu).
 */
final class ListingLifecycleTest extends TestCase
{
    /**
     * @return list<array{S, T, S}> toutes les transitions autorisees : [depuis, transition, vers]
     */
    private static function allowed(): array
    {
        return [
            [S::Draft, T::Submit, S::Submitted],
            [S::Draft, T::Delete, S::Deleted],
            [S::Submitted, T::StartModeration, S::InModeration],
            [S::Submitted, T::Reject, S::Rejected],
            [S::InModeration, T::Publish, S::Published],
            [S::InModeration, T::RequestCorrection, S::NeedsCorrection],
            [S::InModeration, T::Reject, S::Rejected],
            [S::NeedsCorrection, T::Resubmit, S::Submitted],
            [S::Published, T::Suspend, S::Suspended],
            [S::Published, T::Reserve, S::Reserved],
            [S::Published, T::MarkSold, S::Sold],
            [S::Published, T::MarkRented, S::Rented],
            [S::Published, T::Expire, S::Expired],
            [S::Reserved, T::ReleaseReservation, S::Published],
            [S::Reserved, T::MarkSold, S::Sold],
            [S::Reserved, T::MarkRented, S::Rented],
            [S::Reserved, T::CancelReservation, S::Cancelled],
            [S::Suspended, T::Reactivate, S::Published],
            [S::Expired, T::Renew, S::Submitted],
            [S::NeedsCorrection, T::Archive, S::Archived],
            [S::Rejected, T::Archive, S::Archived],
            [S::Published, T::Archive, S::Archived],
            [S::Suspended, T::Archive, S::Archived],
            [S::Expired, T::Archive, S::Archived],
            [S::Sold, T::Archive, S::Archived],
            [S::Rented, T::Archive, S::Archived],
            [S::Cancelled, T::Archive, S::Archived],
            [S::Archived, T::Restore, S::Draft],
        ];
    }

    /**
     * @return iterable<string, array{S, T, S}>
     */
    public static function allowedTransitions(): iterable
    {
        foreach (self::allowed() as [$from, $transition, $to]) {
            yield $from->value.' --'.$transition->value.'--> '.$to->value => [$from, $transition, $to];
        }
    }

    /**
     * @return iterable<string, array{S, T}> TOUTES les paires (etat, transition) non autorisees
     */
    public static function forbiddenTransitions(): iterable
    {
        $allowed = [];
        foreach (self::allowed() as [$from, $transition]) {
            $allowed[$from->value.'|'.$transition->value] = true;
        }
        foreach (S::cases() as $status) {
            foreach (T::cases() as $transition) {
                if (!isset($allowed[$status->value.'|'.$transition->value])) {
                    yield $status->value.' x '.$transition->value => [$status, $transition];
                }
            }
        }
    }

    #[DataProvider('allowedTransitions')]
    public function testAllowedTransitionMovesToTheExpectedStatus(S $from, T $transition, S $to): void
    {
        // vente pour les transitions de vente, location pour celles de location
        $operation = T::MarkRented === $transition || S::Rented === $from ? Operation::Rent : Operation::Sale;
        $listing = $this->listingIn($from, $operation);

        $history = $listing->apply($transition, null, $transition->requiresReason() ? 'Motif' : null, CatalogFactory::now());

        self::assertSame($to, $listing->getStatus());
        self::assertSame($from, $history->getFromStatus());
        self::assertSame($to, $history->getToStatus());
        self::assertSame($transition, $history->getTransition());
    }

    #[DataProvider('forbiddenTransitions')]
    public function testForbiddenTransitionThrowsAndLeavesTheListingUntouched(S $from, T $transition): void
    {
        $listing = $this->listingIn($from, S::Rented === $from ? Operation::Rent : Operation::Sale);
        $historyBefore = \count($listing->getStatusHistory());

        try {
            $listing->apply($transition, null, 'Motif', CatalogFactory::now());
            self::fail('Transition '.$transition->value.' from '.$from->value.' must be refused.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.transition_forbidden', $e->getErrorCode());
        }

        self::assertSame($from, $listing->getStatus());
        self::assertCount($historyBefore, $listing->getStatusHistory());
    }

    public function testEveryStatusAndTransitionIsCoveredByTheMatrix(): void
    {
        $fromEnum = [];
        foreach (T::cases() as $transition) {
            foreach ($transition->sources() as $source) {
                $fromEnum[] = $source->value.'|'.$transition->value.'|'.$transition->target()->value;
            }
        }
        $fromTest = array_map(static fn (array $e): string => $e[0]->value.'|'.$e[1]->value.'|'.$e[2]->value, self::allowed());
        sort($fromEnum);
        sort($fromTest);

        self::assertSame($fromTest, $fromEnum, 'ListingTransition and the §5.1 matrix of this test disagree.');
    }

    public function testASoldListingCannotBeRepublishedNorSoldTwice(): void
    {
        $listing = $this->listingIn(S::Sold, Operation::Sale);

        foreach ([T::Publish, T::MarkSold, T::Reserve, T::Reactivate, T::Submit] as $transition) {
            try {
                $listing->apply($transition, null, 'Motif', CatalogFactory::now());
                self::fail($transition->value.' must be refused on a sold listing.');
            } catch (PropertyError $e) {
                self::assertSame('property.listing.transition_forbidden', $e->getErrorCode());
            }
        }
    }

    public function testASaleCanNeverBeMarkedRentedNorARentSold(): void
    {
        $sale = $this->listingIn(S::Published, Operation::Sale);
        $rent = $this->listingIn(S::Published, Operation::Rent);

        try {
            $sale->apply(T::MarkRented, null, null, CatalogFactory::now());
            self::fail('A sale cannot be marked rented.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.operation_mismatch', $e->getErrorCode());
        }
        try {
            $rent->apply(T::MarkSold, null, null, CatalogFactory::now());
            self::fail('A rental cannot be marked sold.');
        } catch (PropertyError $e) {
            self::assertSame('property.listing.operation_mismatch', $e->getErrorCode());
        }

        self::assertSame(S::Published, $sale->getStatus());
        self::assertSame(S::Published, $rent->getStatus());
        self::assertFalse($sale->canApply(T::MarkRented));
        self::assertTrue($rent->canApply(T::MarkRented));
        self::assertNotContains(T::MarkSold, $rent->availableTransitions());
    }

    #[DataProvider('reasonTransitions')]
    public function testDefavourableDecisionsNeedAReason(S $from, T $transition): void
    {
        $listing = $this->listingIn($from, Operation::Sale);

        foreach ([null, '', '   '] as $reason) {
            try {
                $listing->apply($transition, null, $reason, CatalogFactory::now());
                self::fail('A reason is required for '.$transition->value.'.');
            } catch (PropertyError $e) {
                self::assertSame('property.listing.reason_required', $e->getErrorCode());
            }
        }
        self::assertSame($from, $listing->getStatus());

        $listing->apply($transition, null, '  Photos floues  ', CatalogFactory::now());
        self::assertSame('Photos floues', $listing->getModerationReason());
    }

    /**
     * @return iterable<string, array{S, T}>
     */
    public static function reasonTransitions(): iterable
    {
        yield 'request correction' => [S::InModeration, T::RequestCorrection];
        yield 'reject' => [S::InModeration, T::Reject];
        yield 'suspend' => [S::Published, T::Suspend];
    }

    public function testPublishingSetsTheStartAndTheEndOfPublicationAndClearsTheReason(): void
    {
        $listing = $this->listingIn(S::InModeration, Operation::Sale);
        $now = CatalogFactory::now();

        $listing->apply(T::Publish, null, null, $now);

        self::assertEquals($now, $listing->getPublishedAt());
        self::assertEquals($now->modify('+'.Listing::DEFAULT_PUBLICATION_DAYS.' days'), $listing->getExpiresAt());
        self::assertNull($listing->getModerationReason());
    }

    public function testEveryTransitionIsRecordedWithActorReasonAndTime(): void
    {
        $author = new User('auteur@example.test', CatalogFactory::now());
        $listing = CatalogFactory::listing(CatalogFactory::property($author));
        $now = CatalogFactory::now();

        $listing->apply(T::Submit, $author, null, $now);
        $listing->apply(T::StartModeration, null, null, $now);
        $listing->apply(T::RequestCorrection, $author, 'Ajoutez une photo de la facade', $now);

        $history = $listing->getStatusHistory();
        self::assertCount(4, $history, 'creation + 3 transitions');
        self::assertNull($history[0]->getFromStatus());
        self::assertSame(S::Draft, $history[0]->getToStatus());
        self::assertSame($author, $history[1]->getActor());
        self::assertNull($history[2]->getActor(), 'a system transition has no actor');
        self::assertSame('Ajoutez une photo de la facade', $history[3]->getReason());
        self::assertSame('Ajoutez une photo de la facade', $listing->getModerationReason());
    }

    public function testAvailabilityRequiresPublishedStatusAndAnUnreachedEndDate(): void
    {
        $now = CatalogFactory::now();
        $listing = $this->listingIn(S::Published, Operation::Sale);

        self::assertTrue($listing->isAvailableAt($now));
        self::assertTrue($listing->isAvailableAt($now->modify('+89 days')));
        self::assertFalse($listing->isAvailableAt($now->modify('+91 days')), 'end of publication reached');

        foreach ([S::Draft, S::Submitted, S::Reserved, S::Sold, S::Expired, S::Suspended, S::Archived] as $status) {
            self::assertFalse($this->listingIn($status, Operation::Sale)->isAvailableAt($now), $status->value.' is not available');
        }
    }

    private function listingIn(S $status, Operation $operation): Listing
    {
        $owner = new User('proprietaire@example.test', CatalogFactory::now());
        $listing = CatalogFactory::listing(CatalogFactory::property($owner), $operation);

        // chemin nominal ; Sold/Rented/etc. dependent de l'operation
        return CatalogFactory::walkTo($listing, match (true) {
            S::Sold === $status && Operation::Rent === $operation => S::Rented,
            S::Rented === $status && Operation::Sale === $operation => S::Sold,
            default => $status,
        });
    }
}
