<?php

declare(strict_types=1);

namespace App\Identity\Domain;

use App\Identity\Domain\Exception\IdentityError;
use App\Identity\Infrastructure\Doctrine\Repository\InvitationRepository;
use App\Shared\Domain\OrganizationOwned;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Invitation a rejoindre une organisation. Le jeton (256 bits) n'est JAMAIS stocke :
 * seule son empreinte SHA-256 l'est ; le clair est renvoye une fois par issue()
 * pour etre mis dans le lien de l'e-mail. Expiration : 7 jours.
 */
#[ORM\Entity(repositoryClass: InvitationRepository::class)]
#[ORM\Table(name: 'invitation')]
#[ORM\UniqueConstraint(name: 'uniq_invitation_token_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_invitation_org', columns: ['organization_id'])]
class Invitation implements OrganizationOwned
{
    public const TTL = 'P7D';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $acceptedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    private function __construct(
        #[ORM\ManyToOne(targetEntity: Organization::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Organization $organization,
        #[ORM\Column(length: EmailAddress::MAX_LENGTH)]
        private string $email,
        #[ORM\Column(length: 20, enumType: OrganizationRole::class)]
        private OrganizationRole $role,
        #[ORM\Column(length: 64, options: ['fixed' => true])]
        private string $tokenHash,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $invitedBy,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->expiresAt = $createdAt->add(new \DateInterval(self::TTL));
    }

    /**
     * @return array{0: self, 1: string} l'invitation et le jeton en clair (a n'utiliser que pour l'e-mail)
     */
    public static function issue(
        Organization $organization,
        string $email,
        OrganizationRole $role,
        ?User $invitedBy,
        \DateTimeImmutable $now,
    ): array {
        $token = bin2hex(random_bytes(32));

        return [
            new self($organization, EmailAddress::normalize($email), $role, self::hashToken($token), $invitedBy, $now),
            $token,
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function matchesToken(string $token): bool
    {
        return hash_equals($this->tokenHash, self::hashToken($token));
    }

    /**
     * Acceptation : verifie jeton, statut, expiration et adresse, puis cree l'adhesion.
     * L'appelant persiste la Membership (et gere une adhesion deja existante).
     */
    public function accept(string $token, User $user, \DateTimeImmutable $now): Membership
    {
        if (!$this->matchesToken($token)) {
            throw IdentityError::invitationInvalidToken();
        }
        if (null !== $this->revokedAt) {
            throw IdentityError::invitationRevoked();
        }
        if (null !== $this->acceptedAt) {
            throw IdentityError::invitationAlreadyAccepted();
        }
        if ($this->isExpired($now)) {
            throw IdentityError::invitationExpired();
        }
        if (!hash_equals($this->email, $user->getEmail())) {
            throw IdentityError::invitationEmailMismatch();
        }

        $this->acceptedAt = $now;

        return new Membership($user, $this->organization, $this->role, $now);
    }

    public function revoke(\DateTimeImmutable $now): void
    {
        if (null === $this->acceptedAt) {
            $this->revokedAt ??= $now;
        }
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }

    public function isPending(\DateTimeImmutable $now): bool
    {
        return null === $this->acceptedAt && null === $this->revokedAt && !$this->isExpired($now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOrganization(): Organization
    {
        return $this->organization;
    }

    public function getOrganizationId(): Uuid
    {
        return $this->organization->getId();
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getRole(): OrganizationRole
    {
        return $this->role;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getInvitedBy(): ?User
    {
        return $this->invitedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getAcceptedAt(): ?\DateTimeImmutable
    {
        return $this->acceptedAt;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }
}
