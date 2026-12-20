<?php

declare(strict_types=1);

namespace App\Search\Application;

use App\Search\Domain\SearchResult;

/**
 * Annonces DISPONIBLES d'une agence (page agence, L4-j) : meme predicat que le reste du module (publiee ET non expiree), memes DTO
 * (PublicCard : ni contact, ni adresse). Ajout de la tache 4.B ; ne touche aucun fichier de 4.A. L'identifiant de l'agence est celui
 * que renvoie OrganizationProfileReader pour un profil ACTIVE : cette interface ne decide pas de l'activation.
 */
interface AgencyListings
{
    /**
     * Page d'annonces de l'agence, plus recentes d'abord (ordre total : date puis id). Total plafonne comme la recherche
     * (SearchResult::COUNT_CAP) ; $page est borne a 1..SearchCriteria::MAX_PAGE.
     */
    public function page(string $organizationId, string $locale, int $page = 1, int $perPage = 24): SearchResult;

    /**
     * Slug de l'agence d'une annonce VISIBLE (disponible ou reservee) SI ET SEULEMENT SI cette agence a active son profil public ; null sinon
     * (annonce de particulier, agence au profil desactive, annonce non visible). Sert au lien « agence » de la fiche : jamais un lien vers une page 404.
     */
    public function profileSlugOfListing(string $reference): ?string;
}
