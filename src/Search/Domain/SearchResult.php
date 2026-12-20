<?php

declare(strict_types=1);

namespace App\Search\Domain;

/**
 * Une page de resultats. Le total est PLAFONNE (L4-f) : le comptage ne devient jamais le goulot ; au-dela de COUNT_CAP,
 * `total` vaut COUNT_CAP et `totalCapped` est vrai (afficher "1000+"). Le nombre de pages ne depasse jamais SearchCriteria::MAX_PAGE.
 */
final readonly class SearchResult
{
    public const COUNT_CAP = 1000;

    /**
     * @param list<PublicCard> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public bool $totalCapped,
        public int $page,
        public int $perPage,
    ) {
    }

    public function pageCount(): int
    {
        return min(SearchCriteria::MAX_PAGE, max(1, (int) ceil($this->total / max(1, $this->perPage))));
    }

    public function isEmpty(): bool
    {
        return [] === $this->items;
    }

    /** Il existe des resultats au-dela de la derniere page accessible : afficher "affinez votre recherche". */
    public function isTruncatedByThePageCap(): bool
    {
        return $this->totalCapped || $this->total > SearchCriteria::MAX_PAGE * $this->perPage;
    }
}
