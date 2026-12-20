<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Shared\Domain\I18n\TranslatedName;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Ville / delegation d'un gouvernorat. Code lisible unique (slug).
 */
#[ORM\Entity]
#[ORM\Table(name: 'city')]
#[ORM\UniqueConstraint(name: 'uniq_city_code', columns: ['code'])]
#[ORM\Index(name: 'idx_city_region', columns: ['region_id'])]
class City
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Region::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private Region $region,
        #[ORM\Column(length: 80)]
        private string $code,
        #[ORM\Embedded(class: TranslatedName::class, columnPrefix: 'name_')]
        private TranslatedName $name,
        #[ORM\Column(options: ['default' => true])]
        private bool $active = true,
    ) {
        $this->id = ReferenceId::for('city', $code);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getRegion(): Region
    {
        return $this->region;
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
