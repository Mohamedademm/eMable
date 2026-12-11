<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Shared\Domain\I18n\TranslatedName;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Equipement ou caracteristique (parking, ascenseur, piscine...).
 */
#[ORM\Entity]
#[ORM\Table(name: 'amenity')]
#[ORM\UniqueConstraint(name: 'uniq_amenity_code', columns: ['code'])]
class Amenity
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\Column(length: 40)]
        private string $code,
        #[ORM\Embedded(class: TranslatedName::class, columnPrefix: 'name_')]
        private TranslatedName $name,
        #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
        private int $sortOrder = 0,
        #[ORM\Column(options: ['default' => true])]
        private bool $active = true,
    ) {
        $this->id = ReferenceId::for('amenity', $code);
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

    public function isActive(): bool
    {
        return $this->active;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }
}
