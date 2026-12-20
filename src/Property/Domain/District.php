<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Shared\Domain\I18n\TranslatedName;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Quartier d'une ville. Code lisible unique (slug).
 */
#[ORM\Entity]
#[ORM\Table(name: 'district')]
#[ORM\UniqueConstraint(name: 'uniq_district_code', columns: ['code'])]
#[ORM\Index(name: 'idx_district_city', columns: ['city_id'])]
class District
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: City::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private City $city,
        #[ORM\Column(length: 100)]
        private string $code,
        #[ORM\Embedded(class: TranslatedName::class, columnPrefix: 'name_')]
        private TranslatedName $name,
        #[ORM\Column(options: ['default' => true])]
        private bool $active = true,
    ) {
        $this->id = ReferenceId::for('district', $code);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCity(): City
    {
        return $this->city;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): TranslatedName
    {
        return $this->name;
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}
