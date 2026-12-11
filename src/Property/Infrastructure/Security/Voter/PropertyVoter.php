<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\Security\Voter;

use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Property\Domain\Property;
use App\Property\Infrastructure\Security\PropertyAccess;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Acces a un bien (jamais public : un bien est une donnee de gestion ; le public voit des annonces).
 * Attributs : listing.view / create / update / publish / delete. La moderation ne donne AUCUN droit sur le bien.
 *
 * @extends Voter<string, Property>
 */
final class PropertyVoter extends Voter
{
    public function __construct(private readonly PropertyAccess $access)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Property && ListingVoter::isManagementPermission(Permission::tryFrom($attribute));
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            $vote?->addReason('Authentication required.');

            return false;
        }

        if (!$this->access->grants($user, Permission::from($attribute), $subject)) {
            $vote?->addReason('Not the owner of this property and no role granting this permission in its agency.');

            return false;
        }

        return true;
    }
}
