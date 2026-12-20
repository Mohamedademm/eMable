<?php

declare(strict_types=1);

namespace App\Search\Domain;

use App\Property\Domain\Operation;
use App\Property\Domain\Price;

/**
 * Fiche publique d'une annonce visible (publiee ou reservee) : DTO de LECTURE pour la tache 4.B.
 *
 * Vie privee (L4-c, decision du commanditaire) : ce DTO ne porte NI le nom/telephone/e-mail de contact, NI la ligne d'adresse,
 * et sa localisation est toujours une zone arrondie (PublicLocation). Ces donnees n'existent pas ici : aucun gabarit ne peut les
 * afficher par erreur. `description` est du texte BRUT (a echapper, puis nl2br apres echappement).
 */
final readonly class PublicListingView
{
    /**
     * @param list<PublicPhoto>   $photos    par position ; la principale est marquee `primary`
     * @param list<PublicAmenity> $amenities
     */
    public function __construct(
        public string $reference,
        public string $urlKey,
        public PublicStatus $status,
        public string $title,
        public string $description,
        public Operation $operation,
        public Price $price,
        public string $typeCode,
        public string $typeName,
        public string $cityCode,
        public string $cityName,
        public string $regionName,
        public ?string $districtCode,
        public ?string $districtName,
        public ?int $livingArea,
        public ?int $landArea,
        public ?int $rooms,
        public ?int $bedrooms,
        public ?int $bathrooms,
        public ?int $floor,
        public ?int $yearBuilt,
        public bool $newBuild,
        public array $amenities,
        public array $photos,
        public ?PublicLocation $location,
        public ?string $agencyName,
        public \DateTimeImmutable $publishedAt,
        public \DateTimeImmutable $updatedAt,
    ) {
    }
}
