<?php

declare(strict_types=1);

namespace App\Property\Domain;

use Doctrine\ORM\Mapping as ORM;

/**
 * Equipement present dans un bien (cle composite bien + equipement : pas de doublon possible).
 */
#[ORM\Entity]
#[ORM\Table(name: 'property_amenity')]
#[ORM\Index(name: 'idx_property_amenity_amenity', columns: ['amenity_id'])]
class PropertyAmenity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: Property::class, inversedBy: 'amenities')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Property $property,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: Amenity::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private Amenity $amenity,
    ) {
    }

    public function getProperty(): Property
    {
        return $this->property;
    }

    public function getAmenity(): Amenity
    {
        return $this->amenity;
    }
}
