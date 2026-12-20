<?php

declare(strict_types=1);

namespace App\Search\Domain;

use App\Property\Domain\Operation;

/**
 * Criteres d'une recherche publique : valeur IMMUABLE produite par un SEUL parseur (SearchCriteriaParser).
 * Tout ce qui est ici est deja valide, borne et type : les couches suivantes (SQL, gabarits, SEO) ne revalident rien.
 *
 * Prix en unites entieres de la devise de reference (dinars, SearchCriteria::CURRENCY) ; surfaces en m2 ; pieces/chambres/
 * salles de bain = "au moins N". Les codes sont ceux des referentiels (city.code, district.code, property_type.code...).
 *
 * @phpstan-type Query array<string, string|list<string>>
 */
final readonly class SearchCriteria
{
    /** Devise unique des filtres de prix (le catalogue est tunisien) : les annonces dans une autre devise sont exclues d'un filtre de prix. */
    public const CURRENCY = 'TND';
    public const MAX_PAGE = 40;
    public const PER_PAGE_CHOICES = [12, 24, 48];
    public const DEFAULT_PER_PAGE = 24;
    public const MAX_AMENITIES = 8;
    public const SINCE_CHOICES = [1, 7, 30];
    public const QUERY_MAX_LENGTH = 100;
    public const QUERY_MAX_WORDS = 8;
    public const PRICE_CEILING = 1_000_000_000;
    public const AREA_CEILING = 1_000_000;
    public const COUNT_CEILING = 20;

    /**
     * @param list<string> $amenities         codes d'equipements (ET), tries, sans doublon, 8 au plus
     * @param list<string> $ignoredParameters noms des parametres recus mais rejetes (inconnus, hors bornes, mal formes) ; absents de l'URL canonique
     */
    public function __construct(
        public ?Operation $operation = null,
        public ?string $type = null,
        public ?string $city = null,
        public ?string $district = null,
        public ?string $region = null,
        public ?int $priceMin = null,
        public ?int $priceMax = null,
        public ?int $areaMin = null,
        public ?int $areaMax = null,
        public ?int $rooms = null,
        public ?int $bedrooms = null,
        public ?int $bathrooms = null,
        public array $amenities = [],
        public bool $newBuild = false,
        public ?int $sinceDays = null,
        public ?string $query = null,
        public ?string $reference = null,
        public SortOrder $sort = SortOrder::Newest,
        public int $page = 1,
        public int $perPage = self::DEFAULT_PER_PAGE,
        public ViewMode $view = ViewMode::Grid,
        public ?BoundingBox $bbox = null,
        public array $ignoredParameters = [],
    ) {
    }

    public function hasQuery(): bool
    {
        return null !== $this->query;
    }

    /** Nombre maximal de lignes sautees : borne la pagination (jamais d'OFFSET non borne, L4-f). */
    public function offset(): int
    {
        return (max(1, min($this->page, self::MAX_PAGE)) - 1) * $this->perPage;
    }

    public function pageIsBeyondTheCap(): bool
    {
        return $this->page > self::MAX_PAGE;
    }

    /**
     * Copie avec modifications (arguments nommes de ce constructeur).
     *
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    /**
     * Parametres de l'URL canonique : seulement ceux qui different de la valeur par defaut, tries par nom, valeurs normalisees.
     * Deux recherches equivalentes donnent EXACTEMENT la meme requete ; un parametre rejete n'y figure jamais.
     *
     * @return array<string, string|list<string>>
     */
    public function canonicalQuery(): array
    {
        $query = [];
        if (null !== $this->operation) {
            $query['op'] = Operation::Sale === $this->operation ? 'buy' : 'rent';
        }
        foreach (['type' => $this->type, 'city' => $this->city, 'district' => $this->district, 'region' => $this->region] as $name => $value) {
            if (null !== $value) {
                $query[$name] = $value;
            }
        }
        foreach (['price_min' => $this->priceMin, 'price_max' => $this->priceMax, 'area_min' => $this->areaMin, 'area_max' => $this->areaMax, 'rooms' => $this->rooms, 'bedrooms' => $this->bedrooms, 'bathrooms' => $this->bathrooms, 'since' => $this->sinceDays] as $name => $value) {
            if (null !== $value) {
                $query[$name] = (string) $value;
            }
        }
        if ([] !== $this->amenities) {
            $query['amenity'] = $this->amenities;
        }
        if ($this->newBuild) {
            $query['new'] = '1';
        }
        if (null !== $this->query) {
            $query['q'] = $this->query;
        }
        if (null !== $this->reference) {
            $query['ref'] = $this->reference;
        }
        if ($this->sort !== SortOrder::defaultFor($this->hasQuery())) {
            $query['sort'] = $this->sort->value;
        }
        if ($this->page > 1) {
            $query['page'] = (string) $this->page;
        }
        if (self::DEFAULT_PER_PAGE !== $this->perPage) {
            $query['per_page'] = (string) $this->perPage;
        }
        if (ViewMode::Grid !== $this->view) {
            $query['view'] = $this->view->value;
        }
        if (null !== $this->bbox) {
            $query['bbox'] = $this->bbox->toString();
        }
        ksort($query);

        return $query;
    }

    /** Chaine de requete canonique ("" si aucun critere), encodee RFC 3986. */
    public function canonicalQueryString(): string
    {
        return http_build_query($this->canonicalQuery(), '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * Indexable par les moteurs (L4-m) : page 1 SANS autre parametre que la chaine op > type > ville > quartier
     * (op seul, op+type, op+type+ville, op+type+ville+quartier). Tout le reste est noindex.
     */
    public function isIndexable(): bool
    {
        return $this->canonicalQuery() === $this->cleanBase()->canonicalQuery();
    }

    /**
     * "Base propre" la plus proche : la plus longue chaine indexable op > type > ville > quartier contenue dans ces criteres.
     * Sert de lien canonique aux pages filtrees, triees ou paginees.
     */
    public function cleanBase(): self
    {
        $operation = $this->operation;
        $type = null !== $operation ? $this->type : null;
        $city = null !== $type ? $this->city : null;
        $district = null !== $city ? $this->district : null;

        return new self(operation: $operation, type: $type, city: $city, district: $district);
    }
}
