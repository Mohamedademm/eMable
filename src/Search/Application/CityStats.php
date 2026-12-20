<?php

declare(strict_types=1);

namespace App\Search\Application;

use App\Search\Domain\CityStatistics;

/** Donnees reelles d'une ville ou d'un couple ville+type (pages ville, L4-j). */
interface CityStats
{
    /**
     * @return CityStatistics|null null si le code de ville est inconnu (404) ; un decompte a 0 est une reponse valide (page noindex)
     */
    public function forCity(string $cityCode, ?string $typeCode, string $locale): ?CityStatistics;
}
