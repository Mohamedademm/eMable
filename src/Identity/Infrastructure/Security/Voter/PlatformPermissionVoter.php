<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security\Voter;

use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Permissions de portee plateforme sans sujet : isGranted('admin.audit.view').
 * Accordees par les rôles ROLE_* du jeton (hierarchie de RoleCatalog).
 *
 * @extends Voter<string, null>
 */
final class PlatformPermissionVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return null === $subject && (Permission::tryFrom($attribute)?->isPlatformScoped() ?? false);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || $user->isClosed()) {
            return false;
        }

        return RoleCatalog::platformRolesGrant($token->getRoleNames(), Permission::from($attribute));
    }
}
