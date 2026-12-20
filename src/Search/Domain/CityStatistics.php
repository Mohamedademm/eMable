<?php

declare(strict_types=1);

namespace App\Search\Domain;

use App\Property\Domain\Operation;

/**
 * Donnees REELLES d'une ville (L4-j, cahier §12) : decompte d'annonces publiees et fourchette de prix des annonces a prix fixe
 * en dinars, par operation. Aucun texte genere. `publishedCount` = 0 => la page ville est noindex (tache 4.B).
 */
final readonly class CityStatistics
{
    /**
     * @param array<string, array{count: int, min: int, max: int}> $priceRanges par operation ("sale"/"rent"), montants dans la plus petite unite (millimes) ;
     *                                                                          une operation sans annonce a prix fixe est absente
     */
    public function __construct(
        public string $cityCode,
        public string $cityName,
        public string $regionName,
        public int $publishedCount,
        public array $priceRanges,
    ) {
    }

    /** @return array{count: int, min: int, max: int}|null */
    public function priceRange(Operation $operation): ?array
    {
        return $this->priceRanges[$operation->value] ?? null;
    }
}
