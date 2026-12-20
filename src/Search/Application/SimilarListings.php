<?php

declare(strict_types=1);

namespace App\Search\Application;

use App\Search\Domain\PublicCard;

/**
 * Annonces similaires (L4-i) : meme operation, meme ville, type identique, prix a +-30 %, surface voisine ; l'annonce courante
 * est exclue ; SEULES les annonces disponibles sont proposees (aucun brouillon, reservee, expiree...). Requete unique.
 * L'annonce de reference peut etre disponible, reservee ou "disparue" (410) ; pour tout autre etat la liste est vide.
 */
interface SimilarListings
{
    /**
     * @return list<PublicCard> 6 au plus
     */
    public function forReference(string $reference, string $locale, int $limit = 6): array;
}
