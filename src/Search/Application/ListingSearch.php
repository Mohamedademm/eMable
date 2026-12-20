<?php

declare(strict_types=1);

namespace App\Search\Application;

use App\Search\Domain\FilterOptions;
use App\Search\Domain\SearchCriteria;
use App\Search\Domain\SearchResult;
use App\Search\Domain\Suggestion;

/**
 * Recherche publique : annonces DISPONIBLES (publiees, non expirees) uniquement. Le tri est TOTAL (departage par date puis id) ;
 * la pagination est bornee (24/page par defaut, page 40 au plus) ; le total est plafonne a SearchResult::COUNT_CAP.
 */
interface ListingSearch
{
    public function search(SearchCriteria $criteria, string $locale): SearchResult;

    /**
     * Villes et quartiers (ayant au moins une annonce publiee) dont un nom, dans une des trois langues, COMMENCE par $term
     * (accents/arabe normalises, caracteres joker echappes). 8 elements au plus ; vide sous 2 caracteres.
     *
     * @return list<Suggestion>
     */
    public function suggest(string $term, string $locale, int $limit = 8): array;

    /** Listes des formulaires de filtres (mises en cache applicatif court : 60 s). */
    public function filterOptions(SearchCriteria $criteria, string $locale): FilterOptions;
}
