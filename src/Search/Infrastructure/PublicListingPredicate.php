<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

/**
 * LE predicat de visibilite publique (L4-a), ecrit UNE fois. Toute requete publique du module y passe ; le parametre `:now`
 * est lie par l'appelant (horloge applicative). Alias imposes : l = listing.
 *
 * AVAILABLE est volontairement ecrit comme le predicat des index partiels `idx_listing_published_*` (status = 'published', litteral
 * et non parametre : le planificateur peut ainsi les utiliser). L'expiration est calculee ICI, a chaque requete : elle ne depend jamais
 * du passage de la commande d'expiration.
 */
final class PublicListingPredicate
{
    /** Disponible : publiee, jamais sans date de debut, fin de publication non atteinte (une fin absente = non disponible). */
    public const AVAILABLE = "l.status = 'published' AND l.published_at IS NOT NULL AND l.expires_at > :now";

    /** Reservee et dans sa fenetre de publication : fiche visible, hors recherche. */
    public const RESERVED = "l.status = 'reserved' AND l.published_at IS NOT NULL AND l.expires_at > :now";

    /** Fiche accessible (200) : disponible ou reservee. */
    public const VISIBLE = "l.published_at IS NOT NULL AND l.expires_at > :now AND l.status IN ('published', 'reserved')";

    private function __construct()
    {
    }
}
