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
 * Actions sur un compte utilisateur.
 *
 * - VIEW : soi-meme ou admin.users.view ;
 * - EDIT / CLOSE : soi-meme, ou admin.users.manage (un super-admin n'est gere que par un super-admin) ;
 * - MANAGE_ROLES : admin.roles.manage, jamais sur soi-meme (pas d'auto-modification de privileges).
 * Compte cible ferme : seule la lecture reste possible.
 *
 * @extends Voter<string, User>
 */
final class UserVoter extends Voter
{
    public const VIEW = 'user.view';
    public const EDIT = 'user.edit';
    public const CLOSE = 'user.close';
    public const MANAGE_ROLES = 'user.manage_roles';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof User
            && \in_array($attribute, [self::VIEW, self::EDIT, self::CLOSE, self::MANAGE_ROLES], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof User || $actor->isClosed()) {
            return false;
        }

        $roles = $token->getRoleNames();
        $isSelf = $actor->getId()->equals($subject->getId());

        if (self::VIEW === $attribute) {
            return $isSelf || RoleCatalog::platformRolesGrant($roles, Permission::AdminUsersView);
        }

        if ($subject->isClosed()) {
            $vote?->addReason('Target account is closed.');

            return false;
        }

        if (self::MANAGE_ROLES === $attribute) {
            return !$isSelf && RoleCatalog::platformRolesGrant($roles, Permission::AdminRolesManage);
        }

        // EDIT, CLOSE
        if ($isSelf) {
            return true;
        }
        if (!RoleCatalog::platformRolesGrant($roles, Permission::AdminUsersManage)) {
            return false;
        }
        if (\in_array(RoleCatalog::ROLE_SUPER_ADMIN, $subject->getRoles(), true)) {
            return RoleCatalog::platformRolesGrant($roles, Permission::AdminRolesManage);
        }

        return true;
    }
}
