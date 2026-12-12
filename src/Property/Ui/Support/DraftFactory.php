<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

use App\Identity\Domain\Organization;
use App\Identity\Domain\User;
use App\Property\Application\ListingService;
use App\Property\Application\PropertyService;
use App\Property\Domain\City;
use App\Property\Domain\District;
use App\Property\Domain\Listing;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\PropertyDetails;
use App\Property\Domain\PropertyType;
use App\Shared\Infrastructure\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Cree un brouillon (bien + annonce) pour l'assistant et pour la duplication controlee.
 *
 * Tout passe par PropertyService / ListingService (Voter, domaine, audit). Un brouillon neuf porte un prix
 * "sur demande" provisoire (coherent pour les deux operations) que l'etape "Description et prix" remplace.
 * Les valeurs sont controlees par les formulaires AVANT d'appeler ces methodes : un refus du domaine en cours de
 * route ne devrait pas arriver, et ne laisserait au pire qu'un bien sans annonce, jamais une annonce sans bien.
 */
final class DraftFactory
{
    public function __construct(
        private readonly PropertyService $properties,
        private readonly ListingService $listings,
        private readonly AuditLogger $audit,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array{district?: District|null, addressLine?: string|null, latitude?: string|null, longitude?: string|null, hideExactAddress?: bool} $place
     */
    public function create(User $actor, ?Organization $organization, Operation $operation, PropertyType $type, City $city, array $place = []): Listing
    {
        $property = $this->properties->create($actor, $organization, $type, $city, $place['district'] ?? null);
        $hasPlace = null !== ($place['addressLine'] ?? null) || null !== ($place['latitude'] ?? null) || null !== ($place['longitude'] ?? null) || false === ($place['hideExactAddress'] ?? true);
        if ($hasPlace) {
            $this->properties->relocate(
                $actor,
                $property,
                $city,
                $place['district'] ?? null,
                $place['addressLine'] ?? null,
                $place['latitude'] ?? null,
                $place['longitude'] ?? null,
                $place['hideExactAddress'] ?? true,
            );
        }

        return $this->listings->createDraft($actor, $property, $operation, '', '', Price::onRequest());
    }

    /**
     * Duplication controlee : un NOUVEAU bien et un NOUVEAU brouillon (autre reference, autre identifiant) recopiant le
     * contenu, au nom de l'acteur et dans le meme espace (particulier ou agence) que la source. Ne recopie jamais le statut,
     * l'historique, le motif de moderation ni les photos (chaque annonce doit avoir ses propres fichiers).
     * Une copie identique a une annonce deja soumise ou active du meme proprietaire sera refusee a SA soumission (L2-h).
     */
    public function duplicate(User $actor, Listing $source): Listing
    {
        $from = $source->getProperty();
        $draft = $this->create(
            $actor,
            $from->getOrganization(),
            $source->getOperation(),
            $from->getType(),
            $from->getCity(),
            [
                'district' => $from->getDistrict(),
                'addressLine' => $from->getAddressLine(),
                'latitude' => $from->getLatitude(),
                'longitude' => $from->getLongitude(),
                'hideExactAddress' => $from->isExactAddressHidden(),
            ],
        );

        $property = $draft->getProperty();
        $this->properties->changeDetails($actor, $property, new PropertyDetails(
            $from->getLivingArea(),
            $from->getLandArea(),
            $from->getRooms(),
            $from->getBedrooms(),
            $from->getBathrooms(),
            $from->getFloor(),
            $from->getYearBuilt(),
            $from->isNewBuild(),
        ));
        $this->properties->syncAmenities($actor, $property, $from->getAmenities());
        $this->listings->editContent($actor, $draft, $source->getTitle(), $source->getDescription());
        $this->listings->changePrice($actor, $draft, $source->getPrice());
        $this->listings->changeContact($actor, $draft, $source->getContactName(), $source->getContactPhone(), $source->getContactEmail());

        $this->audit->record(
            'property.listing.duplicated',
            $actor->getId(),
            $from->getOrganization()?->getId(),
            'listing',
            $draft->getId()->toRfc4122(),
            ['reference' => $draft->getReference(), 'source_reference' => $source->getReference()],
        );
        $this->entityManager->flush();

        return $draft;
    }
}
