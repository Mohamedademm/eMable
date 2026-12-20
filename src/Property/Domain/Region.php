<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Shared\Domain\I18n\TranslatedName;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Region = gouvernorat en Tunisie. Code ISO 3166-2 (ex. TN-11).
 */
#[ORM\Entity]
#[ORM\Table(name: 'region')]
#[ORM\UniqueConstraint(name: 'uniq_region_code', columns: ['code'])]
#[ORM\Index(name: 'idx_region_country', columns: ['country_id'])]
class Region
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Country::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private Country $country,
        #[ORM\Column(length: 12)]
        private string $code,
        #[ORM\Embedded(class: TranslatedName::class, columnPrefix: 'name_')]
        private TranslatedName $name,
        #[ORM\Column(options: ['default' => true])]
        private bool $active = true,
    ) {
        $this->id = ReferenceId::for('region', $code);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCountry(): Country
    {
        return $this->country;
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
