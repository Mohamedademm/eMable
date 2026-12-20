<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use App\Search\Application\SimilarListings;
use App\Search\Domain\ListingReference;
use App\Search\Domain\PublicStatus;
use App\Search\Domain\SearchCriteria;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Clock\ClockInterface;

/**
 * Annonces voisines d'une annonce : meme operation, meme ville, meme categorie de bien, prix a +-30 % quand l'annonce de reference
 * a un prix fixe en dinars. Ordre : meme type d'abord, puis proximite du prix, puis de la surface, puis la plus recente (ordre total).
 * Seules les annonces DISPONIBLES sont proposees ; l'annonce de reference est toujours exclue (par reference, pas par identifiant interne).
 */
final class DbalSimilarListings implements SimilarListings
{
    private const ANCHOR = 'SELECT l.status, l.published_at, l.expires_at, l.operation, l.price_amount, l.price_currency, p.city_id, p.type_id, t.category, '
        .'COALESCE(p.living_area, p.land_area) AS area '
        .'FROM listing l JOIN property p ON p.id = l.property_id JOIN property_type t ON t.id = p.type_id WHERE l.reference = :reference';

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    public function forReference(string $reference, string $locale, int $limit = 6): array
    {
        $reference = ListingReference::normalize($reference);
        if (null === $reference) {
            return [];
        }
        $now = $this->clock->now();

        $anchor = $this->connection->fetchAssociative(self::ANCHOR, ['reference' => $reference]);
        if (false === $anchor) {
            return [];
        }
        $status = PublicStatus::of(
            (string) $anchor['status'],
            isset($anchor['published_at']) ? new \DateTimeImmutable((string) $anchor['published_at']) : null,
            isset($anchor['expires_at']) ? new \DateTimeImmutable((string) $anchor['expires_at']) : null,
            $now,
        );
        if (null === $status) {
            return [];
        }

        $params = [
            'now' => $now->format('Y-m-d H:i:s'),
            'reference' => $reference,
            'operation' => (string) $anchor['operation'],
            'city' => (string) $anchor['city_id'],
            'category' => (string) $anchor['category'],
            'type' => (string) $anchor['type_id'],
            'limit' => max(1, min($limit, 12)),
            'area' => null === $anchor['area'] ? null : (int) $anchor['area'],
        ];
        $types = ['limit' => ParameterType::INTEGER, 'area' => ParameterType::INTEGER];
        $where = [PublicListingPredicate::AVAILABLE, 'l.reference <> :reference', 'l.operation = :operation', 'p.city_id = :city', 't.category = :category'];

        $priceOrder = 'l.price_amount ASC NULLS LAST';
        if (null !== $anchor['price_amount'] && SearchCriteria::CURRENCY === $anchor['price_currency']) {
            $price = (int) $anchor['price_amount'];
            $where[] = 'l.price_currency = :currency AND l.price_amount BETWEEN :price_low AND :price_high';
            $params['currency'] = SearchCriteria::CURRENCY;
            $params['price_low'] = intdiv($price * 70, 100);
            $params['price_high'] = intdiv($price * 130, 100);
            $params['price'] = $price;
            $types += ['price_low' => ParameterType::INTEGER, 'price_high' => ParameterType::INTEGER, 'price' => ParameterType::INTEGER];
            $priceOrder = 'ABS(l.price_amount - :price) ASC';
        }

        $order = ['(p.type_id = :type) DESC', $priceOrder];
        if (null !== $params['area']) {
            $order[] = 'ABS(COALESCE(p.living_area, p.land_area) - :area) ASC NULLS LAST';
        } else {
            unset($params['area'], $types['area']);
        }
        $order[] = 'l.published_at DESC';
        $order[] = 'l.id DESC';

        $rows = $this->connection->fetchAllAssociative(
            implode(' ', [
                PublicListingColumns::CARD_SELECT, PublicListingColumns::CARD_FROM,
                'WHERE', implode(' AND ', $where),
                'ORDER BY', implode(', ', $order),
                'LIMIT :limit',
            ]),
            $params,
            $types,
        );

        return array_map(static fn (array $row) => PublicListingColumns::card($row, $locale), $rows);
    }
}
