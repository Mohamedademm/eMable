<?php

declare(strict_types=1);

namespace App\Tests\Unit\Admin\Shell;

use App\Admin\Shell\Infrastructure\AdminArea;
use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Matrice role x permission du back-office (L3-e), ECRITE A LA MAIN (independante de la table de RoleCatalog), et
 * reconnaissance des chemins d'administration par la garde.
 */
final class BackOfficePermissionsTest extends TestCase
{
    /** Permissions du Lot 3 : valeur => roles qui l'ont (hierarchie ADMIN > MODERATOR, SUPPORT ; SUPER_ADMIN > ADMIN comprise). */
    private const MATRIX = [
        'admin.access' => ['ROLE_MODERATOR', 'ROLE_SUPPORT', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'admin.dashboard.view' => ['ROLE_MODERATOR', 'ROLE_SUPPORT', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'admin.moderation.view' => ['ROLE_MODERATOR', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'admin.moderation.decide' => ['ROLE_MODERATOR', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'listing.moderate' => ['ROLE_MODERATOR', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'admin.users.view' => ['ROLE_SUPPORT', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'admin.users.manage' => ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'admin.referentials.manage' => ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'admin.audit.view' => ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
        'admin.settings.manage' => ['ROLE_SUPER_ADMIN'],
        'admin.flags.manage' => ['ROLE_SUPER_ADMIN'],
        'admin.audit.view_ip' => ['ROLE_SUPER_ADMIN'],
        'admin.roles.manage' => ['ROLE_SUPER_ADMIN'],
    ];

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function cells(): iterable
    {
        foreach (self::MATRIX as $permission => $roles) {
            foreach ([...RoleCatalog::PLATFORM_ROLES, 'ROLE_USER'] as $role) {
                yield $permission.' x '.$role => [$permission, $role, \in_array($role, $roles, true)];
            }
        }
    }

    #[DataProvider('cells')]
    public function testRoleGrantsExactlyTheExpectedPermissions(string $permission, string $role, bool $expected): void
    {
        $enum = Permission::from($permission);

        self::assertTrue($enum->isPlatformScoped());
        self::assertSame($expected, RoleCatalog::platformRolesGrant([$role], $enum));
    }

    public function testEveryNewPermissionIsGrantedByAtLeastOneRoleAndNeverToOrganizationRoles(): void
    {
        foreach ([Permission::AdminAccess, Permission::AdminDashboardView, Permission::AdminModerationView, Permission::AdminModerationDecide, Permission::AdminReferentialsManage, Permission::AdminSettingsManage, Permission::AdminFlagsManage, Permission::AdminAuditViewIp] as $permission) {
            self::assertTrue($permission->isPlatformScoped(), $permission->value);
            self::assertFalse($permission->isOrganizationScoped(), $permission->value);
            self::assertTrue(RoleCatalog::platformRolesGrant(['ROLE_SUPER_ADMIN'], $permission), $permission->value);
        }
    }

    public function testOnlyPlatformRolesEnterTheBackOffice(): void
    {
        self::assertFalse(RoleCatalog::hasPlatformRole(['ROLE_USER']));
        self::assertFalse(RoleCatalog::hasPlatformRole([]));
        foreach (RoleCatalog::PLATFORM_ROLES as $role) {
            self::assertTrue(RoleCatalog::hasPlatformRole(['ROLE_USER', $role]), $role);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function paths(): iterable
    {
        yield 'localised admin' => ['/fr/admin', true];
        yield 'localised sub page' => ['/ar/admin/settings', true];
        yield 'bare admin probe' => ['/admin/_probe', true];
        yield 'encoded letter' => ['/fr/%61dmin/audit', true];
        yield 'upper case' => ['/EN/ADMIN', true];
        yield 'double slash' => ['//fr//admin', true];
        yield 'admin prefix only in a word' => ['/fr/administration', false];
        yield 'account' => ['/fr/account/security', false];
        yield 'listing named admin' => ['/fr/listings/admin', false];
    }

    #[DataProvider('paths')]
    public function testAdminAreaDetection(string $path, bool $expected): void
    {
        $request = Request::create($path);

        self::assertSame($expected, AdminArea::isAdminPath($request), $path);
    }
}
