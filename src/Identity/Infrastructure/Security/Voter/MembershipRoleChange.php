<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security\Voter;

use App\Identity\Domain\Membership;
use App\Identity\Domain\OrganizationRole;

/**
 * Sujet de l'attribut MembershipVoter::CHANGE_ROLE : l'autorisation depend du role vise.
 */
final readonly class MembershipRoleChange
{
    public function __construct(
        public Membership $membership,
        public OrganizationRole $newRole,
    ) {
    }
}
