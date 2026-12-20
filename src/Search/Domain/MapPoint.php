<?php

declare(strict_types=1);

namespace App\Search\Domain;

use App\Property\Domain\Price;

/**
 * Un point de la carte publique (L4-g) : DTO de LECTURE. La localisation est une ZONE deja degradee (PublicLocation, 0,01 degre) ;
 * il n'y a NI contact, NI ligne d'adresse, NI coordonnees exactes, NI identifiant interne : la reference est l'identifiant public.
 */
final readonly class MapPoint
{
    public function __construct(
        public string $reference,
        /** Cle d'URL de la fiche ("EM-2026-000001" ou "EM-2026-000001-bel-appartement"). */
        public string $urlKey,
        public string $title,
        public Price $price,
        public PublicLocation $location,
    ) {
    }
}
