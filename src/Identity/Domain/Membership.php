<?php

declare(strict_types=1);

namespace App\Identity\Domain;

use App\Identity\Infrastructure\Doctrine\Repository\MembershipRepository;
use App\Shared\Domain\OrganizationOwned;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Adhesion d'un utilisateur a une organisation, avec son role. Unique (user, organization).
 * Soumise au filtre d'organisation (OrganizationOwned).
 */
#[ORM\Entity(repositoryClass: MembershipRepository::class)]
#[ORM\Table(name: 'membership')]
#[ORM\UniqueConstraint(name: 'uniq_membership_user_org', columns: ['user_id', 'organization_id'])]
#[ORM\Index(name: 'idx_membership_org', columns: ['organization_id'])]
class Membership implements OrganizationOwned
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $joinedAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\ManyToOne(targetEntity: Organization::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Organization $organization,
        #[ORM\Column(length: 20, enumType: OrganizationRole::class)]
        private OrganizationRole $role,
        \DateTimeImmutable $joinedAt,
    ) {
        $this->id = Uuid::v7();
        $this->joinedAt = $joinedAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getOrganization(): Organization
    {
        return $this->organization;
    }

    public function getOrganizationId(): Uuid
    {
        return $this->organization->getId();
    }

    public function getRole(): OrganizationRole
    {
        return $this->role;
    }

    /**
     * L'autorisation (qui peut attribuer quel role, dernier owner) est verifiee
     * par MembershipVoter / le service applicatif AVANT l'appel.
     */
    public function changeRole(OrganizationRole $role): void
    {
        $this->role = $role;
    }

    public function isOwner(): bool
    {
        return OrganizationRole::Owner === $this->role;
    }

    public function grants(Permission $permission): bool
    {
        return RoleCatalog::organizationRoleGrants($this->role, $permission);
    }

    public function getJoinedAt(): \DateTimeImmutable
    {
        return $this->joinedAt;
    }
}
