<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\Security;

use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Property\Domain\Property;

/**
 * Regle d'acces unique aux biens et a leurs annonces (L2-b), partagee par PropertyVoter et ListingVoter :
 *
 * - bien d'un particulier (sans agence) : son proprietaire a toutes les permissions "listing.*" (jamais la moderation) ;
 * - bien gere par une agence : UNIQUEMENT une adhesion a CETTE agence dont le role porte la permission
 *   (RoleCatalog). Le proprietaire nominal n'a aucun droit propre : un ancien membre perd l'acces ;
 * - tout autre utilisateur (autre particulier, autre agence) : refuse.
 */
final class PropertyAccess
{
    /** @var list<Permission> permissions d'un particulier sur ses propres biens */
    public const OWNER_PERMISSIONS = [
        Permission::ListingView,
        Permission::ListingCreate,
        Permission::ListingUpdate,
        Permission::ListingPublish,
        Permission::ListingDelete,
    ];

    public function __construct(private readonly MembershipRepository $memberships)
    {
    }

    public function grants(User $user, Permission $permission, Property $property): bool
    {
        if ($user->isClosed()) {
            return false;
        }

        $organization = $property->getOrganization();
        if (null === $organization) {
            return $property->isOwnedBy($user) && \in_array($permission, self::OWNER_PERMISSIONS, true);
        }

        $membership = $this->memberships->findOneForUserAndOrganization($user->getId(), $organization->getId());

        return null !== $membership && $membership->grants($permission);
    }
}
