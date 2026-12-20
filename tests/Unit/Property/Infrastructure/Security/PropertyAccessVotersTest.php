<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Infrastructure\Security;

use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\Property;
use App\Property\Infrastructure\Security\PropertyAccess;
use App\Property\Infrastructure\Security\Voter\ListingVoter;
use App\Property\Infrastructure\Security\Voter\PropertyVoter;
use App\Tests\Support\CatalogFactory;
use App\Tests\Unit\Identity\Infrastructure\Security\VoterTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Acces croises : particulier A / particulier B / agence A (4 roles) / agence B / moderateur / anonyme / compte ferme.
 * Chaque cellule de la matrice est testee en positif ET en negatif.
 */
final class PropertyAccessVotersTest extends VoterTestCase
{
    private const GRANTED = VoterInterface::ACCESS_GRANTED;
    private const DENIED = VoterInterface::ACCESS_DENIED;

    private User $alice;
    private User $bob;
    private User $aOwner;
    private User $aManager;
    private User $aAgent;
    private User $aAssistant;
    private User $bManager;
    private User $moderator;
    private User $exAgent;
    private Property $alicesProperty;
    private Property $agencyProperty;
    private Property $exAgentsAgencyProperty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = $this->user('alice');
        $this->bob = $this->user('bob');
        $this->aOwner = $this->user('a-owner');
        $this->aManager = $this->user('a-manager');
        $this->aAgent = $this->user('a-agent');
        $this->aAssistant = $this->user('a-assistant');
        $this->bManager = $this->user('b-manager');
        $this->moderator = $this->user('moderator', 'ROLE_MODERATOR');
        $this->exAgent = $this->user('ex-agent');

        $this->member($this->aOwner, $this->agencyA, OrganizationRole::Owner);
        $this->member($this->aManager, $this->agencyA, OrganizationRole::Manager);
        $this->member($this->aAgent, $this->agencyA, OrganizationRole::Agent);
        $this->member($this->aAssistant, $this->agencyA, OrganizationRole::Assistant);
        $this->member($this->bManager, $this->agencyB, OrganizationRole::Manager);

        $this->alicesProperty = CatalogFactory::property($this->alice);
        $this->agencyProperty = CatalogFactory::property($this->aAgent, $this->agencyA);
        // bien d'agence dont le proprietaire nominal a quitte l'agence (aucune adhesion)
        $this->exAgentsAgencyProperty = CatalogFactory::property($this->exAgent, $this->agencyA);
    }

    /**
     * @return iterable<string, array{string, bool, bool, bool, bool, bool}> [acteur, view, create, update, publish, delete] sur le BIEN
     */
    public static function propertyMatrix(): iterable
    {
        //                                          view   create update publish delete
        yield 'alice on her own property' => ['alice', true, true, true, true, true];
        yield 'bob on alice property' => ['bob', false, false, false, false, false];
        yield 'moderator on alice property' => ['moderator', false, false, false, false, false];
        yield 'agency B manager on alice property' => ['bManager', false, false, false, false, false];
        yield 'agency A manager on alice property' => ['aManager', false, false, false, false, false];
    }

    /**
     * @return iterable<string, array{string, bool, bool, bool, bool, bool}>
     */
    public static function agencyPropertyMatrix(): iterable
    {
        yield 'agency owner' => ['aOwner', true, true, true, true, true];
        yield 'agency manager' => ['aManager', true, true, true, true, true];
        yield 'agency agent (nominal owner)' => ['aAgent', true, true, true, false, false];
        yield 'agency assistant' => ['aAssistant', true, false, false, false, false];
        yield 'agency B manager' => ['bManager', false, false, false, false, false];
        yield 'private individual alice' => ['alice', false, false, false, false, false];
        yield 'moderator' => ['moderator', false, false, false, false, false];
        yield 'ex-agent (no membership left)' => ['exAgent', false, false, false, false, false];
    }

    #[DataProvider('propertyMatrix')]
    public function testIndividualPropertyMatrix(string $actor, bool $view, bool $create, bool $update, bool $publish, bool $delete): void
    {
        $this->assertPropertyRow($this->alicesProperty, $actor, [$view, $create, $update, $publish, $delete]);
    }

    #[DataProvider('agencyPropertyMatrix')]
    public function testAgencyPropertyMatrix(string $actor, bool $view, bool $create, bool $update, bool $publish, bool $delete): void
    {
        $this->assertPropertyRow($this->agencyProperty, $actor, [$view, $create, $update, $publish, $delete]);
    }

    public function testAFormerMemberLosesAccessToTheAgencyPropertyHeNominallyOwns(): void
    {
        foreach ([Permission::ListingView, Permission::ListingUpdate, Permission::ListingDelete] as $permission) {
            self::assertSame(self::DENIED, $this->voteProperty($this->exAgent, $permission, $this->exAgentsAgencyProperty), 'ex-agent: '.$permission->value);
        }
        self::assertTrue($this->exAgentsAgencyProperty->isOwnedBy($this->exAgent), 'he is still the nominal owner: ownership alone grants nothing');
    }

    public function testAnonymousAndClosedAccountsGetNothingOnProperties(): void
    {
        $voter = $this->propertyVoter();
        self::assertSame(self::DENIED, $voter->vote($this->token(null), $this->alicesProperty, [Permission::ListingView->value]));

        $closed = $this->user('closed');
        $closedProperty = CatalogFactory::property($closed);
        $closed->closeAndAnonymize($this->now);
        self::assertSame(self::DENIED, $this->voteProperty($closed, Permission::ListingView, $closedProperty));
    }

    public function testVotersAbstainOnForeignAttributesAndSubjects(): void
    {
        $voter = $this->propertyVoter();
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($this->token($this->alice), $this->alicesProperty, [Permission::ListingModerate->value]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($this->token($this->alice), $this->alicesProperty, ['ROLE_USER']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($this->token($this->alice), $this->agencyA, [Permission::ListingView->value]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->listingVoter()->vote($this->token($this->alice), $this->alicesProperty, [Permission::ListingView->value]));
    }

    public function testListingVisibilityForTheGeneralPublic(): void
    {
        $public = [ListingStatus::Published, ListingStatus::Reserved];
        foreach (ListingStatus::cases() as $status) {
            $listing = $this->listingIn($status);
            $expected = \in_array($status, $public, true) ? self::GRANTED : self::DENIED;

            self::assertSame($expected, $this->listingVoter()->vote($this->token(null), $listing, [Permission::ListingView->value]), 'anonymous / '.$status->value);
            self::assertSame($expected, $this->voteListing($this->bob, Permission::ListingView, $listing), 'stranger bob / '.$status->value);
        }
    }

    public function testADeletedListingIsVisibleToNobodyNotEvenItsOwner(): void
    {
        $deleted = $this->listingIn(ListingStatus::Deleted);

        foreach ([$this->alice, $this->moderator, $this->aManager] as $user) {
            self::assertSame(self::DENIED, $this->voteListing($user, Permission::ListingView, $deleted));
        }
    }

    public function testOnlyTheOwnerSeesAndEditsHisDraft(): void
    {
        $draft = $this->listingIn(ListingStatus::Draft);

        self::assertSame(self::GRANTED, $this->voteListing($this->alice, Permission::ListingView, $draft));
        self::assertSame(self::GRANTED, $this->voteListing($this->alice, Permission::ListingUpdate, $draft));
        foreach ([$this->bob, $this->moderator, $this->aManager, $this->bManager] as $stranger) {
            self::assertSame(self::DENIED, $this->voteListing($stranger, Permission::ListingView, $draft));
            self::assertSame(self::DENIED, $this->voteListing($stranger, Permission::ListingUpdate, $draft));
        }
        self::assertSame(self::DENIED, $this->listingVoter()->vote($this->token(null), $draft, [Permission::ListingView->value]));
    }

    public function testAStrangerCanReadAPublishedListingButNeverChangeIt(): void
    {
        $published = $this->listingIn(ListingStatus::Published);

        self::assertSame(self::GRANTED, $this->voteListing($this->bob, Permission::ListingView, $published));
        foreach ([Permission::ListingUpdate, Permission::ListingPublish, Permission::ListingDelete, Permission::ListingCreate, Permission::ListingModerate] as $permission) {
            self::assertSame(self::DENIED, $this->voteListing($this->bob, $permission, $published), $permission->value);
        }
    }

    public function testAnExpiredPublishedOrReservedListingIsNoLongerReadableByAStrangerOrAnonymousButStillByItsManagers(): void
    {
        foreach ([ListingStatus::Published, ListingStatus::Reserved] as $status) {
            $listing = $this->listingIn($status);
            $expiresAt = $listing->getExpiresAt();
            self::assertNotNull($expiresAt, $status->value);

            // Avant l'echeance : publique ; a l'echeance exacte et apres : plus pour le public.
            $before = $expiresAt->modify('-1 second');
            self::assertSame(self::GRANTED, $this->listingVoter($before)->vote($this->token($this->bob), $listing, [Permission::ListingView->value]), $status->value.' avant');
            foreach ([$expiresAt, $expiresAt->modify('+1 day')] as $now) {
                $voter = $this->listingVoter($now);
                self::assertSame(self::DENIED, $voter->vote($this->token($this->bob), $listing, [Permission::ListingView->value]), $status->value.' etranger');
                self::assertSame(self::DENIED, $voter->vote($this->token(null), $listing, [Permission::ListingView->value]), $status->value.' anonyme');
                self::assertSame(self::GRANTED, $voter->vote($this->token($this->alice), $listing, [Permission::ListingView->value]), $status->value.' auteur');
            }
        }
    }

    public function testAgencyRolesOnAgencyListings(): void
    {
        $listing = $this->agencyListingIn(ListingStatus::Published);
        $matrix = [
            // acteur => [update, publish, delete]
            'aOwner' => [true, true, true],
            'aManager' => [true, true, true],
            'aAgent' => [true, false, false],
            'aAssistant' => [false, false, false],
            'bManager' => [false, false, false],
            'alice' => [false, false, false],
            'exAgent' => [false, false, false],
        ];

        foreach ($matrix as $name => [$update, $publish, $delete]) {
            $user = $this->{$name};
            self::assertSame($update ? self::GRANTED : self::DENIED, $this->voteListing($user, Permission::ListingUpdate, $listing), $name.' update');
            self::assertSame($publish ? self::GRANTED : self::DENIED, $this->voteListing($user, Permission::ListingPublish, $listing), $name.' publish');
            self::assertSame($delete ? self::GRANTED : self::DENIED, $this->voteListing($user, Permission::ListingDelete, $listing), $name.' delete');
        }
    }

    public function testModerationRequiresThePlatformRoleAndAListingThatLeftTheDraft(): void
    {
        foreach (ListingStatus::cases() as $status) {
            $listing = $this->listingIn($status);
            $expected = \in_array($status, [ListingStatus::Draft, ListingStatus::Deleted], true) ? self::DENIED : self::GRANTED;

            self::assertSame($expected, $this->voteListing($this->moderator, Permission::ListingModerate, $listing), 'moderator / '.$status->value);
            self::assertSame(self::DENIED, $this->voteListing($this->alice, Permission::ListingModerate, $listing), 'owner is not a moderator / '.$status->value);
            self::assertSame(self::DENIED, $this->voteListing($this->aOwner, Permission::ListingModerate, $this->agencyListingIn($status)), 'agency owner is not a moderator / '.$status->value);
        }
    }

    public function testAModeratorCannotEditAndSeesNoDraft(): void
    {
        $submitted = $this->listingIn(ListingStatus::Submitted);

        self::assertSame(self::GRANTED, $this->voteListing($this->moderator, Permission::ListingView, $submitted));
        foreach ([Permission::ListingUpdate, Permission::ListingPublish, Permission::ListingDelete, Permission::ListingCreate] as $permission) {
            self::assertSame(self::DENIED, $this->voteListing($this->moderator, $permission, $submitted), $permission->value);
        }
    }

    public function testAModeratorCannotModerateHisOwnListingNorTheOneOfHisAgency(): void
    {
        $own = CatalogFactory::walkTo(CatalogFactory::listing(CatalogFactory::property($this->moderator)), ListingStatus::Submitted);
        self::assertSame(self::DENIED, $this->voteListing($this->moderator, Permission::ListingModerate, $own), 'conflict of interest: own listing');

        $moderatorInAgency = $this->user('agency-moderator', 'ROLE_MODERATOR');
        $this->member($moderatorInAgency, $this->agencyA, OrganizationRole::Assistant);
        $agencyListing = $this->agencyListingIn(ListingStatus::Submitted);
        self::assertSame(self::DENIED, $this->voteListing($moderatorInAgency, Permission::ListingModerate, $agencyListing), 'conflict of interest: own agency');
        self::assertSame(self::GRANTED, $this->voteListing($this->moderator, Permission::ListingModerate, $agencyListing), 'another moderator may');
    }

    public function testAdminInheritsModerationButNotManagement(): void
    {
        $admin = $this->user('admin', 'ROLE_ADMIN');
        $submitted = $this->listingIn(ListingStatus::Submitted);

        self::assertSame(self::GRANTED, $this->voteListing($admin, Permission::ListingModerate, $submitted));
        self::assertSame(self::DENIED, $this->voteListing($admin, Permission::ListingUpdate, $submitted));
    }

    /**
     * @param array{bool, bool, bool, bool, bool} $expected [view, create, update, publish, delete]
     */
    private function assertPropertyRow(Property $property, string $actor, array $expected): void
    {
        $permissions = [Permission::ListingView, Permission::ListingCreate, Permission::ListingUpdate, Permission::ListingPublish, Permission::ListingDelete];
        foreach ($permissions as $i => $permission) {
            self::assertSame(
                $expected[$i] ? self::GRANTED : self::DENIED,
                $this->voteProperty($this->{$actor}, $permission, $property),
                $actor.' / '.$permission->value,
            );
        }
    }

    private function voteProperty(User $user, Permission $permission, Property $property): int
    {
        return $this->propertyVoter()->vote($this->token($user), $property, [$permission->value]);
    }

    private function voteListing(User $user, Permission $permission, Listing $listing): int
    {
        return $this->listingVoter()->vote($this->token($user), $listing, [$permission->value]);
    }

    private function propertyVoter(): PropertyVoter
    {
        return new PropertyVoter(new PropertyAccess($this->repository()));
    }

    private function listingVoter(?\DateTimeImmutable $now = null): ListingVoter
    {
        return new ListingVoter(new PropertyAccess($this->repository()), new MockClock($now ?? CatalogFactory::now()));
    }

    private function listingIn(ListingStatus $status): Listing
    {
        return $this->walk(CatalogFactory::listing($this->alicesProperty), $status);
    }

    private function agencyListingIn(ListingStatus $status): Listing
    {
        return $this->walk(CatalogFactory::listing($this->agencyProperty), $status);
    }

    private function walk(Listing $listing, ListingStatus $status): Listing
    {
        // ces annonces sont des ventes : "louee" n'existe pas pour elles
        return CatalogFactory::walkTo($listing, ListingStatus::Rented === $status ? ListingStatus::Sold : $status);
    }
}
