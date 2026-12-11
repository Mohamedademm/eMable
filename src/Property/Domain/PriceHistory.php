<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Identity\Domain\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une ligne a la creation de l'annonce puis une par changement de prix effectif (cahier §4.3, §6).
 * Aucun setter : l'historique ne se reecrit pas.
 */
#[ORM\Entity]
#[ORM\Table(name: 'price_history')]
#[ORM\Index(name: 'idx_price_history_listing_time', columns: ['listing_id', 'changed_at'])]
class PriceHistory
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 20, enumType: PriceMode::class)]
    private PriceMode $mode;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $amount;

    #[ORM\Column(length: 3, nullable: true)]
    private ?string $currency;

    #[ORM\Column(length: 10, nullable: true, enumType: RentPeriod::class)]
    private ?RentPeriod $period;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Listing::class, inversedBy: 'priceHistory')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Listing $listing,
        Price $price,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $changedBy,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $changedAt,
    ) {
        $this->id = Uuid::v7();
        $this->mode = $price->mode;
        $this->amount = $price->amount();
        $this->currency = $price->currency();
        $this->period = $price->period;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getListing(): Listing
    {
        return $this->listing;
    }

    public function getPrice(): Price
    {
        return Price::fromParts($this->mode, $this->amount, $this->currency, $this->period);
    }

    public function getChangedBy(): ?User
    {
        return $this->changedBy;
    }

    public function getChangedAt(): \DateTimeImmutable
    {
        return $this->changedAt;
    }
}
