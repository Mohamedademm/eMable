<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Identity\Domain\Organization;
use App\Identity\Domain\User;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Infrastructure\Doctrine\Repository\PropertyRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Bien immobilier : decrit l'OBJET (type, lieu, surfaces, equipements). L'operation, le prix et le statut
 * vivent sur Listing (L2-a).
 *
 * Propriete (L2-b) :
 * - organization = null  => bien d'un particulier : seul `owner` y accede ;
 * - organization defini  => bien gere par une agence : l'acces passe UNIQUEMENT par l'adhesion a cette agence
 *   (un ancien membre devenu "owner" nominal perd tout acces). `owner` reste le responsable identifiable (cahier §6).
 *
 * Volontairement NON soumis au filtre SQL d'organisation (OrganizationOwned) : ce filtre masquerait au particulier
 * ses propres biens (organization_id nul). L'isolation repose sur PropertyRepository (requetes explicites) + PropertyVoter,
 * avec tests d'acces croises.
 *
 * Contraintes en base (migration) : coordonnees completes et dans leurs bornes, surfaces positives.
 */
#[ORM\Entity(repositoryClass: PropertyRepository::class)]
#[ORM\Table(name: 'property')]
#[ORM\UniqueConstraint(name: 'uniq_property_reference', columns: ['reference'])]
#[ORM\Index(name: 'idx_property_owner', columns: ['owner_id'])]
#[ORM\Index(name: 'idx_property_organization', columns: ['organization_id'])]
#[ORM\Index(name: 'idx_property_city_type', columns: ['city_id', 'type_id'])]
#[ORM\Index(name: 'idx_property_district', columns: ['district_id'])]
class Property
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: PropertyType::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private PropertyType $type;

    #[ORM\ManyToOne(targetEntity: City::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private City $city;

    #[ORM\ManyToOne(targetEntity: District::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?District $district = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $addressLine = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 9, scale: 6, nullable: true)]
    private ?string $latitude = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 9, scale: 6, nullable: true)]
    private ?string $longitude = null;

    /** Par defaut l'adresse precise n'est PAS publique (cahier §6) : le proprietaire choisit de la montrer. */
    #[ORM\Column(options: ['default' => true])]
    private bool $hideExactAddress = true;

    #[ORM\Column(nullable: true)]
    private ?int $livingArea = null;

    #[ORM\Column(nullable: true)]
    private ?int $landArea = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $rooms = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $bedrooms = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $bathrooms = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $floor = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $yearBuilt = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $newBuild = false;

    /** @var Collection<int, PropertyAmenity> */
    #[ORM\OneToMany(targetEntity: PropertyAmenity::class, mappedBy: 'property', cascade: ['persist'], orphanRemoval: true)]
    private Collection $amenities;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private User $owner,
        #[ORM\ManyToOne(targetEntity: Organization::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
        private ?Organization $organization,
        PropertyType $type,
        City $city,
        ?District $district,
        #[ORM\Column(length: 20)]
        private string $reference,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->type = $type;
        $this->amenities = new ArrayCollection();
        $this->updatedAt = $createdAt;
        $this->setPlace($city, $district);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getOrganization(): ?Organization
    {
        return $this->organization;
    }

    public function isManagedByOrganization(): bool
    {
        return null !== $this->organization;
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->owner->getId()->equals($user->getId());
    }

    public function getType(): PropertyType
    {
        return $this->type;
    }

    public function getCity(): City
    {
        return $this->city;
    }

    public function getDistrict(): ?District
    {
        return $this->district;
    }

    public function getAddressLine(): ?string
    {
        return $this->addressLine;
    }

    public function getLatitude(): ?string
    {
        return $this->latitude;
    }

    public function getLongitude(): ?string
    {
        return $this->longitude;
    }

    public function isExactAddressHidden(): bool
    {
        return $this->hideExactAddress;
    }

    public function getLivingArea(): ?int
    {
        return $this->livingArea;
    }

    public function getLandArea(): ?int
    {
        return $this->landArea;
    }

    public function getRooms(): ?int
    {
        return $this->rooms;
    }

    public function getBedrooms(): ?int
    {
        return $this->bedrooms;
    }

    public function getBathrooms(): ?int
    {
        return $this->bathrooms;
    }

    public function getFloor(): ?int
    {
        return $this->floor;
    }

    public function getYearBuilt(): ?int
    {
        return $this->yearBuilt;
    }

    public function isNewBuild(): bool
    {
        return $this->newBuild;
    }

    /**
     * @return list<Amenity>
     */
    public function getAmenities(): array
    {
        return array_values($this->amenities->map(static fn (PropertyAmenity $pa): Amenity => $pa->getAmenity())->toArray());
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Adresse montree au public : jamais la ligne d'adresse si elle est masquee.
     */
    public function publicAddressLine(): ?string
    {
        return $this->hideExactAddress ? null : $this->addressLine;
    }

    /**
     * Coordonnees montrees au public : exactes si l'adresse est publique, sinon arrondies a 2 decimales
     * (environ 1 km) pour ne pas reveler le batiment.
     *
     * @return array{latitude: string, longitude: string}|null
     */
    public function publicCoordinates(): ?array
    {
        if (null === $this->latitude || null === $this->longitude) {
            return null;
        }

        if (!$this->hideExactAddress) {
            return ['latitude' => $this->latitude, 'longitude' => $this->longitude];
        }

        return [
            'latitude' => number_format(round((float) $this->latitude, 2), 2, '.', ''),
            'longitude' => number_format(round((float) $this->longitude, 2), 2, '.', ''),
        ];
    }

    public function relocate(
        City $city,
        ?District $district,
        ?string $addressLine,
        ?string $latitude,
        ?string $longitude,
        bool $hideExactAddress,
        \DateTimeImmutable $now,
    ): void {
        $this->setPlace($city, $district);
        $this->setCoordinates($latitude, $longitude);
        $addressLine = null === $addressLine ? null : trim($addressLine);
        if (null !== $addressLine && mb_strlen($addressLine) > 200) {
            throw PropertyError::invalidDetail('addressLine');
        }
        $this->addressLine = '' === $addressLine ? null : $addressLine;
        $this->hideExactAddress = $hideExactAddress;
        $this->updatedAt = $now;
    }

    public function changeType(PropertyType $type, \DateTimeImmutable $now): void
    {
        $this->type = $type;
        $this->updatedAt = $now;
    }

    public function changeDetails(PropertyDetails $details, \DateTimeImmutable $now): void
    {
        $this->livingArea = $details->livingArea;
        $this->landArea = $details->landArea;
        $this->rooms = $details->rooms;
        $this->bedrooms = $details->bedrooms;
        $this->bathrooms = $details->bathrooms;
        $this->floor = $details->floor;
        $this->yearBuilt = $details->yearBuilt;
        $this->newBuild = $details->newBuild;
        $this->updatedAt = $now;
    }

    /**
     * Remplace l'ensemble des equipements (sans doublon).
     *
     * @param iterable<Amenity> $amenities
     */
    public function syncAmenities(iterable $amenities, \DateTimeImmutable $now): void
    {
        $wanted = [];
        foreach ($amenities as $amenity) {
            $wanted[$amenity->getId()->toRfc4122()] = $amenity;
        }

        foreach ($this->amenities as $link) {
            if (!isset($wanted[$link->getAmenity()->getId()->toRfc4122()])) {
                $this->amenities->removeElement($link);
            }
        }

        $present = [];
        foreach ($this->amenities as $link) {
            $present[$link->getAmenity()->getId()->toRfc4122()] = true;
        }
        foreach ($wanted as $key => $amenity) {
            if (!isset($present[$key])) {
                $this->amenities->add(new PropertyAmenity($this, $amenity));
            }
        }

        $this->updatedAt = $now;
    }

    private function setPlace(City $city, ?District $district): void
    {
        if (null !== $district && !$district->getCity()->getId()->equals($city->getId())) {
            throw PropertyError::districtOutsideCity();
        }
        $this->city = $city;
        $this->district = $district;
    }

    private function setCoordinates(?string $latitude, ?string $longitude): void
    {
        if (null === $latitude && null === $longitude) {
            $this->latitude = $this->longitude = null;

            return;
        }

        $pattern = '/^-?\d{1,3}(\.\d{1,6})?$/D';
        if (null === $latitude || null === $longitude
            || 1 !== preg_match($pattern, $latitude) || 1 !== preg_match($pattern, $longitude)
            || abs((float) $latitude) > 90 || abs((float) $longitude) > 180
        ) {
            throw PropertyError::invalidCoordinates();
        }

        $this->latitude = $latitude;
        $this->longitude = $longitude;
    }
}
