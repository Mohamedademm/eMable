<?php

declare(strict_types=1);

namespace App\Controller\Public\Support;

use App\Search\Domain\ListingReference;

/**
 * Cle d'URL d'une fiche ("EM-2026-000001" ou "EM-2026-000001-bel-appartement") : la REFERENCE fait foi, le slug n'est qu'un confort
 * de lecture (L4-i). La cle recue est une valeur NON FIABLE (decodee par le routeur : peut contenir "../", des retours chariot, du HTML) :
 * seule la reference en est extraite, avec le motif strict ; tout le reste est ignore, jamais reflete dans une reponse ni dans un en-tete.
 */
final class ListingKey
{
    private const PATTERN = '/\A(EM-\d{4}-\d{6})(?:-.*)?\z/Dis';

    private function __construct()
    {
    }

    /** Reference normalisee contenue dans la cle ; null si la cle ne commence pas par une reference complete. */
    public static function reference(string $key): ?string
    {
        if (\strlen($key) > 200 || 1 !== preg_match(self::PATTERN, $key, $m)) {
            return null;
        }

        return ListingReference::normalize($m[1]);
    }
}
