<?php

declare(strict_types=1);

namespace App\Search\Domain;

use App\Property\Domain\Operation;

/**
 * SEUL point d'entree des parametres de recherche (L4-e) : liste blanche stricte, valeurs typees ; tout ce qui est inconnu, mal forme
 * ou hors bornes est IGNORE (jamais une erreur, jamais une valeur "corrigee" en silence) et note dans ignoredParameters.
 *
 * Aucune valeur n'est jamais concatenee a du SQL : le parseur ne produit que des types simples valides ; le SQL lie tout en parametres.
 */
final class SearchCriteriaParser
{
    private const CODE = '/\A[a-z0-9][a-z0-9_-]{0,99}\z/D';
    private const REGION_CODE = '/\A[A-Z0-9][A-Z0-9_-]{0,11}\z/D';

    /** Parametres connus (hors amenity[]) : tout autre nom est ignore. */
    private const KNOWN = ['op', 'type', 'city', 'district', 'region', 'price_min', 'price_max', 'area_min', 'area_max', 'rooms', 'bedrooms', 'bathrooms', 'amenity', 'new', 'since', 'q', 'ref', 'sort', 'page', 'per_page', 'view', 'bbox'];

    /**
     * @param array<array-key, mixed> $query typiquement $request->query->all()
     */
    public function parse(array $query): SearchCriteria
    {
        $ignored = [];
        foreach (array_keys($query) as $name) {
            if (!\in_array((string) $name, self::KNOWN, true)) {
                $ignored[] = (string) $name;
            }
        }

        $operation = $this->choice($query, 'op', $ignored, ['buy' => Operation::Sale, 'rent' => Operation::Rent]);
        $type = $this->code($query, 'type', $ignored);
        $city = $this->code($query, 'city', $ignored);
        $district = $this->code($query, 'district', $ignored);
        $region = $this->regionCode($query, 'region', $ignored);

        $priceMin = $this->integer($query, 'price_min', $ignored, 0, SearchCriteria::PRICE_CEILING);
        $priceMax = $this->integer($query, 'price_max', $ignored, 0, SearchCriteria::PRICE_CEILING);
        $areaMin = $this->integer($query, 'area_min', $ignored, 0, SearchCriteria::AREA_CEILING);
        $areaMax = $this->integer($query, 'area_max', $ignored, 0, SearchCriteria::AREA_CEILING);
        [$priceMin, $priceMax] = $this->range('price_min', 'price_max', $priceMin, $priceMax, $ignored);
        [$areaMin, $areaMax] = $this->range('area_min', 'area_max', $areaMin, $areaMax, $ignored);
        // "au moins 0" ne filtre rien : absent.
        $priceMin = 0 === $priceMin ? null : $priceMin;
        $areaMin = 0 === $areaMin ? null : $areaMin;

        $rooms = $this->atLeast($this->integer($query, 'rooms', $ignored, 0, SearchCriteria::COUNT_CEILING));
        $bedrooms = $this->atLeast($this->integer($query, 'bedrooms', $ignored, 0, SearchCriteria::COUNT_CEILING));
        $bathrooms = $this->atLeast($this->integer($query, 'bathrooms', $ignored, 0, SearchCriteria::COUNT_CEILING));

        $since = $this->integer($query, 'since', $ignored, 0, 365);
        if (null !== $since && !\in_array($since, SearchCriteria::SINCE_CHOICES, true)) {
            $ignored[] = 'since';
            $since = null;
        }

        $text = $this->text($query, 'q', $ignored);
        $reference = null;
        if (\array_key_exists('ref', $query)) {
            $reference = \is_string($query['ref']) ? ListingReference::normalize($query['ref']) : null;
            if (null === $reference && '' !== trim(\is_string($query['ref']) ? $query['ref'] : 'x')) {
                $ignored[] = 'ref';
            }
        }

        $requestedSort = $this->choice($query, 'sort', $ignored, array_column(SortOrder::cases(), null, 'value'));
        $default = SortOrder::defaultFor(null !== $text);
        // La pertinence n'a de sens qu'avec une recherche textuelle : sans elle, tri par defaut.
        $sort = null === $requestedSort || (SortOrder::Relevance === $requestedSort && null === $text) ? $default : $requestedSort;

        $perPage = $this->integer($query, 'per_page', $ignored, 1, 1000);
        if (null !== $perPage && !\in_array($perPage, SearchCriteria::PER_PAGE_CHOICES, true)) {
            $ignored[] = 'per_page';
            $perPage = null;
        }

        $bbox = null;
        if (\array_key_exists('bbox', $query)) {
            $bbox = \is_string($query['bbox']) ? BoundingBox::tryParse($query['bbox']) : null;
            if (null === $bbox) {
                $ignored[] = 'bbox';
            }
        }

        $new = false;
        if (\array_key_exists('new', $query)) {
            if (\is_string($query['new']) && \in_array(strtolower(trim($query['new'])), ['1', 'true', 'on', 'yes'], true)) {
                $new = true;
            } elseif (!\is_string($query['new']) || !\in_array(strtolower(trim($query['new'])), ['', '0', 'false', 'off', 'no'], true)) {
                $ignored[] = 'new';
            }
        }

        return new SearchCriteria(
            operation: $operation,
            type: $type,
            city: $city,
            district: $district,
            region: $region,
            priceMin: $priceMin,
            priceMax: $priceMax,
            areaMin: $areaMin,
            areaMax: $areaMax,
            rooms: $rooms,
            bedrooms: $bedrooms,
            bathrooms: $bathrooms,
            amenities: $this->amenities($query, $ignored),
            newBuild: $new,
            sinceDays: $since,
            query: $text,
            reference: $reference,
            sort: $sort,
            page: $this->page($query),
            perPage: $perPage ?? SearchCriteria::DEFAULT_PER_PAGE,
            view: $this->choice($query, 'view', $ignored, array_column(ViewMode::cases(), null, 'value')) ?? ViewMode::Grid,
            bbox: $bbox,
            ignoredParameters: array_values(array_unique($ignored)),
        );
    }

    /**
     * @param array<array-key, mixed> $query
     * @param list<string>            $ignored
     * @param array<string, T>        $choices
     *
     * @template T of \UnitEnum
     *
     * @return T|null
     */
    private function choice(array $query, string $name, array &$ignored, array $choices): ?\UnitEnum
    {
        if (!\array_key_exists($name, $query)) {
            return null;
        }
        $value = $query[$name];
        if (\is_string($value) && isset($choices[strtolower(trim($value))])) {
            return $choices[strtolower(trim($value))];
        }
        if (!\is_string($value) || '' !== trim($value)) {
            $ignored[] = $name;
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $query
     * @param list<string>            $ignored
     */
    private function code(array $query, string $name, array &$ignored): ?string
    {
        if (!\array_key_exists($name, $query)) {
            return null;
        }
        $value = $query[$name];
        if (\is_string($value) && 1 === preg_match(self::CODE, $candidate = strtolower(trim($value)))) {
            return $candidate;
        }
        if (!\is_string($value) || '' !== trim($value)) {
            $ignored[] = $name;
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $query
     * @param list<string>            $ignored
     */
    private function regionCode(array $query, string $name, array &$ignored): ?string
    {
        if (!\array_key_exists($name, $query)) {
            return null;
        }
        $value = $query[$name];
        if (\is_string($value) && 1 === preg_match(self::REGION_CODE, $candidate = strtoupper(trim($value)))) {
            return $candidate;
        }
        if (!\is_string($value) || '' !== trim($value)) {
            $ignored[] = $name;
        }

        return null;
    }

    /**
     * Entier decimal strict (chiffres seulement, 10 au plus) dans [min, max] ; sinon ignore.
     *
     * @param array<array-key, mixed> $query
     * @param list<string>            $ignored
     */
    private function integer(array $query, string $name, array &$ignored, int $min, int $max): ?int
    {
        if (!\array_key_exists($name, $query)) {
            return null;
        }
        $value = $query[$name];
        if (\is_string($value) && 1 === preg_match('/\A\d{1,10}\z/D', $candidate = trim($value))) {
            $number = (int) $candidate;
            if ($number >= $min && $number <= $max) {
                return $number;
            }
        }
        if (!\is_string($value) || '' !== trim($value)) {
            $ignored[] = $name;
        }

        return null;
    }

    /**
     * @param list<string> $ignored
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function range(string $minName, string $maxName, ?int $min, ?int $max, array &$ignored): array
    {
        if (null !== $min && null !== $max && $min > $max) {
            $ignored[] = $minName;
            $ignored[] = $maxName;

            return [null, null];
        }

        return [$min, $max];
    }

    private function atLeast(?int $count): ?int
    {
        return null === $count || 0 === $count ? null : $count;
    }

    /**
     * Recherche textuelle : UTF-8 valide, sans caracteres de controle, espaces reduits, 100 caracteres et 8 mots au plus
     * (le reste est coupe : une saisie de 5 000 caracteres ne coute jamais plus qu'une saisie de 100).
     *
     * @param array<array-key, mixed> $query
     * @param list<string>            $ignored
     */
    private function text(array $query, string $name, array &$ignored): ?string
    {
        if (!\array_key_exists($name, $query)) {
            return null;
        }
        $value = $query[$name];
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            $ignored[] = $name;

            return null;
        }
        // Avant toute coupe : le texte brut peut etre tres long, on ne travaille que sur le debut.
        $value = mb_substr($value, 0, SearchCriteria::QUERY_MAX_LENGTH * 4);
        if (class_exists(\Normalizer::class)) {
            $value = \Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value;
        }
        $value = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Cs}\x{FFFD}]+/u', ' ', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        $words = explode(' ', $value);
        $value = implode(' ', \array_slice($words, 0, SearchCriteria::QUERY_MAX_WORDS));
        $value = trim(mb_substr($value, 0, SearchCriteria::QUERY_MAX_LENGTH));

        return '' === $value ? null : $value;
    }

    /**
     * @param array<array-key, mixed> $query
     * @param list<string>            $ignored
     *
     * @return list<string>
     */
    private function amenities(array $query, array &$ignored): array
    {
        if (!\array_key_exists('amenity', $query)) {
            return [];
        }
        $raw = $query['amenity'];
        if (!\is_array($raw)) {
            $ignored[] = 'amenity';

            return [];
        }

        $codes = [];
        foreach ($raw as $value) {
            if (\is_string($value) && 1 === preg_match(self::CODE, $candidate = strtolower(trim($value)))) {
                $codes[$candidate] = true;
            } else {
                $ignored[] = 'amenity';
            }
        }
        $codes = array_keys($codes);
        sort($codes, \SORT_STRING);
        if (\count($codes) > SearchCriteria::MAX_AMENITIES) {
            $ignored[] = 'amenity';
            $codes = \array_slice($codes, 0, SearchCriteria::MAX_AMENITIES);
        }

        return $codes;
    }

    /**
     * Page : entier >= 1 ; non numerique, vide ou <= 0 => 1. Un numero trop grand est CONSERVE (6 chiffres au plus) pour que
     * l'appelant le refuse (404 au-dela de MAX_PAGE) au lieu de le ramener silencieusement a une page valide.
     *
     * @param array<array-key, mixed> $query
     */
    private function page(array $query): int
    {
        $value = $query['page'] ?? null;
        if (!\is_string($value) || 1 !== preg_match('/\A\d{1,6}\z/D', trim($value))) {
            return 1;
        }

        return max(1, (int) trim($value));
    }
}
