<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use App\Search\Application\ListingSearch;
use App\Search\Domain\FilterOptions;
use App\Search\Domain\Option;
use App\Search\Domain\SearchCriteria;
use App\Search\Domain\SearchResult;
use App\Search\Domain\Suggestion;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Recherche publique en SQL parametre (DBAL) : annonces DISPONIBLES uniquement (PublicListingPredicate), tri total, pagination bornee,
 * comptage plafonne. Une page = au plus deux requetes (lignes + comptage), quel que soit le nombre de resultats (aucun N+1) ;
 * la photo principale et l'agence sont lues par jointure.
 *
 * LECTURE SEULE : ce module n'ecrit jamais dans la base (SearchModuleReadOnlyTest).
 */
final class DbalListingSearch implements ListingSearch
{
    /** Duree du cache applicatif des listes de filtres (secondes), vide aussi par SearchCacheInvalidator. */
    public const OPTIONS_TTL = 60;
    public const OPTIONS_CACHE_KEY = 'search.options.v1.';

    private const SUGGEST_MIN_LENGTH = 2;

    private const PLACE_HAS_AVAILABLE = 'EXISTS (SELECT 1 FROM property pp JOIN listing l ON l.property_id = pp.id WHERE pp.city_id = c.id AND '.PublicListingPredicate::AVAILABLE.')';
    private const DISTRICT_HAS_AVAILABLE = 'EXISTS (SELECT 1 FROM property pp JOIN listing l ON l.property_id = pp.id WHERE pp.district_id = d.id AND '.PublicListingPredicate::AVAILABLE.')';
    private const REGION_HAS_AVAILABLE = 'EXISTS (SELECT 1 FROM city c JOIN property pp ON pp.city_id = c.id JOIN listing l ON l.property_id = pp.id WHERE c.region_id = r.id AND '.PublicListingPredicate::AVAILABLE.')';

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        private readonly CacheInterface $cache,
    ) {
    }

    public function search(SearchCriteria $criteria, string $locale): SearchResult
    {
        $now = $this->clock->now();
        [$where, $params, $types] = CriteriaSql::where($criteria, $now);

        $pageParams = $params + ['limit' => $criteria->perPage, 'offset' => $criteria->offset()];
        $rows = $this->connection->fetchAllAssociative(
            implode(' ', [
                PublicListingColumns::CARD_SELECT,
                PublicListingColumns::CARD_FROM,
                'WHERE', $where,
                'ORDER BY', CriteriaSql::orderBy($criteria->sort, $criteria->hasQuery()),
                'LIMIT :limit OFFSET :offset',
            ]),
            $pageParams,
            $types + ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = PublicListingColumns::card($row, $locale);
        }

        // Premiere page non remplie : le nombre de lignes EST le total, aucun comptage a faire.
        if (0 === $criteria->offset() && \count($items) < $criteria->perPage) {
            $total = \count($items);
        } else {
            $total = (int) $this->connection->fetchOne(
                implode(' ', ['SELECT COUNT(*) FROM (SELECT 1', PublicListingColumns::COUNT_FROM, 'WHERE', $where, 'LIMIT', (string) (SearchResult::COUNT_CAP + 1), ') counted']),
                $params,
                $types,
            );
        }

        return new SearchResult(
            $items,
            min($total, SearchResult::COUNT_CAP),
            $total > SearchResult::COUNT_CAP,
            min(max(1, $criteria->page), SearchCriteria::MAX_PAGE),
            $criteria->perPage,
        );
    }

    public function suggest(string $term, string $locale, int $limit = 8): array
    {
        $term = trim($term);
        if (mb_strlen($term) < self::SUGGEST_MIN_LENGTH || !mb_check_encoding($term, 'UTF-8')) {
            return [];
        }
        $term = mb_substr(preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $term) ?? '', 0, SearchCriteria::QUERY_MAX_LENGTH);
        $escaped = LikeEscaper::escape(trim($term));
        if ('' === $escaped) {
            return [];
        }
        $limit = max(1, min($limit, 8));

        // Un nom (dans l'une des trois langues) ou l'un de ses mots commence par la saisie : joker `%` et `_` echappes, valeur liee.
        $cityMatch = '(emable_search_normalize(c.name_fr) LIKE emable_search_normalize(:prefix) ESCAPE \'\\\' OR emable_search_normalize(c.name_ar) LIKE emable_search_normalize(:prefix) ESCAPE \'\\\' OR emable_search_normalize(c.name_en) LIKE emable_search_normalize(:prefix) ESCAPE \'\\\' '
            .'OR emable_search_normalize(c.name_fr) LIKE emable_search_normalize(:word) ESCAPE \'\\\' OR emable_search_normalize(c.name_ar) LIKE emable_search_normalize(:word) ESCAPE \'\\\' OR emable_search_normalize(c.name_en) LIKE emable_search_normalize(:word) ESCAPE \'\\\')';
        $districtMatch = (string) str_replace(['c.name_'], ['d.name_'], $cityMatch);

        $rows = $this->connection->fetchAllAssociative(
            implode(' ', [
                'SELECT * FROM (',
                'SELECT 1 AS rank_kind, \'city\' AS kind, c.code, c.name_fr, c.name_ar, c.name_en, NULL AS context_fr, NULL AS context_ar, NULL AS context_en, c.code AS city_code',
                'FROM city c WHERE', $cityMatch, 'AND', self::PLACE_HAS_AVAILABLE,
                'UNION ALL',
                'SELECT 2, \'district\', d.code, d.name_fr, d.name_ar, d.name_en, c.name_fr, c.name_ar, c.name_en, c.code',
                'FROM district d JOIN city c ON c.id = d.city_id WHERE', $districtMatch, 'AND', self::DISTRICT_HAS_AVAILABLE,
                ') places ORDER BY rank_kind, name_fr, code LIMIT :limit',
            ]),
            [
                'prefix' => $escaped.'%',
                'word' => '% '.$escaped.'%',
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'limit' => $limit,
            ],
            ['limit' => ParameterType::INTEGER],
        );

        $suggestions = [];
        foreach ($rows as $row) {
            $suggestions[] = new Suggestion(
                (string) $row['kind'],
                (string) $row['code'],
                PublicListingColumns::name($row, 'name', $locale),
                null === $row['context_fr'] ? null : PublicListingColumns::name($row, 'context', $locale),
                (string) $row['city_code'],
            );
        }

        return $suggestions;
    }

    public function filterOptions(SearchCriteria $criteria, string $locale): FilterOptions
    {
        $locale = \in_array($locale, ['fr', 'ar', 'en'], true) ? $locale : 'fr';

        /** @var array{types: list<Option>, regions: list<Option>, cities: list<Option>, amenities: list<Option>} $static */
        $static = $this->cache->get(self::OPTIONS_CACHE_KEY.$locale, function (ItemInterface $item) use ($locale): array {
            $item->expiresAfter(self::OPTIONS_TTL);

            return $this->loadStaticOptions($locale);
        });

        $districts = [];
        if (null !== $criteria->city) {
            // Valeur de l'utilisateur : jamais utilisee comme cle de cache (le cache ne contient que la partie commune).
            $rows = $this->connection->fetchAllAssociative(
                implode(' ', [
                    'SELECT d.code, d.name_fr, d.name_ar, d.name_en FROM district d JOIN city c ON c.id = d.city_id',
                    'WHERE c.code = :city AND', self::DISTRICT_HAS_AVAILABLE, 'ORDER BY d.name_fr, d.code LIMIT 300',
                ]),
                ['city' => $criteria->city, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
            );
            $districts = $this->options($rows, $locale);
        }

        return new FilterOptions($static['types'], $static['regions'], $static['cities'], $districts, $static['amenities']);
    }

    /**
     * Une seule requete pour toutes les listes communes (types et equipements actifs, regions et villes ayant des annonces publiees).
     *
     * @return array{types: list<Option>, regions: list<Option>, cities: list<Option>, amenities: list<Option>}
     */
    private function loadStaticOptions(string $locale): array
    {
        $rows = $this->connection->fetchAllAssociative(
            implode(' ', [
                'SELECT * FROM (',
                'SELECT \'type\' AS kind, t.code, t.name_fr, t.name_ar, t.name_en, t.sort_order FROM property_type t WHERE t.active',
                'UNION ALL SELECT \'amenity\', a.code, a.name_fr, a.name_ar, a.name_en, a.sort_order FROM amenity a WHERE a.active',
                'UNION ALL SELECT \'region\', r.code, r.name_fr, r.name_ar, r.name_en, 0 FROM region r WHERE', self::REGION_HAS_AVAILABLE,
                'UNION ALL SELECT \'city\', c.code, c.name_fr, c.name_ar, c.name_en, 0 FROM city c WHERE', self::PLACE_HAS_AVAILABLE,
                ') options ORDER BY kind, sort_order, name_fr, code',
            ]),
            ['now' => $this->clock->now()->format('Y-m-d H:i:s')],
        );

        $grouped = ['type' => [], 'region' => [], 'city' => [], 'amenity' => []];
        foreach ($rows as $row) {
            $grouped[(string) $row['kind']][] = $row;
        }

        return [
            'types' => $this->options($grouped['type'], $locale, false),
            'regions' => $this->options($grouped['region'], $locale),
            'cities' => $this->options($grouped['city'], $locale),
            'amenities' => $this->options($grouped['amenity'], $locale, false),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<Option>
     */
    private function options(array $rows, string $locale, bool $sortByLabel = true): array
    {
        $options = [];
        foreach ($rows as $row) {
            $options[] = new Option((string) $row['code'], PublicListingColumns::name($row, 'name', $locale));
        }
        if ($sortByLabel) {
            $collator = class_exists(\Collator::class) ? new \Collator($locale) : null;
            usort($options, static fn (Option $a, Option $b): int => ($collator?->compare($a->label, $b->label) ?? strcmp($a->label, $b->label)) ?: strcmp($a->code, $b->code));
        }

        return $options;
    }
}
