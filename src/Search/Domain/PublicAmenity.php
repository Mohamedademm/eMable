<?php

declare(strict_types=1);

namespace App\Search\Domain;

/** Equipement d'un bien, nom deja dans la langue demandee. */
final readonly class PublicAmenity
{
    public function __construct(
        public string $code,
        public string $name,
    ) {
    }
}
