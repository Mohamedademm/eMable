<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\PriceMode;
use App\Property\Domain\RentPeriod;
use App\Search\Domain\ListingSlug;
use App\Search\Domain\PublicCard;

/**
 * Projection SQL commune des cartes (une seule requete par page : aucun N+1) et conversion ligne -> DTO.
 * Les trois langues sont lues et la bonne est choisie ICI : aucun nom de colonne n'est jamais construit a partir d'une valeur externe.
 */
final class PublicListingColumns
{
    public const CARD_SELECT = 'SELECT l.reference, l.title, l.operation, l.price_mode, l.price_amount, l.price_currency, l.rent_period, l.published_at, '
        .'t.code AS type_code, t.name_fr AS type_fr, t.name_ar AS type_ar, t.name_en AS type_en, '
        .'c.code AS city_code, c.name_fr AS city_fr, c.name_ar AS city_ar, c.name_en AS city_en, '
        .'d.name_fr AS district_fr, d.name_ar AS district_ar, d.name_en AS district_en, '
        .'p.living_area, p.land_area, p.rooms, p.bedrooms, p.bathrooms, p.new_build, '
        .'pm.id AS photo_id, pm.caption AS photo_caption, o.name AS agency_name';

    /** Jointures de la page de resultats : la photo principale (index unique partiel) et l'agence sont lues avec la ligne. */
    public const CARD_FROM = 'FROM listing l '
        .'JOIN property p ON p.id = l.property_id '
        .'JOIN property_type t ON t.id = p.type_id '
        .'JOIN city c ON c.id = p.city_id '
        .'LEFT JOIN district d ON d.id = p.district_id '
        .'LEFT JOIN organization o ON o.id = p.organization_id '
        .'LEFT JOIN listing_media pm ON pm.listing_id = l.id AND pm.is_primary';

    /** Jointures du comptage : ce que les filtres referencent, rien de plus. */
    public const COUNT_FROM = 'FROM listing l '
        .'JOIN property p ON p.id = l.property_id '
        .'JOIN property_type t ON t.id = p.type_id '
        .'JOIN city c ON c.id = p.city_id '
        .'LEFT JOIN district d ON d.id = p.district_id';

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function name(array $row, string $prefix, string $locale): string
    {
        $value = $row[$prefix.'_'.('ar' === $locale || 'en' === $locale ? $locale : 'fr')] ?? null;

        return \is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function card(array $row, string $locale): PublicCard
    {
        $reference = (string) $row['reference'];
        $title = (string) $row['title'];
        $district = isset($row['district_fr']) ? self::name($row, 'district', $locale) : null;

        return new PublicCard(
            reference: $reference,
            urlKey: ListingSlug::urlKey($reference, $title),
            title: $title,
            operation: Operation::from((string) $row['operation']),
            price: self::price($row),
            typeCode: (string) $row['type_code'],
            typeName: self::name($row, 'type', $locale),
            cityCode: (string) $row['city_code'],
            cityName: self::name($row, 'city', $locale),
            districtName: $district,
            area: self::nullableInt($row['living_area'] ?? null) ?? self::nullableInt($row['land_area'] ?? null),
            rooms: self::nullableInt($row['rooms'] ?? null),
            bedrooms: self::nullableInt($row['bedrooms'] ?? null),
            bathrooms: self::nullableInt($row['bathrooms'] ?? null),
            newBuild: (bool) $row['new_build'],
            photoId: isset($row['photo_id']) ? (string) $row['photo_id'] : null,
            photoCaption: isset($row['photo_caption']) ? (string) $row['photo_caption'] : null,
            agencyName: isset($row['agency_name']) ? (string) $row['agency_name'] : null,
            publishedAt: new \DateTimeImmutable((string) $row['published_at']),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function price(array $row): Price
    {
        return Price::fromParts(
            PriceMode::from((string) $row['price_mode']),
            self::nullableInt($row['price_amount'] ?? null),
            isset($row['price_currency']) ? (string) $row['price_currency'] : null,
            isset($row['rent_period']) ? RentPeriod::from((string) $row['rent_period']) : null,
        );
    }

    public static function nullableInt(mixed $value): ?int
    {
        return null === $value || '' === $value ? null : (int) $value;
    }
}
