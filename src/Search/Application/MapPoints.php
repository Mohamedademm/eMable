<?php

declare(strict_types=1);

namespace App\Search\Application;

use App\Search\Domain\MapResult;
use App\Search\Domain\SearchCriteria;

/**
 * Points de la carte publique (L4-g, tache 4.C) : MEMES filtres et MEME predicat de visibilite que le catalogue ("publiee ET non expiree"),
 * dans un rectangle obligatoire. Les coordonnees sont degradees a 0,01 degre PAR le DTO (PublicLocation) avant de quitter le module :
 * aucune coordonnee exacte, aucune adresse et aucun contact ne traverse cette interface.
 */
interface MapPoints
{
    /**
     * @param SearchCriteria $criteria filtres du catalogue ; le rectangle (bbox) est OBLIGATOIRE ; tri, page et vue sont ignores
     *
     * @throws \InvalidArgumentException si le rectangle est absent
     */
    public function within(SearchCriteria $criteria): MapResult;
}
