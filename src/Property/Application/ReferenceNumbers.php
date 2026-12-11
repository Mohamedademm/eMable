<?php

declare(strict_types=1);

namespace App\Property\Application;

/**
 * References publiques lisibles (L2-d) : jamais deduites de l'identifiant interne (UUID).
 * Annonce : EM-AAAA-NNNNNN ; bien : EP-AAAA-NNNNNN. NNNNNN vient d'une sequence PostgreSQL (unique, sans trou garanti).
 */
interface ReferenceNumbers
{
    public function nextListingReference(\DateTimeImmutable $now): string;

    public function nextPropertyReference(\DateTimeImmutable $now): string;
}
