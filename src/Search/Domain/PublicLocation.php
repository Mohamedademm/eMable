<?php

declare(strict_types=1);

namespace App\Search\Domain;

/**
 * Localisation PUBLIQUE d'un bien (L4-c, decision du commanditaire du 2026-12-20) : toujours une ZONE, jamais un point.
 * Les coordonnees sont ARRONDIES a 0,01 degre (~1 km) ; la ligne d'adresse n'existe pas dans ce DTO. L'arrondi est fait ICI
 * (jamais dans le gabarit ni le JavaScript) et en arithmetique ENTIERE sur la valeur decimale stockee (numeric(9,6)) : memes
 * resultats que round(numeric, 2) de PostgreSQL, que le SQL de la recherche par rectangle (bbox) utilise aussi.
 */
final readonly class PublicLocation
{
    /** Rayon du cercle de zone dessine sur la carte (couvre la cellule de 0,01 degre). */
    public const AREA_RADIUS_METERS = 800;

    /** Pas de l'arrondi, en millionniemes de degre (numeric(9,6)). */
    private const STEP_MICRODEGREES = 10_000;

    private function __construct(
        public float $latitude,
        public float $longitude,
        public int $radiusMeters,
    ) {
    }

    /**
     * @param string|float|int|null $latitude valeur stockee (numeric(9,6)), "36.806500"
     */
    public static function degrade(string|float|int|null $latitude, string|float|int|null $longitude): ?self
    {
        $lat = self::toMicrodegrees($latitude);
        $lng = self::toMicrodegrees($longitude);
        if (null === $lat || null === $lng) {
            return null;
        }

        return new self(
            self::roundToStep($lat) / 1_000_000,
            self::roundToStep($lng) / 1_000_000,
            self::AREA_RADIUS_METERS,
        );
    }

    /** Demi-pas eloigne de zero, comme PostgreSQL pour numeric. */
    private static function roundToStep(int $microdegrees): int
    {
        $rounded = intdiv(abs($microdegrees) + intdiv(self::STEP_MICRODEGREES, 2), self::STEP_MICRODEGREES) * self::STEP_MICRODEGREES;

        return $microdegrees < 0 ? -$rounded : $rounded;
    }

    private static function toMicrodegrees(string|float|int|null $value): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (\is_string($value)) {
            if (1 !== preg_match('/\A(-)?(\d{1,3})(?:\.(\d{1,6})\d*)?\z/D', trim($value), $m)) {
                return null;
            }
            $micro = (int) $m[2] * 1_000_000 + (int) str_pad($m[3] ?? '', 6, '0');

            return '-' === $m[1] ? -$micro : $micro;
        }

        return (int) round($value * 1_000_000);
    }
}
