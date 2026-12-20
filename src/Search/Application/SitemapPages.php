<?php

declare(strict_types=1);

namespace App\Search\Application;

use App\Search\Domain\ListingSlug;
use App\Search\Infrastructure\PublicListingPredicate;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Clock\ClockInterface;

/**
 * Pages du sitemap (L4-l), lues par la MEME porte que le catalogue : PublicListingPredicate::AVAILABLE ("publiee ET non expiree", calculee a chaque
 * requete, donc sans dependre du passage de la commande d'expiration). Aucune entite n'est chargee : lignes SQL minimales, lues une par une (flux),
 * par pages de taille fixe ; aucune annonce brouillon, expiree, suspendue ou reservee n'y figure, et aucune page privee non plus.
 * Une ville, un type ou une agence sans annonce disponible n'a pas d'entree (ces pages sont `noindex`).
 */
final class SitemapPages
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    /** Nombre d'annonces disponibles (donc de fiches indexables). */
    public function listingCount(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM listing l WHERE '.PublicListingPredicate::AVAILABLE,
            ['now' => $this->now()],
        );
    }

    /**
     * Une page (numerotee a partir de 1) de fiches, en ordre stable (cle primaire), lues en flux.
     *
     * @return \Generator<int, SitemapEntry>
     */
    public function listings(int $page, int $pageSize): \Generator
    {
        $rows = $this->connection->iterateAssociative(
            'SELECT l.reference, l.title, l.updated_at FROM listing l WHERE '.PublicListingPredicate::AVAILABLE.' ORDER BY l.id LIMIT :limit OFFSET :offset',
            ['now' => $this->now(), 'limit' => $pageSize, 'offset' => (max(1, $page) - 1) * $pageSize],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );
        foreach ($rows as $row) {
            yield new SitemapEntry(
                SitemapEntry::LISTING,
                ListingSlug::urlKey((string) $row['reference'], (string) $row['title']),
                null,
                new \DateTimeImmutable((string) $row['updated_at']),
            );
        }
    }

    /**
     * Catalogue indexable (L4-m) : operation seule, puis operation + type (types actifs), pour ce qui a au moins une annonce disponible.
     *
     * @return \Generator<int, SitemapEntry>
     */
    public function catalogPages(): \Generator
    {
        $params = ['now' => $this->now()];
        foreach ($this->connection->iterateAssociative(
            'SELECT l.operation, MAX(l.updated_at) AS updated FROM listing l WHERE '.PublicListingPredicate::AVAILABLE.' GROUP BY l.operation ORDER BY l.operation',
            $params,
        ) as $row) {
            yield new SitemapEntry(SitemapEntry::CATALOG_OPERATION, self::operation($row), null, $this->date($row));
        }

        foreach ($this->connection->iterateAssociative(
            'SELECT l.operation, t.code AS type_code, MAX(l.updated_at) AS updated FROM listing l JOIN property p ON p.id = l.property_id JOIN property_type t ON t.id = p.type_id'
            .' WHERE '.PublicListingPredicate::AVAILABLE.' AND t.active GROUP BY l.operation, t.code ORDER BY l.operation, t.code',
            $params,
        ) as $row) {
            yield new SitemapEntry(SitemapEntry::CATALOG_TYPE, self::operation($row), (string) $row['type_code'], $this->date($row));
        }
    }

    /**
     * Pages ville, puis ville + type (types actifs), pour ce qui a au moins une annonce disponible.
     *
     * @return \Generator<int, SitemapEntry>
     */
    public function cityPages(): \Generator
    {
        $params = ['now' => $this->now()];
        foreach ($this->connection->iterateAssociative(
            'SELECT c.code AS city_code, MAX(l.updated_at) AS updated FROM listing l JOIN property p ON p.id = l.property_id JOIN city c ON c.id = p.city_id'
            .' WHERE '.PublicListingPredicate::AVAILABLE.' GROUP BY c.code ORDER BY c.code',
            $params,
        ) as $row) {
            yield new SitemapEntry(SitemapEntry::CITY, (string) $row['city_code'], null, $this->date($row));
        }

        foreach ($this->connection->iterateAssociative(
            'SELECT c.code AS city_code, t.code AS type_code, MAX(l.updated_at) AS updated FROM listing l JOIN property p ON p.id = l.property_id'
            .' JOIN city c ON c.id = p.city_id JOIN property_type t ON t.id = p.type_id'
            .' WHERE '.PublicListingPredicate::AVAILABLE.' AND t.active GROUP BY c.code, t.code ORDER BY c.code, t.code',
            $params,
        ) as $row) {
            yield new SitemapEntry(SitemapEntry::CITY_TYPE, (string) $row['city_code'], (string) $row['type_code'], $this->date($row));
        }
    }

    /**
     * Agences au profil ACTIVE et ayant au moins une annonce disponible (sans annonce, la page est `noindex`). Pas de `lastmod` : la table
     * `organization` n'a pas de date de modification fiable, et on n'en invente pas.
     *
     * @return \Generator<int, SitemapEntry>
     */
    public function agencyPages(): \Generator
    {
        foreach ($this->connection->iterateAssociative(
            'SELECT DISTINCT o.slug FROM organization o JOIN property p ON p.organization_id = o.id JOIN listing l ON l.property_id = p.id'
            .' WHERE o.public_profile_enabled AND '.PublicListingPredicate::AVAILABLE.' ORDER BY o.slug',
            ['now' => $this->now()],
        ) as $row) {
            yield new SitemapEntry(SitemapEntry::AGENCY, (string) $row['slug']);
        }
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function operation(array $row): string
    {
        return 'rent' === $row['operation'] ? 'rent' : 'buy';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function date(array $row): ?\DateTimeImmutable
    {
        return isset($row['updated']) ? new \DateTimeImmutable((string) $row['updated']) : null;
    }
}
