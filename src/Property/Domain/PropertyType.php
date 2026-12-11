<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Shared\Domain\I18n\TranslatedName;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Type de bien parametrable (appartement, villa, terrain, local commercial...). Seuls les types actifs sont proposes.
 */
#[ORM\Entity]
#[ORM\Table(name: 'property_type')]
#[ORM\UniqueConstraint(name: 'uniq_property_type_code', columns: ['code'])]
class PropertyType
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\Column(length: 40)]
        private string $code,
        #[ORM\Embedded(class: TranslatedName::class, columnPrefix: 'name_')]
        private TranslatedName $name,
        #[ORM\Column(length: 20, enumType: PropertyCategory::class)]
        private PropertyCategory $category,
        #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
        private int $sortOrder = 0,
        #[ORM\Column(options: ['default' => true])]
        private bool $active = true,
    ) {
        $this->id = ReferenceId::for('property_type', $code);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): TranslatedName
    {
        return $this->name;
    }

    public function getCategory(): PropertyCategory
    {
        return $this->category;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }
}
