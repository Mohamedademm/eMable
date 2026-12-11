<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure\Security;

use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Security\Voter\MembershipRoleChange;
use App\Identity\Infrastructure\Security\Voter\MembershipVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class MembershipVoterTest extends VoterTestCase
{
    private const GRANTED = VoterInterface::ACCESS_GRANTED;
    private const DENIED = VoterInterface::ACCESS_DENIED;

    public function testManagerOfACannotViewRemoveOrChangeMembersOfB(): void
    {
        $managerA = $this->user('manager-a');
        $this->member($managerA, $this->agencyA, OrganizationRole::Manager);
        $agentB = $this->member($this->user('agent-b'), $this->agencyB, OrganizationRole::Agent);
        $this->member($this->user('owner-b'), $this->agencyB, OrganizationRole::Owner);

        self::assertSame(self::DENIED, $this->vote($managerA, MembershipVoter::VIEW, $agentB));
        self::assertSame(self::DENIED, $this->vote($managerA, MembershipVoter::REMOVE, $agentB));
        self::assertSame(self::DENIED, $this->vote($managerA, MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($agentB, OrganizationRole::Assistant)));
    }

    public function testManagerManagesLowerRanksInOwnAgency(): void
    {
        $manager = $this->user('manager');
        $this->member($manager, $this->agencyA, OrganizationRole::Manager);
        $agent = $this->member($this->user('agent'), $this->agencyA, OrganizationRole::Agent);

        self::assertSame(self::GRANTED, $this->vote($manager, MembershipVoter::VIEW, $agent));
        self::assertSame(self::GRANTED, $this->vote($manager, MembershipVoter::REMOVE, $agent));
        self::assertSame(self::GRANTED, $this->vote($manager, MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($agent, OrganizationRole::Assistant)));
    }

    public function testManagerCannotTouchPeersOrOwnersNorPromoteToManagerOrOwner(): void
    {
        $manager = $this->user('manager');
        $this->member($manager, $this->agencyA, OrganizationRole::Manager);
        $otherManager = $this->member($this->user('manager2'), $this->agencyA, OrganizationRole::Manager);
        $this->member($this->user('owner1'), $this->agencyA, OrganizationRole::Owner);
        $owner2 = $this->member($this->user('owner2'), $this->agencyA, OrganizationRole::Owner);
        $agent = $this->member($this->user('agent'), $this->agencyA, OrganizationRole::Agent);

        self::assertSame(self::DENIED, $this->vote($manager, MembershipVoter::REMOVE, $otherManager));
        self::assertSame(self::DENIED, $this->vote($manager, MembershipVoter::REMOVE, $owner2));
        self::assertSame(self::DENIED, $this->vote($manager, MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($agent, OrganizationRole::Manager)));
        self::assertSame(self::DENIED, $this->vote($manager, MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($agent, OrganizationRole::Owner)));
    }

    public function testAgentCannotManageMembers(): void
    {
        $agent = $this->user('agent');
        $this->member($agent, $this->agencyA, OrganizationRole::Agent);
        $assistant = $this->member($this->user('assistant'), $this->agencyA, OrganizationRole::Assistant);

        self::assertSame(self::GRANTED, $this->vote($agent, MembershipVoter::VIEW, $assistant));
        self::assertSame(self::DENIED, $this->vote($agent, MembershipVoter::REMOVE, $assistant));
        self::assertSame(self::DENIED, $this->vote($agent, MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($assistant, OrganizationRole::Agent)));
    }

    public function testLastOwnerCannotBeRemovedOrDemoted(): void
    {
        $owner = $this->user('owner');
        $ownerMembership = $this->member($owner, $this->agencyA, OrganizationRole::Owner);

        self::assertSame(self::DENIED, $this->vote($owner, MembershipVoter::REMOVE, $ownerMembership));
        self::assertSame(self::DENIED, $this->vote($owner, MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($ownerMembership, OrganizationRole::Manager)));
    }

    public function testOwnerCanLeaveOrBeRemovedWhenAnotherOwnerRemains(): void
    {
        $owner1 = $this->user('owner1');
        $m1 = $this->member($owner1, $this->agencyA, OrganizationRole::Owner);
        $m2 = $this->member($this->user('owner2'), $this->agencyA, OrganizationRole::Owner);

        self::assertSame(self::GRANTED, $this->vote($owner1, MembershipVoter::REMOVE, $m1));
        self::assertSame(self::GRANTED, $this->vote($owner1, MembershipVoter::REMOVE, $m2));
        self::assertSame(self::GRANTED, $this->vote($owner1, MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($m2, OrganizationRole::Manager)));
    }

    public function testMemberCanLeaveButNotSelfPromote(): void
    {
        $agent = $this->user('agent');
        $self = $this->member($agent, $this->agencyA, OrganizationRole::Agent);
        $this->member($this->user('owner'), $this->agencyA, OrganizationRole::Owner);

        self::assertSame(self::GRANTED, $this->vote($agent, MembershipVoter::REMOVE, $self));
        self::assertSame(self::DENIED, $this->vote($agent, MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($self, OrganizationRole::Manager)));

        $manager = $this->user('manager');
        $managerSelf = $this->member($manager, $this->agencyA, OrganizationRole::Manager);
        self::assertSame(self::DENIED, $this->vote($manager, MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($managerSelf, OrganizationRole::Owner)));
    }

    public function testNoOpRoleChangeIsDenied(): void
    {
        $owner = $this->user('owner');
        $this->member($owner, $this->agencyA, OrganizationRole::Owner);
        $agent = $this->member($this->user('agent'), $this->agencyA, OrganizationRole::Agent);

        self::assertSame(self::DENIED, $this->vote($owner, MembershipVoter::CHANGE_ROLE, new MembershipRoleChange($agent, OrganizationRole::Agent)));
    }

    public function testAnonymousIsDenied(): void
    {
        $agent = $this->member($this->user('agent'), $this->agencyA, OrganizationRole::Agent);

        self::assertSame(self::DENIED, $this->vote(null, MembershipVoter::VIEW, $agent));
    }

    public function testAbstainsOnWrongSubject(): void
    {
        $owner = $this->user('owner');
        $m = $this->member($owner, $this->agencyA, OrganizationRole::Owner);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($owner, MembershipVoter::CHANGE_ROLE, $m));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($owner, 'membership.unknown', $m));
    }

    private function vote(?User $user, string $attribute, mixed $subject): int
    {
        return (new MembershipVoter($this->repository()))->vote($this->token($user), $subject, [$attribute]);
    }
}
