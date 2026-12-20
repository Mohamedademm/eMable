<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use App\Search\Application\AgencyListings;
use App\Search\Domain\ListingReference;
use App\Search\Domain\SearchCriteria;
use App\Search\Domain\SearchResult;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** Annonces disponibles d'une agence : PublicListingPredicate::AVAILABLE + p.organization_id, cartes en UNE requete, total plafonne. */
final class DbalAgencyListings implements AgencyListings
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    public function page(string $organizationId, string $locale, int $page = 1, int $perPage = 24): SearchResult
    {
        $page = max(1, min($page, SearchCriteria::MAX_PAGE));
        $perPage = max(1, min($perPage, 48));
        if (!Uuid::isValid($organizationId)) {
            return new SearchResult([], 0, false, $page, $perPage);
        }
        $params = ['now' => $this->clock->now()->format('Y-m-d H:i:s'), 'organization' => $organizationId];

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM (SELECT 1 FROM listing l JOIN property p ON p.id = l.property_id WHERE '.PublicListingPredicate::AVAILABLE
            .' AND p.organization_id = :organization LIMIT :cap) c',
            $params + ['cap' => SearchResult::COUNT_CAP + 1],
            ['cap' => ParameterType::INTEGER],
        );
        $capped = $total > SearchResult::COUNT_CAP;
        $total = min($total, SearchResult::COUNT_CAP);
        if (0 === $total) {
            return new SearchResult([], 0, false, $page, $perPage);
        }

        $rows = $this->connection->fetchAllAssociative(
            implode(' ', [
                PublicListingColumns::CARD_SELECT, PublicListingColumns::CARD_FROM,
                'WHERE', PublicListingPredicate::AVAILABLE, 'AND p.organization_id = :organization',
                'ORDER BY l.published_at DESC, l.id DESC LIMIT :limit OFFSET :offset',
            ]),
            $params + ['limit' => $perPage, 'offset' => ($page - 1) * $perPage],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return new SearchResult(
            array_map(static fn (array $row) => PublicListingColumns::card($row, $locale), $rows),
            $total,
            $capped,
            $page,
            $perPage,
        );
    }

    public function profileSlugOfListing(string $reference): ?string
    {
        $reference = ListingReference::normalize($reference);
        if (null === $reference) {
            return null;
        }

        $slug = $this->connection->fetchOne(
            'SELECT o.slug FROM listing l JOIN property p ON p.id = l.property_id JOIN organization o ON o.id = p.organization_id WHERE l.reference = :reference AND '
            .PublicListingPredicate::VISIBLE.' AND o.public_profile_enabled',
            ['reference' => $reference, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
        );

        return false === $slug ? null : (string) $slug;
    }
}
