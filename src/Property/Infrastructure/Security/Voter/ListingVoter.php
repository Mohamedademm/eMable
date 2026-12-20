<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\Security\Voter;

use App\Identity\Domain\Permission;
use App\Identity\Domain\RoleCatalog;
use App\Identity\Domain\User;
use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatus;
use App\Property\Infrastructure\Security\PropertyAccess;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Acces a une annonce (garde des transitions du cycle de vie, ListingTransition::requiredPermission()) :
 *
 * - listing.view : public pour une annonce publiee/reservee ; sinon gestionnaires du bien (PropertyAccess) ou
 *   moderateur (hors brouillons et annonces supprimees) ; une annonce supprimee n'est visible de personne ;
 * - listing.create / update / publish / delete : gestionnaires du bien uniquement (PropertyAccess) ;
 * - listing.moderate : role plateforme moderateur, sur les annonces qui ont quitte le brouillon, hors conflit d interets (annonce qu il gere lui-meme).
 *   La moderation ne donne PAS le droit de modifier le contenu (update refuse).
 *
 * @extends Voter<string, Listing>
 */
final class ListingVoter extends Voter
{
    public function __construct(private readonly PropertyAccess $access, private readonly ClockInterface $clock)
    {
    }

    /**
     * Permissions de gestion d'un bien/annonce par ses gestionnaires (hors moderation).
     */
    public static function isManagementPermission(?Permission $permission): bool
    {
        return null !== $permission && \in_array($permission, PropertyAccess::OWNER_PERMISSIONS, true);
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        if (!$subject instanceof Listing) {
            return false;
        }
        $permission = Permission::tryFrom($attribute);

        return self::isManagementPermission($permission) || Permission::ListingModerate === $permission;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $permission = Permission::from($attribute);
        $user = $token->getUser();

        if (ListingStatus::Deleted === $subject->getStatus()) {
            $vote?->addReason('The listing was deleted.');

            return false;
        }

        // Publique = publiee/reservee ET non expiree : passe expires_at, seuls les gestionnaires et moderateurs la voient encore.
        if (Permission::ListingView === $permission && $subject->isPubliclyVisibleAt($this->clock->now())) {
            return true;
        }

        if (!$user instanceof User || $user->isClosed()) {
            $vote?->addReason('Authentication required.');

            return false;
        }

        if (Permission::ListingModerate === $permission) {
            return $this->moderates($token, $user, $subject, $vote);
        }

        if ($this->access->grants($user, $permission, $subject->getProperty())) {
            return true;
        }

        if (Permission::ListingView === $permission && $this->moderates($token, $user, $subject, null)) {
            return true;
        }

        $vote?->addReason('Not a manager of this listing and no moderation role.');

        return false;
    }

    private function moderates(TokenInterface $token, User $user, Listing $listing, ?Vote $vote): bool
    {
        if (!RoleCatalog::platformRolesGrant($token->getRoleNames(), Permission::ListingModerate)) {
            $vote?->addReason('No moderation role.');

            return false;
        }
        if (!$listing->getStatus()->isVisibleToModerators()) {
            $vote?->addReason('Drafts are private to their authors.');

            return false;
        }
        // Conflit d'interets : on ne modere pas ses propres annonces (ni celles de son agence).
        if ($this->access->grants($user, Permission::ListingView, $listing->getProperty())) {
            $vote?->addReason('Moderators cannot moderate listings they manage themselves.');

            return false;
        }

        return true;
    }
}
