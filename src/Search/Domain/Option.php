<?php

declare(strict_types=1);

namespace App\Search\Domain;

/** Choix d'un filtre (type, ville, quartier, equipement, region) : code du referentiel et libelle dans la langue demandee. */
final readonly class Option
{
    public function __construct(
        public string $code,
        public string $label,
    ) {
    }
}
