<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Identity\Domain\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Journal metier des changements de statut d'une annonce : une ligne a la creation (from = null) puis
 * une par transition (cahier §4.3, §6). Complementaire de audit_log (qui est transverse et append-only).
 */
#[ORM\Entity]
#[ORM\Table(name: 'listing_status_history')]
#[ORM\Index(name: 'idx_listing_status_history_listing_time', columns: ['listing_id', 'occurred_at'])]
class ListingStatusHistory
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Listing::class, inversedBy: 'statusHistory')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Listing $listing,
        #[ORM\Column(length: 20, nullable: true, enumType: ListingStatus::class)]
        private ?ListingStatus $fromStatus,
        #[ORM\Column(length: 20, enumType: ListingStatus::class)]
        private ListingStatus $toStatus,
        #[ORM\Column(length: 30, nullable: true, enumType: ListingTransition::class)]
        private ?ListingTransition $transition,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $actor,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $reason,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $occurredAt,
    ) {
        $this->id = Uuid::v7();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getListing(): Listing
    {
        return $this->listing;
    }

    public function getFromStatus(): ?ListingStatus
    {
        return $this->fromStatus;
    }

    public function getToStatus(): ListingStatus
    {
        return $this->toStatus;
    }

    public function getTransition(): ?ListingTransition
    {
        return $this->transition;
    }

    /**
     * Null pour une transition systeme (controle automatique, expiration) ou un acteur dont le compte a disparu.
     */
    public function getActor(): ?User
    {
        return $this->actor;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
