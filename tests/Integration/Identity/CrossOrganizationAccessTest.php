<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Domain\Invitation;
use App\Identity\Domain\Membership;
use App\Identity\Domain\Organization;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Security\Voter\MembershipRoleChange;
use App\Identity\Infrastructure\Security\Voter\MembershipVoter;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * L1-b, seconde barriere, avec le VRAI depot et le vrai AuthorizationChecker :
 * un manager de l'agence A ne peut ni lire ni modifier les membres/invitations de B.
 */
final class CrossOrganizationAccessTest extends DatabaseTestCase
{
    private Organization $agencyA;
    private Organization $agencyB;
    private Membership $agentOfA;
    private Membership $agentOfB;
    private Invitation $invitationOfA;
    private Invitation $invitationOfB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agencyA = $this->newOrganization('croise-a');
        $this->agencyB = $this->newOrganization('croise-b');
        $managerA = $this->newUser('manager-a');
        $this->newMembership($managerA, $this->agencyA, OrganizationRole::Manager);
        $this->newMembership($this->newUser('owner-b'), $this->agencyB, OrganizationRole::Owner);
        $this->agentOfA = $this->newMembership($this->newUser('agent-a'), $this->agencyA, OrganizationRole::Agent);
        $this->agentOfB = $this->newMembership($this->newUser('agent-b'), $this->agencyB, OrganizationRole::Agent);
        [$this->invitationOfA] = Invitation::issue($this->agencyA, 'inv-a@example.test', OrganizationRole::Agent, $managerA, $this->now);
        [$this->invitationOfB] = Invitation::issue($this->agencyB, 'inv-b@example.test', OrganizationRole::Agent, null, $this->now);
        $this->em->persist($this->invitationOfA);
        $this->em->persist($this->invitationOfB);
        $this->em->flush();

        $this->login($managerA);
    }

    public function testManagerOfAIsGrantedInA(): void
    {
        $checker = $this->checker();

        self::assertTrue($checker->isGranted(Permission::OrgMembersManage->value, $this->agencyA));
        self::assertTrue($checker->isGranted(Permission::OrgInvitationsManage->value, $this->invitationOfA));
        self::assertTrue($checker->isGranted(MembershipVoter::VIEW, $this->agentOfA));
        self::assertTrue($checker->isGranted(MembershipVoter::REMOVE, $this->agentOfA));
    }

    public function testManagerOfAIsDeniedEverythingInB(): void
    {
        $checker = $this->checker();

        self::assertFalse($checker->isGranted(Permission::OrgView->value, $this->agencyB));
        self::assertFalse($checker->isGranted(Permission::OrgMembersView->value, $this->agencyB));
        self::assertFalse($checker->isGranted(Permission::OrgMembersManage->value, $this->agencyB));
        self::assertFalse($checker->isGranted(Permission::OrgInvitationsManage->value, $this->invitationOfB));
        self::assertFalse($checker->isGranted(MembershipVoter::VIEW, $this->agentOfB));
        self::assertFalse($checker->isGranted(MembershipVoter::REMOVE, $this->agentOfB));
        self::assertFalse($checker->isGranted(MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($this->agentOfB, OrganizationRole::Assistant)));
    }

    private function login(User $user): void
    {
        $storage = self::getContainer()->get('security.token_storage');
        $storage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function checker(): AuthorizationCheckerInterface
    {
        return self::getContainer()->get('security.authorization_checker');
    }
}
