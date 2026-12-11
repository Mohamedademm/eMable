<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Domain\RoleCatalog;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * security.yaml (role_hierarchy) et RoleCatalog::PLATFORM_ROLE_HIERARCHY doivent concorder.
 */
final class RoleHierarchyConsistencyTest extends KernelTestCase
{
    public function testSecurityHierarchyMatchesRoleCatalog(): void
    {
        $hierarchy = self::getContainer()->get('security.role_hierarchy');

        foreach ([...RoleCatalog::PLATFORM_ROLES, RoleCatalog::ROLE_USER] as $role) {
            $fromSecurity = $hierarchy->getReachableRoleNames([$role]);
            $fromCatalog = RoleCatalog::reachablePlatformRoles([$role]);
            sort($fromSecurity);
            sort($fromCatalog);

            self::assertSame($fromCatalog, $fromSecurity, $role);
        }
    }
}
