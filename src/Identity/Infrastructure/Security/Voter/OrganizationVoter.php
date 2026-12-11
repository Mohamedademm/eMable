<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security\Voter;

use App\Identity\Domain\Organization;
use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Shared\Domain\OrganizationOwned;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Uid\Uuid;

/**
 * Permissions de portee organisation (Permission::isOrganizationScoped) sur une
 * Organization ou toute donnee OrganizationOwned : accordees si l'utilisateur a une
 * adhesion DANS L'ORGANISATION DU SUJET dont le role porte la permission.
 *
 * Exception plateforme, en lecture seule : admin.organizations.view => org.view et org.members.view.
 *
 * @extends Voter<string, Organization|OrganizationOwned>
 */
final class OrganizationVoter extends Voter
{
    private const PLATFORM_READ = [Permission::OrgView, Permission::OrgMembersView];

    public function __construct(private readonly MembershipRepository $memberships)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        $permission = Permission::tryFrom($attribute);

        return null !== $permission
            && $permission->isOrganizationScoped()
            && ($subject instanceof Organization || $subject instanceof OrganizationOwned);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || $user->isClosed()) {
            $vote?->addReason('Not an active user.');

            return false;
        }

        $permission = Permission::from($attribute);
        $organizationId = self::organizationIdOf($subject);

        $membership = $this->memberships->findOneForUserAndOrganization($user->getId(), $organizationId);
        if (null !== $membership && $membership->grants($permission)) {
            return true;
        }

        if (\in_array($permission, self::PLATFORM_READ, true)
            && RoleCatalog::platformRolesGrant($token->getRoleNames(), Permission::AdminOrganizationsView)
        ) {
            return true;
        }

        $vote?->addReason(null === $membership ? 'No membership in the subject organization.' : 'Role does not grant this permission.');

        return false;
    }

    private static function organizationIdOf(Organization|OrganizationOwned $subject): Uuid
    {
        return $subject instanceof Organization ? $subject->getId() : $subject->getOrganizationId();
    }
}
