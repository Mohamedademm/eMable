<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure\Security;

use App\Identity\Domain\User;
use App\Identity\Infrastructure\Security\Voter\PlatformPermissionVoter;
use App\Identity\Infrastructure\Security\Voter\UserVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class UserVoterTest extends VoterTestCase
{
    private const GRANTED = VoterInterface::ACCESS_GRANTED;
    private const DENIED = VoterInterface::ACCESS_DENIED;

    public function testUserManagesOwnAccount(): void
    {
        $alice = $this->user('alice');

        self::assertSame(self::GRANTED, $this->vote($alice, UserVoter::VIEW, $alice));
        self::assertSame(self::GRANTED, $this->vote($alice, UserVoter::EDIT, $alice));
        self::assertSame(self::GRANTED, $this->vote($alice, UserVoter::CLOSE, $alice));
        self::assertSame(self::DENIED, $this->vote($alice, UserVoter::MANAGE_ROLES, $alice));
    }

    public function testUserCannotAccessAnotherAccount(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');

        foreach ([UserVoter::VIEW, UserVoter::EDIT, UserVoter::CLOSE, UserVoter::MANAGE_ROLES] as $attribute) {
            self::assertSame(self::DENIED, $this->vote($alice, $attribute, $bob), $attribute);
        }
    }

    public function testSupportViewsButCannotEdit(): void
    {
        $support = $this->user('support', 'ROLE_SUPPORT');
        $bob = $this->user('bob');

        self::assertSame(self::GRANTED, $this->vote($support, UserVoter::VIEW, $bob));
        self::assertSame(self::DENIED, $this->vote($support, UserVoter::EDIT, $bob));
    }

    public function testAdminManagesUsersButNotSuperAdminsNorRoles(): void
    {
        $admin = $this->user('admin', 'ROLE_ADMIN');
        $bob = $this->user('bob');
        $root = $this->user('root', 'ROLE_SUPER_ADMIN');

        self::assertSame(self::GRANTED, $this->vote($admin, UserVoter::EDIT, $bob));
        self::assertSame(self::GRANTED, $this->vote($admin, UserVoter::CLOSE, $bob));
        self::assertSame(self::DENIED, $this->vote($admin, UserVoter::MANAGE_ROLES, $bob));
        self::assertSame(self::DENIED, $this->vote($admin, UserVoter::EDIT, $root));
        self::assertSame(self::DENIED, $this->vote($admin, UserVoter::CLOSE, $root));
    }

    public function testSuperAdminManagesRolesOfOthersOnly(): void
    {
        $root = $this->user('root', 'ROLE_SUPER_ADMIN');
        $root2 = $this->user('root2', 'ROLE_SUPER_ADMIN');

        self::assertSame(self::GRANTED, $this->vote($root, UserVoter::MANAGE_ROLES, $root2));
        self::assertSame(self::GRANTED, $this->vote($root, UserVoter::EDIT, $root2));
        self::assertSame(self::DENIED, $this->vote($root, UserVoter::MANAGE_ROLES, $root));
    }

    public function testClosedAccountsCannotActOrBeModified(): void
    {
        $admin = $this->user('admin', 'ROLE_ADMIN');
        $bob = $this->user('bob');
        $bob->closeAndAnonymize($this->now);

        self::assertSame(self::GRANTED, $this->vote($admin, UserVoter::VIEW, $bob));
        self::assertSame(self::DENIED, $this->vote($admin, UserVoter::EDIT, $bob));
        self::assertSame(self::DENIED, $this->vote($bob, UserVoter::VIEW, $bob));
    }

    public function testAnonymousIsDenied(): void
    {
        self::assertSame(self::DENIED, $this->vote(null, UserVoter::VIEW, $this->user('bob')));
    }

    public function testPlatformPermissionVoter(): void
    {
        $voter = new PlatformPermissionVoter();
        $admin = $this->user('admin', 'ROLE_ADMIN');
        $moderator = $this->user('moderator', 'ROLE_MODERATOR');

        self::assertSame(self::GRANTED, $voter->vote($this->token($admin), null, ['admin.audit.view']));
        self::assertSame(self::GRANTED, $voter->vote($this->token($moderator), null, ['listing.moderate']));
        self::assertSame(self::DENIED, $voter->vote($this->token($moderator), null, ['admin.audit.view']));
        self::assertSame(self::DENIED, $voter->vote($this->token($this->user('bob')), null, ['listing.moderate']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($this->token($admin), null, ['org.view']));
    }

    private function vote(?User $actor, string $attribute, User $subject): int
    {
        return (new UserVoter())->vote($this->token($actor), $subject, [$attribute]);
    }
}
