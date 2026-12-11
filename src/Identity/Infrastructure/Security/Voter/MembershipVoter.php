<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security\Voter;

use App\Identity\Domain\Membership;
use App\Identity\Domain\OrganizationRole;
use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Actions sur l'adhesion d'un membre (lister, changer le role, retirer).
 *
 * Regles :
 * - l'acteur doit etre membre de la MEME organisation (aucun acces croise) ;
 * - VIEW : org.members.view ;
 * - REMOVE : soi-meme (quitter) ou org.members.manage + rang strictement superieur (owner : tous) ;
 * - CHANGE_ROLE : org.members.manage + rang superieur sur le role actuel ET autorise a attribuer le nouveau ;
 * - jamais de retrait/retrogradation du DERNIER owner.
 *
 * @extends Voter<string, Membership|MembershipRoleChange>
 */
final class MembershipVoter extends Voter
{
    public const VIEW = 'membership.view';
    public const REMOVE = 'membership.remove';
    public const CHANGE_ROLE = 'membership.change_role';

    public function __construct(private readonly MembershipRepository $memberships)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return match ($attribute) {
            self::VIEW, self::REMOVE => $subject instanceof Membership,
            self::CHANGE_ROLE => $subject instanceof MembershipRoleChange,
            default => false,
        };
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || $user->isClosed()) {
            return false;
        }

        $target = $subject instanceof MembershipRoleChange ? $subject->membership : $subject;
        $actor = $this->memberships->findOneForUserAndOrganization($user->getId(), $target->getOrganizationId());
        if (null === $actor) {
            $vote?->addReason('Actor is not a member of the target organization.');

            return false;
        }

        $isSelf = $actor->getId()->equals($target->getId());

        return match ($attribute) {
            self::VIEW => $actor->grants(Permission::OrgMembersView),
            self::REMOVE => $this->canRemove($actor, $target, $isSelf),
            self::CHANGE_ROLE => $subject instanceof MembershipRoleChange && $this->canChangeRole($actor, $target, $subject->newRole, $isSelf),
            default => false,
        };
    }

    private function canRemove(Membership $actor, Membership $target, bool $isSelf): bool
    {
        if ($target->isOwner() && $this->isLastOwner($target)) {
            return false;
        }
        if ($isSelf) {
            return true;
        }

        return $actor->grants(Permission::OrgMembersManage) && self::outranks($actor, $target);
    }

    private function canChangeRole(Membership $actor, Membership $target, OrganizationRole $newRole, bool $isSelf): bool
    {
        if ($newRole === $target->getRole()) {
            return false;
        }
        if ($target->isOwner() && $this->isLastOwner($target)) {
            return false;
        }
        if (!$actor->grants(Permission::OrgMembersManage)) {
            return false;
        }
        // Seul un owner peut modifier son propre role (et seulement s'il reste un autre owner).
        if ($isSelf && !$actor->isOwner()) {
            return false;
        }
        if (!$isSelf && !self::outranks($actor, $target)) {
            return false;
        }

        return RoleCatalog::canAssignOrganizationRole($actor->getRole(), $newRole);
    }

    private static function outranks(Membership $actor, Membership $target): bool
    {
        return $actor->isOwner() || $actor->getRole()->rank() > $target->getRole()->rank();
    }

    private function isLastOwner(Membership $target): bool
    {
        return $this->memberships->countOwners($target->getOrganizationId()) <= 1;
    }
}
