<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use App\Search\Application\MapPoints;
use App\Search\Domain\ListingSlug;
use App\Search\Domain\MapPoint;
use App\Search\Domain\MapResult;
use App\Search\Domain\PublicLocation;
use App\Search\Domain\SearchCriteria;
use App\Search\Domain\SortOrder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Points de carte en SQL parametre (DBAL), LECTURE SEULE. Une seule requete, quel que soit le nombre de points (aucun N+1) ; les filtres et
 * le predicat de visibilite sont CEUX du catalogue (CriteriaSql, PublicListingPredicate). Le rectangle est teste sur les coordonnees ARRONDIES
 * (CriteriaSql) et les points renvoyes sont arrondis par PublicLocation::degrade : la position exacte lue ici n'est jamais conservee ni renvoyee.
 * On lit MAX + 1 lignes pour savoir s'il y en a davantage (truncated) sans compter.
 */
final class DbalMapPoints implements MapPoints
{
    private readonly int $maxPoints;

    private const SELECT = 'SELECT l.reference, l.title, l.price_mode, l.price_amount, l.price_currency, l.rent_period, p.latitude, p.longitude';

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        #[Autowire('%app.map.max_points%')]
        int $maxPoints = MapResult::MAX_POINTS,
    ) {
        // Jamais plus que le plafond du contrat JSON (500), quelle que soit la configuration.
        $this->maxPoints = max(1, min($maxPoints, MapResult::MAX_POINTS));
    }

    public function within(SearchCriteria $criteria): MapResult
    {
        if (null === $criteria->bbox) {
            throw new \InvalidArgumentException('A bounding box is required to read map points.');
        }

        [$where, $params, $types] = CriteriaSql::where($criteria, $this->clock->now());
        $rows = $this->connection->fetchAllAssociative(
            implode(' ', [
                self::SELECT,
                PublicListingColumns::COUNT_FROM,
                'WHERE', $where,
                'ORDER BY', CriteriaSql::orderBy(SortOrder::Newest, false),
                'LIMIT :limit',
            ]),
            $params + ['limit' => $this->maxPoints + 1],
            $types + ['limit' => ParameterType::INTEGER],
        );

        $truncated = \count($rows) > $this->maxPoints;
        $points = [];
        foreach (\array_slice($rows, 0, $this->maxPoints) as $row) {
            $location = PublicLocation::degrade($row['latitude'], $row['longitude']);
            if (null === $location) {
                continue;
            }
            $reference = (string) $row['reference'];
            $title = (string) $row['title'];
            $points[] = new MapPoint($reference, ListingSlug::urlKey($reference, $title), $title, PublicListingColumns::price($row), $location);
        }

        return new MapResult($points, $truncated, $this->maxPoints);
    }
}
