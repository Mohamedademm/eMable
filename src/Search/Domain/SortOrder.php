<?php

declare(strict_types=1);

namespace App\Search\Domain;

/**
 * Ordres de tri du catalogue public (L4-e). "Popularite" n'existe PAS avant les vues/favoris du Lot 5 : jamais simule.
 * Tous departages par la date de publication puis l'identifiant : l'ordre est TOTAL (aucun doublon ni saut d'une page a l'autre).
 */
enum SortOrder: string
{
    case Relevance = 'relevance';
    case Newest = 'newest';
    case PriceAsc = 'price_asc';
    case PriceDesc = 'price_desc';
    case AreaDesc = 'area_desc';

    /** Tri par defaut : pertinence quand il y a une recherche textuelle, sinon les plus recentes. */
    public static function defaultFor(bool $hasQuery): self
    {
        return $hasQuery ? self::Relevance : self::Newest;
    }
}
