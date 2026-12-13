<?php

declare(strict_types=1);

namespace App\Identity\Domain;

/**
 * Catalogue des rôles = ensembles de permissions (L1-a), declare en code.
 *
 * - Rôles d'organisation : cumulatifs (owner > manager > agent > assistant).
 * - Rôles plateforme : hierarchie PLATFORM_ROLE_HIERARCHY, qui DOIT etre identique a
 *   security.role_hierarchy (verifie par un test d'integration).
 */
final class RoleCatalog
{
    public const ROLE_USER = 'ROLE_USER';
    public const ROLE_MODERATOR = 'ROLE_MODERATOR';
    public const ROLE_SUPPORT = 'ROLE_SUPPORT';
    public const ROLE_ADMIN = 'ROLE_ADMIN';
    public const ROLE_SUPER_ADMIN = 'ROLE_SUPER_ADMIN';

    /** Rôles plateforme attribuables a un User (ROLE_USER est implicite). */
    public const PLATFORM_ROLES = [
        self::ROLE_MODERATOR,
        self::ROLE_SUPPORT,
        self::ROLE_ADMIN,
        self::ROLE_SUPER_ADMIN,
    ];

    public const PLATFORM_ROLE_HIERARCHY = [
        self::ROLE_ADMIN => [self::ROLE_MODERATOR, self::ROLE_SUPPORT],
        self::ROLE_SUPER_ADMIN => [self::ROLE_ADMIN],
    ];

    /** Rôles pour lesquels le MFA (TOTP) est obligatoire. */
    public const MFA_REQUIRED_ROLES = [self::ROLE_ADMIN, self::ROLE_SUPER_ADMIN];

    private const ORGANIZATION_OWN_PERMISSIONS = [
        'assistant' => [
            Permission::OrgView,
            Permission::OrgMembersView,
            Permission::ListingView,
            Permission::LeadView,
        ],
        'agent' => [
            Permission::ListingCreate,
            Permission::ListingUpdate,
            Permission::LeadManage,
        ],
        'manager' => [
            Permission::ListingPublish,
            Permission::ListingDelete,
            Permission::OrgMembersManage,
            Permission::OrgInvitationsManage,
        ],
        'owner' => [
            Permission::OrgUpdate,
            Permission::OrgDelete,
        ],
    ];

    private const ORGANIZATION_INHERITS = [
        'assistant' => null,
        'agent' => 'assistant',
        'manager' => 'agent',
        'owner' => 'manager',
    ];

    /**
     * Lot 3 (L3-e) : `admin.access` et le tableau de bord pour tout role de support/moderation ; moderation = ecrans de
     * moderation ; ADMIN = utilisateurs, organisations, referentiels, consultation d'audit (sans IP) ; SUPER_ADMIN seul =
     * roles, parametres, drapeaux, adresses IP de l'audit (moindre privilege : a confirmer par le commanditaire).
     */
    private const PLATFORM_OWN_PERMISSIONS = [
        self::ROLE_MODERATOR => [
            Permission::ListingModerate,
            Permission::AdminAccess,
            Permission::AdminDashboardView,
            Permission::AdminModerationView,
            Permission::AdminModerationDecide,
        ],
        self::ROLE_SUPPORT => [
            Permission::AdminAccess,
            Permission::AdminDashboardView,
            Permission::AdminUsersView,
            Permission::AdminOrganizationsView,
        ],
        self::ROLE_ADMIN => [
            Permission::AdminUsersManage,
            Permission::AdminOrganizationsManage,
            Permission::AdminAuditView,
            Permission::AdminReferentialsManage,
        ],
        self::ROLE_SUPER_ADMIN => [
            Permission::AdminRolesManage,
            Permission::AdminSettingsManage,
            Permission::AdminFlagsManage,
            Permission::AdminAuditViewIp,
        ],
    ];

    /**
     * @return list<Permission> permissions cumulees du role
     */
    public static function organizationPermissions(OrganizationRole $role): array
    {
        $permissions = [];
        for ($current = $role->value; null !== $current; $current = self::ORGANIZATION_INHERITS[$current]) {
            foreach (self::ORGANIZATION_OWN_PERMISSIONS[$current] as $permission) {
                $permissions[] = $permission;
            }
        }

        return $permissions;
    }

    public static function organizationRoleGrants(OrganizationRole $role, Permission $permission): bool
    {
        return $permission->isOrganizationScoped()
            && \in_array($permission, self::organizationPermissions($role), true);
    }

    /**
     * Developpe des rôles selon PLATFORM_ROLE_HIERARCHY (equivalent de RoleHierarchy).
     *
     * @param iterable<string> $roles
     *
     * @return list<string>
     */
    public static function reachablePlatformRoles(iterable $roles): array
    {
        $reachable = [];
        $queue = [...$roles];
        while ([] !== $queue) {
            $role = array_shift($queue);
            if (isset($reachable[$role])) {
                continue;
            }
            $reachable[$role] = true;
            foreach (self::PLATFORM_ROLE_HIERARCHY[$role] ?? [] as $child) {
                $queue[] = $child;
            }
        }

        return array_keys($reachable);
    }

    /**
     * @param iterable<string> $roles rôles de l'utilisateur (la hierarchie est appliquee ici)
     */
    public static function platformRolesGrant(iterable $roles, Permission $permission): bool
    {
        if (!$permission->isPlatformScoped()) {
            return false;
        }

        foreach (self::reachablePlatformRoles($roles) as $role) {
            if (\in_array($permission, self::PLATFORM_OWN_PERMISSIONS[$role] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Permission> permissions propres + heritees du role plateforme
     */
    public static function platformPermissions(string $role): array
    {
        $permissions = [];
        foreach (self::reachablePlatformRoles([$role]) as $reachable) {
            foreach (self::PLATFORM_OWN_PERMISSIONS[$reachable] ?? [] as $permission) {
                $permissions[] = $permission;
            }
        }

        return $permissions;
    }

    /**
     * Vrai si l'un des roles (hierarchie appliquee) est un role plateforme : seuls ceux-la entrent dans le back-office
     * et y exigent un 2e facteur (L3-e). Distinct de requiresMfa(), qui reste la regle globale du Lot 1.
     *
     * @param iterable<string> $roles
     */
    public static function hasPlatformRole(iterable $roles): bool
    {
        return [] !== array_intersect(self::reachablePlatformRoles($roles), self::PLATFORM_ROLES);
    }

    public static function isPlatformRole(string $role): bool
    {
        return \in_array($role, self::PLATFORM_ROLES, true);
    }

    /**
     * Un owner peut attribuer n'importe quel role (y compris owner) ;
     * les autres seulement un role strictement inferieur au leur.
     */
    public static function canAssignOrganizationRole(OrganizationRole $actor, OrganizationRole $target): bool
    {
        return OrganizationRole::Owner === $actor || $actor->rank() > $target->rank();
    }

    /**
     * @param iterable<string> $roles
     */
    public static function requiresMfa(iterable $roles): bool
    {
        return [] !== array_intersect(self::reachablePlatformRoles($roles), self::MFA_REQUIRED_ROLES);
    }
}
