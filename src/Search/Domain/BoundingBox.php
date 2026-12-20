<?php

declare(strict_types=1);

namespace App\Search\Domain;

/**
 * Rectangle geographique en degres (ouest, sud, est, nord) : meme ordre que L.LatLngBounds#toBBoxString (Leaflet).
 * Construit UNIQUEMENT par tryParse : valeurs finies, latitude +-90, longitude +-180, rectangle non vide et d'etendue bornee
 * (anti-aspiration). Une valeur invalide donne null, jamais une exception ni une valeur "corrigee".
 */
final readonly class BoundingBox
{
    /** Etendue maximale (degres) par cote : un rectangle plus grand n'est pas une vue de carte, c'est une aspiration. */
    public const MAX_SPAN = 20.0;

    private function __construct(
        public float $west,
        public float $south,
        public float $east,
        public float $north,
    ) {
    }

    public static function tryParse(string $input): ?self
    {
        if (\strlen($input) > 80 || 1 !== preg_match('/\A\s*(-?\d{1,3}(?:\.\d{1,8})?)\s*,\s*(-?\d{1,3}(?:\.\d{1,8})?)\s*,\s*(-?\d{1,3}(?:\.\d{1,8})?)\s*,\s*(-?\d{1,3}(?:\.\d{1,8})?)\s*\z/D', $input, $m)) {
            return null;
        }

        [$west, $south, $east, $north] = [(float) $m[1], (float) $m[2], (float) $m[3], (float) $m[4]];
        foreach ([$west, $south, $east, $north] as $value) {
            if (!is_finite($value)) {
                return null;
            }
        }
        if ($south < -90.0 || $north > 90.0 || $west < -180.0 || $east > 180.0) {
            return null;
        }
        if ($south >= $north || $west >= $east) {
            return null;
        }
        if ($north - $south > self::MAX_SPAN || $east - $west > self::MAX_SPAN) {
            return null;
        }

        return new self($west, $south, $east, $north);
    }

    /** Forme canonique ("ouest,sud,est,nord", 5 decimales) reutilisee dans l'URL. */
    public function toString(): string
    {
        return \sprintf('%s,%s,%s,%s', self::fmt($this->west), self::fmt($this->south), self::fmt($this->east), self::fmt($this->north));
    }

    private static function fmt(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 5, '.', ''), '0'), '.');

        return '' === $text || '-0' === $text ? '0' : $text;
    }
}
