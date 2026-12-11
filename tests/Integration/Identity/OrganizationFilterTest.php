<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Domain\Invitation;
use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\InvitationRepository;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Shared\Infrastructure\Doctrine\OrganizationFilterControl;
use App\Tests\Integration\DatabaseTestCase;

/**
 * L1-b, premiere barriere : le filtre SQL d'organisation isole les donnees
 * des agences (membres, invitations) au niveau des requetes.
 */
final class OrganizationFilterTest extends DatabaseTestCase
{
    private OrganizationFilterControl $filter;
    private Organization $agencyA;
    private Organization $agencyB;
    private User $alice;
    private string $tokenB;

    protected function setUp(): void
    {
        parent::setUp();
        $filter = self::getContainer()->get(OrganizationFilterControl::class);
        $this->filter = $filter;

        $this->agencyA = $this->newOrganization('filtre-a');
        $this->agencyB = $this->newOrganization('filtre-b');
        $this->alice = $this->newUser('alice');
        $bob = $this->newUser('bob');
        $this->newMembership($this->alice, $this->agencyA, OrganizationRole::Manager);
        $this->newMembership($this->alice, $this->agencyB, OrganizationRole::Agent);
        $this->newMembership($bob, $this->agencyB, OrganizationRole::Owner);

        [$invA] = Invitation::issue($this->agencyA, 'carol@example.test', OrganizationRole::Agent, null, $this->now);
        [$invB, $this->tokenB] = Invitation::issue($this->agencyB, 'dave@example.test', OrganizationRole::Agent, null, $this->now);
        $this->em->persist($invA);
        $this->em->persist($invB);
        $this->em->flush();
        $this->em->clear();
    }

    protected function tearDown(): void
    {
        $this->filter->disable();
        parent::tearDown();
    }

    public function testRestrictedToAgencyAOnlyAgencyARowsAreVisible(): void
    {
        $this->filter->restrictTo($this->agencyA->getId());

        $invitations = $this->em->getRepository(Invitation::class)->findAll();
        $memberships = $this->em->getRepository(Membership::class)->findAll();

        self::assertCount(1, $invitations);
        self::assertSame('carol@example.test', $invitations[0]->getEmail());
        self::assertCount(1, $memberships);
        self::assertTrue($memberships[0]->getOrganizationId()->equals($this->agencyA->getId()));
    }

    public function testQueryTargetingAgencyBReturnsNothingWhenRestrictedToA(): void
    {
        $this->filter->restrictTo($this->agencyA->getId());

        $memberships = self::getContainer()->get(MembershipRepository::class);
        $invitations = self::getContainer()->get(InvitationRepository::class);

        self::assertSame([], $memberships->findByOrganization($this->agencyB));
        self::assertSame([], $invitations->findPendingForOrganization($this->agencyB, $this->now));
        // Meme un acces direct par identifiant (IDOR) ne charge pas la donnee de B.
        self::assertNull($this->em->find(Invitation::class, $this->findInvitationIdOf($this->agencyB)));
    }

    public function testClosedFilterHidesEverything(): void
    {
        $this->filter->closeAll();

        self::assertSame([], $this->em->getRepository(Invitation::class)->findAll());
        self::assertSame([], $this->em->getRepository(Membership::class)->findAll());
        self::assertNotSame([], $this->em->getRepository(Organization::class)->findAll(), 'non OrganizationOwned entities are not filtered');
    }

    public function testDisabledFilterSeesBothAgencies(): void
    {
        self::assertCount(2, $this->em->getRepository(Invitation::class)->findAll());
    }

    public function testExplicitBypassesAreScopedAndRestoreTheFilter(): void
    {
        $this->filter->restrictTo($this->agencyA->getId());
        $memberships = self::getContainer()->get(MembershipRepository::class);
        $invitations = self::getContainer()->get(InvitationRepository::class);

        // Les adhesions de l'utilisateur courant (selecteur) et la recherche par jeton ignorent le filtre...
        self::assertCount(2, $memberships->findAllForUser($this->alice));
        self::assertNotNull($invitations->findOneByToken($this->tokenB));
        self::assertNull($invitations->findOneByToken(str_repeat('f', 64)));
        self::assertSame(1, $memberships->countOwners($this->agencyB->getId()));

        // ... puis le filtre est restaure sur A.
        self::assertTrue($this->filter->isEnabled());
        self::assertCount(1, $this->em->getRepository(Invitation::class)->findAll());
    }

    private function findInvitationIdOf(Organization $organization): string
    {
        $id = $this->connection->fetchOne('SELECT id FROM invitation WHERE organization_id = ?', [$organization->getId()->toRfc4122()]);
        \assert(\is_string($id));

        return $id;
    }
}
