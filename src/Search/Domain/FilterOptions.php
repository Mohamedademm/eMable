<?php

declare(strict_types=1);

namespace App\Search\Domain;

/**
 * Listes des formulaires de filtres (fonctionnels sans JavaScript). Villes et quartiers : seulement ceux qui ont au moins une
 * annonce publiee ; types et equipements : les actifs ; regions : celles qui ont au moins une annonce publiee.
 */
final readonly class FilterOptions
{
    /**
     * @param list<Option> $types
     * @param list<Option> $regions
     * @param list<Option> $cities
     * @param list<Option> $districts quartiers de la ville filtree (vide sans ville)
     * @param list<Option> $amenities
     */
    public function __construct(
        public array $types,
        public array $regions,
        public array $cities,
        public array $districts,
        public array $amenities,
    ) {
    }
}
