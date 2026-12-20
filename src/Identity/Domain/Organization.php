<?php

declare(strict_types=1);

namespace App\Identity\Domain;

use App\Identity\Domain\Exception\IdentityError;
use App\Identity\Infrastructure\Doctrine\Repository\OrganizationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Organisation (agence immobiliere). L'acces est controle par OrganizationVoter
 * via l'adhesion (Membership) de l'utilisateur.
 */
#[ORM\Entity(repositoryClass: OrganizationRepository::class)]
#[ORM\Table(name: 'organization')]
#[ORM\UniqueConstraint(name: 'uniq_organization_slug', columns: ['slug'])]
class Organization
{
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    public const PUBLIC_DESCRIPTION_MAX = 2000;
    public const PUBLIC_AREAS_MAX = 300;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 80)]
    private string $slug;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    // --- Profil PUBLIC (Lot 4.B, L4-j) : OPT-IN. Faux par defaut ; rien n'est lu par le public tant qu'un administrateur d'agence ne l'a pas active. ---

    #[ORM\Column(options: ['default' => false])]
    private bool $publicProfileEnabled = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $publicDescription = null;

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $publicAreas = null;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $logoKey = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $logoMimeType = null;

    public function __construct(string $name, string $slug, \DateTimeImmutable $createdAt)
    {
        $this->id = Uuid::v7();
        $this->rename($name);
        if (1 !== preg_match(self::SLUG_PATTERN, $slug) || \strlen($slug) > 80) {
            throw IdentityError::invalidSlug();
        }
        $this->slug = $slug;
        $this->createdAt = $createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > 120) {
            throw IdentityError::invalidOrganizationName();
        }
        $this->name = $name;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isPublicProfileEnabled(): bool
    {
        return $this->publicProfileEnabled;
    }

    public function getPublicDescription(): ?string
    {
        return $this->publicDescription;
    }

    public function getPublicAreas(): ?string
    {
        return $this->publicAreas;
    }

    public function getLogoKey(): ?string
    {
        return $this->logoKey;
    }

    public function getLogoMimeType(): ?string
    {
        return $this->logoMimeType;
    }

    /**
     * Profil public. Le texte est DEJA nettoye par OrganizationProfileService (caracteres de controle, espaces) ; l'entite
     * ne fait que garder les bornes de la base. L'activation est un choix explicite de l'administrateur d'agence.
     */
    public function changePublicProfile(bool $enabled, ?string $description, ?string $areas): void
    {
        if (null !== $description && mb_strlen($description) > self::PUBLIC_DESCRIPTION_MAX) {
            throw new \InvalidArgumentException('Public description is too long.');
        }
        if (null !== $areas && mb_strlen($areas) > self::PUBLIC_AREAS_MAX) {
            throw new \InvalidArgumentException('Public areas are too long.');
        }

        $this->publicProfileEnabled = $enabled;
        $this->publicDescription = $description;
        $this->publicAreas = $areas;
    }

    public function changeLogo(string $key, string $mimeType): void
    {
        $this->logoKey = $key;
        $this->logoMimeType = $mimeType;
    }

    public function removeLogo(): void
    {
        $this->logoKey = null;
        $this->logoMimeType = null;
    }
}
