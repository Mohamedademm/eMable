<?php

declare(strict_types=1);

namespace App\Search\Application;

use App\Search\Domain\PublicCard;
use App\Search\Domain\PublicListingView;
use App\Search\Domain\PublicStatus;

/**
 * UNE SEULE PORTE de lecture publique d'une annonce (L4-a) : tout ce qu'un anonyme voit passe par ici ou par ListingSearch /
 * SimilarListings / CityStats, qui partagent le MEME predicat ("publiee ET non expiree" : status = 'published' AND published_at IS
 * NOT NULL AND expires_at > maintenant). L'expiration ne depend JAMAIS du passage de la commande d'expiration.
 *
 * Aucune entite Doctrine n'est renvoyee : seulement des DTO de lecture sans contact ni adresse. Ce module LIT Property, ne l'ecrit jamais.
 */
interface PublicListingQuery
{
    /**
     * Fiche d'une annonce VISIBLE (disponible ou reservee) ; null pour tout autre etat ou une reference inconnue : l'appelant
     * repond alors par le meme 404 dans les deux cas (ou 410 si visibility() == Gone).
     */
    public function findByReference(string $reference, string $locale): ?PublicListingView;

    /**
     * Statut public d'une reference (Available | Reserved | Gone) ; null = 404 (inconnue OU jamais publique : brouillon, soumise,
     * moderation, correction, rejetee, suspendue, supprimee, annulee). C'est la SEULE source de la decision 200 / 410 / 404 de la fiche.
     */
    public function visibility(string $reference): ?PublicStatus;

    /**
     * Annonces disponibles les plus recentes (accueil).
     *
     * @return list<PublicCard>
     */
    public function latest(string $locale, int $limit = 8): array;
}
