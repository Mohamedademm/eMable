<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use App\Property\Domain\Operation;
use App\Search\Application\PublicListingQuery;
use App\Search\Domain\ListingReference;
use App\Search\Domain\ListingSlug;
use App\Search\Domain\PublicAmenity;
use App\Search\Domain\PublicListingView;
use App\Search\Domain\PublicLocation;
use App\Search\Domain\PublicPhoto;
use App\Search\Domain\PublicStatus;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Clock\ClockInterface;

/**
 * Lecture publique d'une fiche : une requete pour l'annonce (visible seulement : PublicListingPredicate::VISIBLE), une pour les photos,
 * une pour les equipements. Les colonnes de contact, la ligne d'adresse et les coordonnees exactes ne sont JAMAIS lues.
 */
final class DbalPublicListingQuery implements PublicListingQuery
{
    private const VIEW_SELECT = 'SELECT l.id AS listing_id, p.id AS property_id, l.reference, l.status, l.title, l.description, l.operation, '
        .'l.price_mode, l.price_amount, l.price_currency, l.rent_period, l.published_at, l.updated_at, '
        .'t.code AS type_code, t.name_fr AS type_fr, t.name_ar AS type_ar, t.name_en AS type_en, '
        .'c.code AS city_code, c.name_fr AS city_fr, c.name_ar AS city_ar, c.name_en AS city_en, '
        .'r.name_fr AS region_fr, r.name_ar AS region_ar, r.name_en AS region_en, '
        .'d.code AS district_code, d.name_fr AS district_fr, d.name_ar AS district_ar, d.name_en AS district_en, '
        .'p.living_area, p.land_area, p.rooms, p.bedrooms, p.bathrooms, p.floor, p.year_built, p.new_build, p.latitude, p.longitude, '
        .'o.name AS agency_name '
        .'FROM listing l '
        .'JOIN property p ON p.id = l.property_id '
        .'JOIN property_type t ON t.id = p.type_id '
        .'JOIN city c ON c.id = p.city_id '
        .'JOIN region r ON r.id = c.region_id '
        .'LEFT JOIN district d ON d.id = p.district_id '
        .'LEFT JOIN organization o ON o.id = p.organization_id '
        .'WHERE l.reference = :reference AND '.PublicListingPredicate::VISIBLE;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    public function findByReference(string $reference, string $locale): ?PublicListingView
    {
        $reference = ListingReference::normalize($reference);
        if (null === $reference) {
            return null;
        }

        $row = $this->connection->fetchAssociative(self::VIEW_SELECT, ['reference' => $reference, 'now' => $this->now()]);
        if (false === $row) {
            return null;
        }

        $photos = $this->connection->fetchAllAssociative(
            'SELECT m.id, m.caption, m.width, m.height, m.is_primary FROM listing_media m WHERE m.listing_id = :listing ORDER BY m.position, m.id',
            ['listing' => $row['listing_id']],
        );
        $amenities = $this->connection->fetchAllAssociative(
            'SELECT a.code, a.name_fr, a.name_ar, a.name_en FROM property_amenity pa JOIN amenity a ON a.id = pa.amenity_id WHERE pa.property_id = :property ORDER BY a.sort_order, a.code',
            ['property' => $row['property_id']],
        );

        $title = (string) $row['title'];

        return new PublicListingView(
            reference: (string) $row['reference'],
            urlKey: ListingSlug::urlKey((string) $row['reference'], $title),
            status: 'reserved' === $row['status'] ? PublicStatus::Reserved : PublicStatus::Available,
            title: $title,
            description: (string) $row['description'],
            operation: Operation::from((string) $row['operation']),
            price: PublicListingColumns::price($row),
            typeCode: (string) $row['type_code'],
            typeName: PublicListingColumns::name($row, 'type', $locale),
            cityCode: (string) $row['city_code'],
            cityName: PublicListingColumns::name($row, 'city', $locale),
            regionName: PublicListingColumns::name($row, 'region', $locale),
            districtCode: isset($row['district_code']) ? (string) $row['district_code'] : null,
            districtName: isset($row['district_code']) ? PublicListingColumns::name($row, 'district', $locale) : null,
            livingArea: PublicListingColumns::nullableInt($row['living_area']),
            landArea: PublicListingColumns::nullableInt($row['land_area']),
            rooms: PublicListingColumns::nullableInt($row['rooms']),
            bedrooms: PublicListingColumns::nullableInt($row['bedrooms']),
            bathrooms: PublicListingColumns::nullableInt($row['bathrooms']),
            floor: PublicListingColumns::nullableInt($row['floor']),
            yearBuilt: PublicListingColumns::nullableInt($row['year_built']),
            newBuild: (bool) $row['new_build'],
            amenities: array_map(
                static fn (array $a): PublicAmenity => new PublicAmenity((string) $a['code'], PublicListingColumns::name($a, 'name', $locale)),
                $amenities,
            ),
            photos: array_map(
                static fn (array $m): PublicPhoto => new PublicPhoto((string) $m['id'], isset($m['caption']) ? (string) $m['caption'] : null, (int) $m['width'], (int) $m['height'], (bool) $m['is_primary']),
                $photos,
            ),
            // L4-c : TOUJOURS une zone arrondie, que l'adresse soit masquee ou non (decision du commanditaire du 2026-12-20).
            location: PublicLocation::degrade($row['latitude'], $row['longitude']),
            agencyName: isset($row['agency_name']) ? (string) $row['agency_name'] : null,
            publishedAt: new \DateTimeImmutable((string) $row['published_at']),
            updatedAt: new \DateTimeImmutable((string) $row['updated_at']),
        );
    }

    public function visibility(string $reference): ?PublicStatus
    {
        $reference = ListingReference::normalize($reference);
        if (null === $reference) {
            return null;
        }

        $row = $this->connection->fetchAssociative(
            'SELECT l.status, l.published_at, l.expires_at FROM listing l WHERE l.reference = :reference',
            ['reference' => $reference],
        );
        if (false === $row) {
            return null;
        }

        return PublicStatus::of(
            (string) $row['status'],
            isset($row['published_at']) ? new \DateTimeImmutable((string) $row['published_at']) : null,
            isset($row['expires_at']) ? new \DateTimeImmutable((string) $row['expires_at']) : null,
            $this->clock->now(),
        );
    }

    public function latest(string $locale, int $limit = 8): array
    {
        $rows = $this->connection->fetchAllAssociative(
            implode(' ', [
                PublicListingColumns::CARD_SELECT, PublicListingColumns::CARD_FROM,
                'WHERE', PublicListingPredicate::AVAILABLE,
                'ORDER BY l.published_at DESC, l.id DESC LIMIT :limit',
            ]),
            ['now' => $this->now(), 'limit' => max(1, min($limit, 24))],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(static fn (array $row) => PublicListingColumns::card($row, $locale), $rows);
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
