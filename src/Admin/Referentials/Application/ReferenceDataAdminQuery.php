<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Application;

/**
 * Consultation d'un referentiel : recherche, filtres, tri et page. Toute valeur est ramenee a une valeur CONNUE
 * (liste blanche) : un tri ou un filtre inconnu retombe sur la valeur par defaut, jamais dans le SQL.
 */
final readonly class ReferenceDataAdminQuery
{
    public const PAGE_SIZE = 25;
    public const SEARCH_MAX = 100;
    public const SORTS = ['code', 'name', 'active', 'sort_order'];
    public const STATUSES = ['all', 'active', 'inactive'];

    public string $search;
    public string $status;
    public string $parent;
    public string $category;
    public string $sort;
    public string $direction;
    public int $page;
    public string $locale;

    public function __construct(
        string $search = '',
        string $status = 'all',
        string $parent = '',
        string $category = '',
        string $sort = 'code',
        string $direction = 'asc',
        int $page = 1,
        string $locale = 'fr',
    ) {
        $search = trim($search);
        $this->search = mb_check_encoding($search, 'UTF-8') ? mb_substr($search, 0, self::SEARCH_MAX) : '';
        $this->status = \in_array($status, self::STATUSES, true) ? $status : 'all';
        $this->parent = 1 === preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $parent) ? $parent : '';
        $this->category = \in_array($category, ReferenceDataAdminKind::categories(), true) ? $category : '';
        $this->sort = \in_array($sort, self::SORTS, true) ? $sort : 'code';
        $this->direction = 'desc' === strtolower($direction) ? 'desc' : 'asc';
        $this->page = max(1, min($page, 100_000));
        $this->locale = \in_array($locale, ['fr', 'ar', 'en'], true) ? $locale : 'fr';
    }

    /**
     * @param array<string, mixed> $query parametres de l'URL (valeurs non texte ignorees)
     */
    public static function fromArray(array $query, string $locale): self
    {
        $text = static fn (string $key, string $default = ''): string => isset($query[$key]) && \is_string($query[$key]) ? $query[$key] : $default;
        $page = $text('page', '1');

        return new self(
            $text('q'),
            $text('status', 'all'),
            $text('parent'),
            $text('category'),
            $text('sort', 'code'),
            $text('dir', 'asc'),
            1 === preg_match('/^[0-9]{1,6}$/D', $page) ? (int) $page : 1,
            $locale,
        );
    }

    /**
     * Parametres d'URL non vides pour relier la page (tri, filtres) : sert aux liens de pagination.
     *
     * @return array<string, string|int>
     */
    public function toUrlParameters(): array
    {
        return array_filter([
            'q' => $this->search,
            'status' => 'all' === $this->status ? '' : $this->status,
            'parent' => $this->parent,
            'category' => $this->category,
            'sort' => 'code' === $this->sort ? '' : $this->sort,
            'dir' => 'asc' === $this->direction ? '' : $this->direction,
        ], static fn (string $value): bool => '' !== $value);
    }
}
