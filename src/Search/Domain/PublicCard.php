<?php

declare(strict_types=1);

namespace App\Search\Domain;

use App\Property\Domain\Operation;
use App\Property\Domain\Price;

/**
 * Carte d'annonce du catalogue, de l'accueil et des "similaires" (L4-a) : DTO de LECTURE, jamais une entite Doctrine.
 * Ne contient NI contact, NI ligne d'adresse, NI coordonnees, NI identifiant interne de l'annonce : la reference est l'identifiant public.
 * Les noms (type, ville, quartier) sont deja dans la langue demandee.
 */
final readonly class PublicCard
{
    public function __construct(
        public string $reference,
        /** Cle d'URL : "EM-2026-000001" ou "EM-2026-000001-bel-appartement" (route de la fiche, tache 4.B). */
        public string $urlKey,
        public string $title,
        public Operation $operation,
        public Price $price,
        public string $typeCode,
        public string $typeName,
        public string $cityCode,
        public string $cityName,
        public ?string $districtName,
        public ?int $area,
        public ?int $rooms,
        public ?int $bedrooms,
        public ?int $bathrooms,
        public bool $newBuild,
        public ?string $photoId,
        public ?string $photoCaption,
        public ?string $agencyName,
        public \DateTimeImmutable $publishedAt,
    ) {
    }
}
