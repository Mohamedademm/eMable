<?php

declare(strict_types=1);

namespace App\Search\Domain;

/**
 * Reference publique d'une annonce : EM-AAAA-NNNNNN (ReferenceNumbers). Motif STRICT : une saisie qui ne le respecte pas
 * n'est jamais utilisee comme reference (ni LIKE, ni prefixe).
 */
final class ListingReference
{
    public const PATTERN = '/\AEM-\d{4}-\d{6}\z/D';

    private function __construct()
    {
    }

    /** Normalise (espaces, casse) et valide ; null si la saisie n'est pas une reference complete. */
    public static function normalize(string $input): ?string
    {
        $candidate = strtoupper(trim($input));

        return 1 === preg_match(self::PATTERN, $candidate) ? $candidate : null;
    }
}
