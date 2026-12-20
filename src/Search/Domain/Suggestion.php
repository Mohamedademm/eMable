<?php

declare(strict_types=1);

namespace App\Search\Domain;

/** Proposition d'autocompletion : une ville ou un quartier ayant au moins une annonce publiee. Pas d'identifiant interne. */
final readonly class Suggestion
{
    public const CITY = 'city';
    public const DISTRICT = 'district';

    public function __construct(
        public string $kind,
        public string $code,
        public string $label,
        /** Ville du quartier (null pour une ville). */
        public ?string $context,
        /** Code de la ville (pour un quartier : ville parente) : permet de construire le filtre. */
        public string $cityCode,
    ) {
    }
}
