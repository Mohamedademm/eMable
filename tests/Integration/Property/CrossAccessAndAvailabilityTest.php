<?php

declare(strict_types=1);

namespace App\Tests\Integration\Property;

use App\Identity\Domain\Permission;
use App\Property\Application\ActorAccess;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\ListingTransition;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\Property;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;
use App\Property\Infrastructure\Doctrine\Repository\PropertyRepository;
use App\Shared\Domain\Money\Money;
use App\Shared\Infrastructure\Doctrine\OrganizationFilterControl;

/**
 * Acces croises sur donnees reelles : particulier A / particulier B / agence A / agence B / moderateur,
 * y compris avec le filtre d'organisation du Lot 1 actif ; et requete des annonces "disponibles".
 */
final class CrossAccessAndAvailabilityTest extends PropertyDatabaseTestCase
{
    private Listing $alicePublished;
    private Listing $aliceDraft;
    private Listing $bobDraft;
    private Listing $agencyAPublished;
    private Listing $agencyADraft;
    private Listing $agencyBPublished;
    private Property $aliceProperty;
    private Property $agencyAProperty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->aliceProperty = $this->createProperty($this->alice);
        $this->alicePublished = $this->bring($this->createDraft($this->alice, $this->aliceProperty, Operation::Sale, $this->price(1)), ListingStatus::Published, $this->alice);
        $this->aliceDraft = $this->createDraft($this->alice, $this->createProperty($this->alice, null, $this->city('sfax-ville')), Operation::Sale, $this->price(2));
        $this->bobDraft = $this->createDraft($this->bob, $this->createProperty($this->bob), Operation::Sale, $this->price(3));

        $this->agencyAProperty = $this->createProperty($this->aAgent, $this->agencyA);
        $this->agencyAPublished = $this->bring($this->createDraft($this->aAgent, $this->agencyAProperty, Operation::Sale, $this->price(4)), ListingStatus::Published, $this->aManager);
        $this->agencyADraft = $this->createDraft($this->aAgent, $this->createProperty($this->aAgent, $this->agencyA, $this->city('sfax-ville')), Operation::Sale, $this->price(5));
        $this->agencyBPublished = $this->bring($this->createDraft($this->bManager, $this->createProperty($this->bManager, $this->agencyB), Operation::Sale, $this->price(6)), ListingStatus::Published, $this->bManager);
    }

    public function testAnIndividualSeesOnlyHisOwnListings(): void
    {
        self::assertEqualsCanonicalizing($this->ids($this->alicePublished, $this->aliceDraft), $this->idsOf($this->repo()->findOfIndividual($this->alice)));
        self::assertSame($this->ids($this->bobDraft), $this->idsOf($this->repo()->findOfIndividual($this->bob)));
        self::assertSame([], $this->repo()->findOfIndividual($this->moderator));
        self::assertSame([], $this->repo()->findOfIndividual($this->aManager), 'agency properties are not an individual portfolio');
        self::assertSame([], $this->repo()->findOfIndividual($this->aAgent), 'even the nominal owner of an agency property sees none through the individual portfolio');
    }

    public function testAnAgencyMemberSeesOnlyHisAgencyListings(): void
    {
        $expectedA = $this->ids($this->agencyAPublished, $this->agencyADraft);

        foreach ([$this->aOwner, $this->aManager, $this->aAgent, $this->aAssistant] as $member) {
            self::assertEqualsCanonicalizing($expectedA, $this->idsOf($this->repo()->findOfOrganization($this->agencyA, $member)), 'member of A');
        }
        self::assertSame($this->ids($this->agencyBPublished), $this->idsOf($this->repo()->findOfOrganization($this->agencyB, $this->bManager)));

        foreach ([$this->bManager, $this->alice, $this->bob, $this->moderator] as $outsider) {
            self::assertSame([], $this->repo()->findOfOrganization($this->agencyA, $outsider), 'not a member of A');
        }
        self::assertSame([], $this->repo()->findOfOrganization($this->agencyB, $this->aManager), 'manager of A does not see B');
    }

    public function testThePortfoliosOfPropertiesFollowTheSameRules(): void
    {
        $props = self::getContainer()->get(PropertyRepository::class);
        $idsOfProps = static fn (array $properties): array => array_map(static fn (Property $p): string => $p->getId()->toRfc4122(), $properties);

        self::assertCount(2, $props->findOfIndividual($this->alice));
        self::assertContains($this->aliceProperty->getId()->toRfc4122(), $idsOfProps($props->findOfIndividual($this->alice)));
        self::assertNotContains($this->aliceProperty->getId()->toRfc4122(), $idsOfProps($props->findOfIndividual($this->bob)));
        self::assertCount(1, $props->findOfIndividual($this->bob));
        self::assertCount(2, $props->findOfOrganization($this->agencyA, $this->aAssistant));
        self::assertSame([], $props->findOfOrganization($this->agencyA, $this->bManager));
        self::assertSame([], $props->findOfOrganization($this->agencyA, $this->alice));
        self::assertSame([], $props->findOfIndividual($this->aManager));
    }

    public function testTheOrganizationFilterOfLot1NeverHidesAnIndividualsOwnListings(): void
    {
        $control = self::getContainer()->get(OrganizationFilterControl::class);
        $expected = $this->ids($this->alicePublished, $this->aliceDraft);

        foreach (['closed' => fn () => $control->closeAll(), 'agency A' => fn () => $control->restrictTo($this->agencyA->getId()), 'agency B' => fn () => $control->restrictTo($this->agencyB->getId())] as $label => $enable) {
            $enable();
            self::assertTrue($control->isEnabled(), $label);

            self::assertEqualsCanonicalizing($expected, $this->idsOf($this->repo()->findOfIndividual($this->alice)), 'individual portfolio, filter '.$label);
            self::assertNotNull($this->em->getRepository(Property::class)->find($this->aliceProperty->getId()), 'her property stays readable, filter '.$label);
            self::assertEqualsCanonicalizing($this->ids($this->agencyAPublished, $this->agencyADraft), $this->idsOf($this->repo()->findOfOrganization($this->agencyA, $this->aManager)), 'agency portfolio is explicit, filter '.$label);

            $control->disable();
        }
    }

    public function testNoUserEverReadsAnotherIndividualsOrAnotherAgencysListingThroughTheVoters(): void
    {
        $access = self::getContainer()->get(ActorAccess::class);
        $private = [$this->aliceDraft, $this->bobDraft, $this->agencyADraft];
        $owners = [
            $this->aliceDraft->getId()->toRfc4122() => [$this->alice],
            $this->bobDraft->getId()->toRfc4122() => [$this->bob],
            $this->agencyADraft->getId()->toRfc4122() => [$this->aOwner, $this->aManager, $this->aAgent, $this->aAssistant],
        ];
        $everyone = [$this->alice, $this->bob, $this->moderator, $this->aOwner, $this->aManager, $this->aAgent, $this->aAssistant, $this->bManager];

        foreach ($private as $draft) {
            foreach ($everyone as $user) {
                $allowed = \in_array($user, $owners[$draft->getId()->toRfc4122()], true);
                self::assertSame($allowed, $access->isGranted($user, Permission::ListingView->value, $draft), $user->getEmail().' views draft '.$draft->getReference());
                self::assertSame($allowed && !\in_array($user, [$this->aAssistant], true), $access->isGranted($user, Permission::ListingUpdate->value, $draft), $user->getEmail().' updates draft '.$draft->getReference());
            }
        }
    }

    public function testAnAgencyManagerOfATouchesNoListingOfB(): void
    {
        $access = self::getContainer()->get(ActorAccess::class);

        foreach ([Permission::ListingUpdate, Permission::ListingPublish, Permission::ListingDelete, Permission::ListingModerate] as $permission) {
            self::assertFalse($access->isGranted($this->aManager, $permission->value, $this->agencyBPublished), $permission->value);
            self::assertFalse($access->isGranted($this->aOwner, $permission->value, $this->agencyBPublished), 'owner of A: '.$permission->value);
        }
        // et il ne peut pas faire passer une annonce de B par une transition
        foreach ([ListingTransition::Reserve, ListingTransition::Archive] as $transition) {
            try {
                $this->transitions()->apply($this->agencyBPublished, $transition, $this->aManager);
                self::fail('Cross-agency transition must be refused.');
            } catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException) {
                self::assertSame(ListingStatus::Published, $this->agencyBPublished->getStatus());
            }
        }
    }

    public function testAFormerAgencyMemberLosesEveryAccessImmediately(): void
    {
        $access = self::getContainer()->get(ActorAccess::class);
        self::assertTrue($access->isGranted($this->aAgent, Permission::ListingUpdate->value, $this->agencyADraft));

        $this->connection->executeStatement('DELETE FROM membership WHERE user_id = ? AND organization_id = ?', [$this->aAgent->getId()->toRfc4122(), $this->agencyA->getId()->toRfc4122()]);

        self::assertFalse($access->isGranted($this->aAgent, Permission::ListingView->value, $this->agencyADraft));
        self::assertFalse($access->isGranted($this->aAgent, Permission::ListingUpdate->value, $this->agencyAProperty));
        self::assertSame([], $this->repo()->findOfOrganization($this->agencyA, $this->aAgent));
        self::assertTrue($this->agencyAProperty->isOwnedBy($this->aAgent), 'still the nominal owner, with no right at all');
    }

    public function testOnlyPublishedAndNotYetEndedListingsAreAvailable(): void
    {
        $now = new \DateTimeImmutable();
        $byStatus = [];
        $i = 100;
        foreach ([ListingStatus::Draft, ListingStatus::Submitted, ListingStatus::InModeration, ListingStatus::NeedsCorrection, ListingStatus::Rejected, ListingStatus::Reserved, ListingStatus::Sold, ListingStatus::Suspended, ListingStatus::Expired, ListingStatus::Archived] as $status) {
            $byStatus[$status->value] = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob, null, $this->city('nabeul-ville')), Operation::Sale, $this->price(++$i)), $status, $this->bob);
        }
        $rented = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob, null, $this->city('nabeul-ville')), Operation::Rent), ListingStatus::Rented, $this->bob);
        $ended = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob, null, $this->city('bizerte-ville')), Operation::Sale, $this->price(300)), ListingStatus::Published, $this->bob);
        $this->connection->executeStatement("UPDATE listing SET published_at = now() - interval '100 days', expires_at = now() - interval '1 minute' WHERE id = ?", [$ended->getId()->toRfc4122()]);
        $this->em->refresh($ended);

        $available = $this->idsOf(self::getContainer()->get(ListingRepository::class)->findAvailable($now, 200));

        self::assertContains($this->alicePublished->getId()->toRfc4122(), $available);
        self::assertContains($this->agencyAPublished->getId()->toRfc4122(), $available);
        self::assertContains($this->agencyBPublished->getId()->toRfc4122(), $available);
        foreach ($byStatus as $status => $listing) {
            self::assertNotContains($listing->getId()->toRfc4122(), $available, $status.' must not be returned');
        }
        self::assertNotContains($rented->getId()->toRfc4122(), $available, 'rented');
        self::assertNotContains($ended->getId()->toRfc4122(), $available, 'published but its publication ended');
        self::assertNotContains($this->aliceDraft->getId()->toRfc4122(), $available);
        self::assertFalse($ended->isAvailableAt($now), 'the entity and the query agree');
        self::assertTrue($this->alicePublished->isAvailableAt($now));
    }

    public function testASoldListingDisappearsFromAvailabilityTheMomentItIsSold(): void
    {
        $repo = self::getContainer()->get(ListingRepository::class);
        self::assertContains($this->alicePublished->getId()->toRfc4122(), $this->idsOf($repo->findAvailable(new \DateTimeImmutable(), 200)));

        $this->transitions()->apply($this->alicePublished, ListingTransition::Reserve, $this->alice);
        self::assertNotContains($this->alicePublished->getId()->toRfc4122(), $this->idsOf($repo->findAvailable(new \DateTimeImmutable(), 200)), 'reserved: no longer available');

        $this->transitions()->apply($this->alicePublished, ListingTransition::ReleaseReservation, $this->alice);
        self::assertContains($this->alicePublished->getId()->toRfc4122(), $this->idsOf($repo->findAvailable(new \DateTimeImmutable(), 200)));

        $this->transitions()->apply($this->alicePublished, ListingTransition::MarkSold, $this->alice);
        self::assertNotContains($this->alicePublished->getId()->toRfc4122(), $this->idsOf($repo->findAvailable(new \DateTimeImmutable(), 200)));
    }

    public function testTheModerationQueueOnlyHoldsListingsThatLeftTheDraft(): void
    {
        $submitted = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob, null, $this->city('monastir-ville')), Operation::Sale, $this->price(400)), ListingStatus::Submitted, $this->bob);
        $inModeration = $this->bring($this->createDraft($this->bob, $this->createProperty($this->bob, null, $this->city('hammamet')), Operation::Sale, $this->price(401)), ListingStatus::InModeration, $this->bob);

        $queue = $this->idsOf($this->moderation()->queue($this->moderator));

        self::assertContains($submitted->getId()->toRfc4122(), $queue);
        self::assertContains($inModeration->getId()->toRfc4122(), $queue);
        self::assertNotContains($this->bobDraft->getId()->toRfc4122(), $queue, 'drafts are private');
        self::assertNotContains($this->alicePublished->getId()->toRfc4122(), $queue);
    }

    private function repo(): ListingRepository
    {
        return self::getContainer()->get(ListingRepository::class);
    }

    private function price(int $n): Price
    {
        return Price::fixed(Money::of(100_000_000 + $n * 1_000, 'TND'));
    }

    /**
     * @return list<string>
     */
    private function ids(Listing ...$listings): array
    {
        return array_map(static fn (Listing $l): string => $l->getId()->toRfc4122(), array_values($listings));
    }

    /**
     * @param list<Listing> $listings
     *
     * @return list<string>
     */
    private function idsOf(array $listings): array
    {
        return $this->ids(...$listings);
    }
}
