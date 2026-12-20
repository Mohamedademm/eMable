<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use App\Search\Application\CityStats;
use App\Search\Domain\CityStatistics;
use App\Search\Domain\SearchCriteria;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

/**
 * Donnees reelles d'une ville : decompte des annonces DISPONIBLES et fourchette de prix des annonces a prix fixe en dinars.
 * Pour la location, seules les annonces louees au MOIS entrent dans la fourchette (periodes non comparables sinon).
 */
final class DbalCityStats implements CityStats
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    public function forCity(string $cityCode, ?string $typeCode, string $locale): ?CityStatistics
    {
        $city = $this->connection->fetchAssociative(
            'SELECT c.code, c.name_fr, c.name_ar, c.name_en, r.name_fr AS region_fr, r.name_ar AS region_ar, r.name_en AS region_en FROM city c JOIN region r ON r.id = c.region_id WHERE c.code = :city',
            ['city' => $cityCode],
        );
        if (false === $city) {
            return null;
        }

        $params = ['now' => $this->clock->now()->format('Y-m-d H:i:s'), 'city' => $cityCode, 'currency' => SearchCriteria::CURRENCY];
        $typeFilter = '';
        if (null !== $typeCode) {
            $typeFilter = 'AND t.code = :type';
            $params['type'] = $typeCode;
        }

        $rows = $this->connection->fetchAllAssociative(
            implode(' ', [
                'SELECT l.operation, COUNT(*) AS total,',
                'COUNT(l.price_amount) FILTER (WHERE l.price_mode = \'fixed\' AND l.price_currency = :currency AND (l.operation = \'sale\' OR l.rent_period = \'month\')) AS priced,',
                'MIN(l.price_amount) FILTER (WHERE l.price_mode = \'fixed\' AND l.price_currency = :currency AND (l.operation = \'sale\' OR l.rent_period = \'month\')) AS price_min,',
                'MAX(l.price_amount) FILTER (WHERE l.price_mode = \'fixed\' AND l.price_currency = :currency AND (l.operation = \'sale\' OR l.rent_period = \'month\')) AS price_max',
                'FROM listing l JOIN property p ON p.id = l.property_id JOIN property_type t ON t.id = p.type_id JOIN city c ON c.id = p.city_id',
                'WHERE', PublicListingPredicate::AVAILABLE, 'AND c.code = :city', $typeFilter,
                'GROUP BY l.operation',
            ]),
            $params,
        );

        $count = 0;
        $ranges = [];
        foreach ($rows as $row) {
            $count += (int) $row['total'];
            if ((int) $row['priced'] > 0) {
                $ranges[(string) $row['operation']] = ['count' => (int) $row['priced'], 'min' => (int) $row['price_min'], 'max' => (int) $row['price_max']];
            }
        }

        return new CityStatistics(
            (string) $city['code'],
            PublicListingColumns::name($city, 'name', $locale),
            PublicListingColumns::name($city, 'region', $locale),
            $count,
            $ranges,
        );
    }
}
