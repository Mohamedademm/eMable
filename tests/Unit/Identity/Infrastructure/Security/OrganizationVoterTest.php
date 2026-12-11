<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure\Security;

use App\Identity\Domain\Invitation;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Security\Voter\OrganizationVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class OrganizationVoterTest extends VoterTestCase
{
    public function testManagerOfAManagesMembersOfA(): void
    {
        $manager = $this->user('manager');
        $this->member($manager, $this->agencyA, OrganizationRole::Manager);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($manager, Permission::OrgMembersManage, $this->agencyA));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($manager, Permission::OrgInvitationsManage, $this->agencyA));
    }

    public function testManagerOfACannotReadOrManageAgencyB(): void
    {
        $manager = $this->user('manager');
        $this->member($manager, $this->agencyA, OrganizationRole::Manager);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($manager, Permission::OrgView, $this->agencyB));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($manager, Permission::OrgMembersView, $this->agencyB));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($manager, Permission::OrgMembersManage, $this->agencyB));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($manager, Permission::OrgInvitationsManage, $this->agencyB));
    }

    public function testOrganizationOwnedSubjectUsesItsOwnOrganization(): void
    {
        $manager = $this->user('manager');
        $this->member($manager, $this->agencyA, OrganizationRole::Manager);
        [$invitationA] = Invitation::issue($this->agencyA, 'x@example.test', OrganizationRole::Agent, null, $this->now);
        [$invitationB] = Invitation::issue($this->agencyB, 'y@example.test', OrganizationRole::Agent, null, $this->now);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($manager, Permission::OrgInvitationsManage, $invitationA));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($manager, Permission::OrgInvitationsManage, $invitationB));
    }

    public function testRoleWithoutPermissionIsDenied(): void
    {
        $agent = $this->user('agent');
        $this->member($agent, $this->agencyA, OrganizationRole::Agent);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($agent, Permission::ListingCreate, $this->agencyA));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($agent, Permission::OrgMembersManage, $this->agencyA));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($agent, Permission::OrgDelete, $this->agencyA));
    }

    public function testAnonymousAndClosedAccountsAreDenied(): void
    {
        $owner = $this->user('owner');
        $this->member($owner, $this->agencyA, OrganizationRole::Owner);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote(null, Permission::OrgView, $this->agencyA));

        $owner->closeAndAnonymize($this->now);
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($owner, Permission::OrgView, $this->agencyA));
    }

    public function testPlatformSupportGetsReadOnlyAccess(): void
    {
        $support = $this->user('support', 'ROLE_SUPPORT');

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($support, Permission::OrgView, $this->agencyB));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($support, Permission::OrgMembersView, $this->agencyB));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($support, Permission::OrgMembersManage, $this->agencyB));
    }

    public function testSuperAdminHasNoImplicitWriteAccessToAgencies(): void
    {
        $superAdmin = $this->user('root', 'ROLE_SUPER_ADMIN');

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($superAdmin, Permission::OrgMembersManage, $this->agencyA));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($superAdmin, Permission::ListingCreate, $this->agencyA));
    }

    public function testAbstainsOnPlatformPermissionsAndUnknownSubjects(): void
    {
        $owner = $this->user('owner');
        $this->member($owner, $this->agencyA, OrganizationRole::Owner);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($owner, Permission::AdminUsersView, $this->agencyA));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($owner, Permission::OrgView, new \stdClass()));
    }

    private function vote(?User $user, Permission $permission, mixed $subject): int
    {
        return (new OrganizationVoter($this->repository()))->vote($this->token($user), $subject, [$permission->value]);
    }
}
