<?php

declare(strict_types=1);

namespace App\Property\Application;

use App\Identity\Domain\Organization;
use App\Identity\Domain\Permission;
use App\Identity\Domain\User;
use App\Property\Domain\Amenity;
use App\Property\Domain\City;
use App\Property\Domain\District;
use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\Property;
use App\Property\Domain\PropertyDetails;
use App\Property\Domain\PropertyType;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Creation et modification des biens. Chaque action : autorisation (Voter) -> domaine -> audit, dans une transaction.
 *
 * Creer un bien pour une agence exige listing.create DANS cette agence (OrganizationVoter) ; pour soi, il suffit
 * d'etre un utilisateur actif. Modifier un bien exige listing.update (PropertyVoter) ET qu'aucune annonce du bien
 * ne soit deja soumise ou publiee (sinon on contournerait la moderation) : verifie par assertEditable().
 */
final class PropertyService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ActorAccess $access,
        private readonly AuditLogger $audit,
        private readonly ReferenceNumbers $references,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws AccessDeniedException
     */
    public function create(User $actor, ?Organization $organization, PropertyType $type, City $city, ?District $district = null): Property
    {
        if ($actor->isClosed()) {
            throw new AccessDeniedException('Closed account.');
        }
        if (null !== $organization) {
            $this->access->assertGranted($actor, Permission::ListingCreate->value, $organization);
        }
        if (!$type->isActive()) {
            throw PropertyError::unknownReference('property_type', $type->getCode());
        }

        $now = $this->clock->now();

        // Un seul flush : bien + audit dans la meme transaction ; une regle du domaine refusee ne ferme pas l'EntityManager.
        $property = new Property($actor, $organization, $type, $city, $district, $this->references->nextPropertyReference($now), $now);
        $this->entityManager->persist($property);
        $this->audit->record('property.property.created', $actor->getId(), $organization?->getId(), 'property', $property->getId()->toRfc4122(), ['reference' => $property->getReference()]);
        $this->entityManager->flush();

        return $property;
    }

    public function changeDetails(User $actor, Property $property, PropertyDetails $details): void
    {
        $this->mutate($actor, $property, 'details', static fn (\DateTimeImmutable $now) => $property->changeDetails($details, $now));
    }

    public function relocate(User $actor, Property $property, City $city, ?District $district, ?string $addressLine, ?string $latitude, ?string $longitude, bool $hideExactAddress): void
    {
        $this->mutate($actor, $property, 'location', static fn (\DateTimeImmutable $now) => $property->relocate($city, $district, $addressLine, $latitude, $longitude, $hideExactAddress, $now));
    }

    public function changeType(User $actor, Property $property, PropertyType $type): void
    {
        if (!$type->isActive()) {
            throw PropertyError::unknownReference('property_type', $type->getCode());
        }
        $this->mutate($actor, $property, 'type', static fn (\DateTimeImmutable $now) => $property->changeType($type, $now));
    }

    /**
     * @param iterable<Amenity> $amenities
     */
    public function syncAmenities(User $actor, Property $property, iterable $amenities): void
    {
        $this->mutate($actor, $property, 'amenities', static fn (\DateTimeImmutable $now) => $property->syncAmenities($amenities, $now));
    }

    /**
     * @param callable(\DateTimeImmutable): void $change
     */
    private function mutate(User $actor, Property $property, string $aspect, callable $change): void
    {
        $this->access->assertGranted($actor, Permission::ListingUpdate->value, $property);
        $this->assertEditable($property);

        $change($this->clock->now());
        $this->audit->record('property.property.updated', $actor->getId(), $property->getOrganization()?->getId(), 'property', $property->getId()->toRfc4122(), ['reference' => $property->getReference(), 'aspect' => $aspect]);
        $this->entityManager->flush();
    }

    private function assertEditable(Property $property): void
    {
        $locked = $this->entityManager->createQuery(
            'SELECT COUNT(l.id) FROM App\Property\Domain\Listing l WHERE l.property = :property AND l.status IN (:locked)',
        )
            ->setParameter('property', $property->getId(), 'uuid')
            ->setParameter('locked', array_map(
                static fn (ListingStatus $s): string => $s->value,
                [ListingStatus::Submitted, ListingStatus::InModeration, ListingStatus::Published, ListingStatus::Reserved, ListingStatus::Suspended],
            ))
            ->getSingleScalarResult();

        if ((int) $locked > 0) {
            throw PropertyError::contentLocked('listing_in_review_or_published');
        }
    }
}
