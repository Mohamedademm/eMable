<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RoleCatalogTest extends TestCase
{
    /**
     * @return iterable<string, array{OrganizationRole, Permission, bool}>
     */
    public static function organizationMatrix(): iterable
    {
        yield 'assistant views org' => [OrganizationRole::Assistant, Permission::OrgView, true];
        yield 'assistant views listings' => [OrganizationRole::Assistant, Permission::ListingView, true];
        yield 'assistant cannot create listing' => [OrganizationRole::Assistant, Permission::ListingCreate, false];
        yield 'assistant cannot manage members' => [OrganizationRole::Assistant, Permission::OrgMembersManage, false];
        yield 'agent creates listing' => [OrganizationRole::Agent, Permission::ListingCreate, true];
        yield 'agent cannot publish' => [OrganizationRole::Agent, Permission::ListingPublish, false];
        yield 'agent cannot invite' => [OrganizationRole::Agent, Permission::OrgInvitationsManage, false];
        yield 'manager manages members' => [OrganizationRole::Manager, Permission::OrgMembersManage, true];
        yield 'manager invites' => [OrganizationRole::Manager, Permission::OrgInvitationsManage, true];
        yield 'manager inherits agent' => [OrganizationRole::Manager, Permission::ListingCreate, true];
        yield 'manager cannot delete org' => [OrganizationRole::Manager, Permission::OrgDelete, false];
        yield 'owner deletes org' => [OrganizationRole::Owner, Permission::OrgDelete, true];
        yield 'owner inherits everything below' => [OrganizationRole::Owner, Permission::LeadView, true];
        yield 'owner never gets platform moderation' => [OrganizationRole::Owner, Permission::ListingModerate, false];
        yield 'owner never gets admin' => [OrganizationRole::Owner, Permission::AdminUsersManage, false];
    }

    #[DataProvider('organizationMatrix')]
    public function testOrganizationRoleMatrix(OrganizationRole $role, Permission $permission, bool $expected): void
    {
        self::assertSame($expected, RoleCatalog::organizationRoleGrants($role, $permission));
    }

    public function testOrganizationRolesAreStrictlyCumulative(): void
    {
        $order = [OrganizationRole::Assistant, OrganizationRole::Agent, OrganizationRole::Manager, OrganizationRole::Owner];
        for ($i = 1, $n = \count($order); $i < $n; ++$i) {
            $lower = RoleCatalog::organizationPermissions($order[$i - 1]);
            $higher = RoleCatalog::organizationPermissions($order[$i]);
            self::assertSame([], array_udiff($lower, $higher, static fn (Permission $a, Permission $b): int => strcmp($a->value, $b->value)));
            self::assertGreaterThan(\count($lower), \count($higher));
        }
    }

    public function testOrganizationRolesOnlyHoldOrganizationScopedPermissions(): void
    {
        foreach (OrganizationRole::cases() as $role) {
            foreach (RoleCatalog::organizationPermissions($role) as $permission) {
                self::assertTrue($permission->isOrganizationScoped(), $role->value.' => '.$permission->value);
            }
        }
    }

    /**
     * @return iterable<string, array{list<string>, Permission, bool}>
     */
    public static function platformMatrix(): iterable
    {
        yield 'plain user has nothing' => [['ROLE_USER'], Permission::AdminUsersView, false];
        yield 'moderator moderates' => [['ROLE_MODERATOR'], Permission::ListingModerate, true];
        yield 'moderator cannot view users' => [['ROLE_MODERATOR'], Permission::AdminUsersView, false];
        yield 'support views users' => [['ROLE_SUPPORT'], Permission::AdminUsersView, true];
        yield 'support cannot manage users' => [['ROLE_SUPPORT'], Permission::AdminUsersManage, false];
        yield 'admin inherits moderator' => [['ROLE_ADMIN'], Permission::ListingModerate, true];
        yield 'admin inherits support' => [['ROLE_ADMIN'], Permission::AdminUsersView, true];
        yield 'admin manages users' => [['ROLE_ADMIN'], Permission::AdminUsersManage, true];
        yield 'admin cannot manage roles' => [['ROLE_ADMIN'], Permission::AdminRolesManage, false];
        yield 'super admin manages roles' => [['ROLE_SUPER_ADMIN'], Permission::AdminRolesManage, true];
        yield 'super admin inherits all' => [['ROLE_SUPER_ADMIN'], Permission::ListingModerate, true];
        yield 'admin gets no org-scoped permission' => [['ROLE_SUPER_ADMIN'], Permission::OrgMembersManage, false];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('platformMatrix')]
    public function testPlatformRoleMatrix(array $roles, Permission $permission, bool $expected): void
    {
        self::assertSame($expected, RoleCatalog::platformRolesGrant($roles, $permission));
    }

    public function testReachableRolesFollowHierarchy(): void
    {
        $reachable = RoleCatalog::reachablePlatformRoles(['ROLE_SUPER_ADMIN']);
        sort($reachable);

        self::assertSame(['ROLE_ADMIN', 'ROLE_MODERATOR', 'ROLE_SUPER_ADMIN', 'ROLE_SUPPORT'], $reachable);
    }

    public function testMfaRequiredForAdminsOnly(): void
    {
        self::assertTrue(RoleCatalog::requiresMfa(['ROLE_USER', 'ROLE_ADMIN']));
        self::assertTrue(RoleCatalog::requiresMfa(['ROLE_SUPER_ADMIN']));
        self::assertFalse(RoleCatalog::requiresMfa(['ROLE_USER', 'ROLE_MODERATOR', 'ROLE_SUPPORT']));
    }

    /**
     * @return iterable<string, array{OrganizationRole, OrganizationRole, bool}>
     */
    public static function assignmentMatrix(): iterable
    {
        yield 'owner assigns owner' => [OrganizationRole::Owner, OrganizationRole::Owner, true];
        yield 'owner assigns manager' => [OrganizationRole::Owner, OrganizationRole::Manager, true];
        yield 'manager assigns agent' => [OrganizationRole::Manager, OrganizationRole::Agent, true];
        yield 'manager cannot assign manager' => [OrganizationRole::Manager, OrganizationRole::Manager, false];
        yield 'manager cannot assign owner' => [OrganizationRole::Manager, OrganizationRole::Owner, false];
        yield 'agent assigns assistant' => [OrganizationRole::Agent, OrganizationRole::Assistant, true];
    }

    #[DataProvider('assignmentMatrix')]
    public function testRoleAssignment(OrganizationRole $actor, OrganizationRole $target, bool $expected): void
    {
        self::assertSame($expected, RoleCatalog::canAssignOrganizationRole($actor, $target));
    }

    public function testEveryPermissionHasAHolder(): void
    {
        $held = [];
        foreach (OrganizationRole::cases() as $role) {
            foreach (RoleCatalog::organizationPermissions($role) as $p) {
                $held[$p->value] = true;
            }
        }
        foreach (RoleCatalog::PLATFORM_ROLES as $role) {
            foreach (RoleCatalog::platformPermissions($role) as $p) {
                $held[$p->value] = true;
            }
        }

        foreach (Permission::cases() as $permission) {
            self::assertArrayHasKey($permission->value, $held, 'Orphan permission '.$permission->value);
        }
    }
}
