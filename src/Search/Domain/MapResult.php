<?php

declare(strict_types=1);

namespace App\Search\Domain;

/**
 * Points d'une vue de carte, plafonnes (L4-g) : au plus MAX_POINTS ; au-dela `truncated` est vrai (l'interface demande de zoomer).
 * Les points retenus sont les plus recemment publiees (ordre total : date puis identifiant), donc le meme rectangle donne toujours le meme extrait.
 */
final readonly class MapResult
{
    public const MAX_POINTS = 500;

    /**
     * @param list<MapPoint> $points
     */
    public function __construct(
        public array $points,
        public bool $truncated,
        /** Plafond effectivement applique (500 par defaut, jamais davantage). */
        public int $limit = self::MAX_POINTS,
    ) {
    }
}
