<?php

declare(strict_types=1);

namespace App\Search\Infrastructure;

use App\Property\Domain\Operation;
use App\Search\Domain\SearchCriteria;
use App\Search\Domain\SortOrder;
use App\Shared\Domain\Money\Money;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;

/**
 * Traduit des SearchCriteria en WHERE / ORDER BY. Regle d'or : AUCUNE valeur externe n'entre dans le texte SQL. Les morceaux de SQL ci-dessous
 * sont des CONSTANTES du code ; chaque valeur (code, nombre, texte de recherche) est un parametre LIE. Les alias sont ceux de
 * PublicListingColumns (l = listing, p = property, t = property_type, c = city, d = district).
 *
 * Disponible = PublicListingPredicate::AVAILABLE (publiee ET non expiree), toujours en tete du WHERE.
 *
 * Texte : websearch_to_tsquery (syntaxe "web" tolerante : jamais d'erreur de syntaxe sur une saisie brute, contrairement a to_tsquery)
 * sur la saisie NORMALISEE par emable_search_normalize (accents, arabe) : la meme fonction SQL normalise l'index (trigger) et la requete.
 *
 * Vie privee : le rectangle (bbox) est teste sur les coordonnees ARRONDIES a 0,01 degre (comme celles que l'on publie), jamais sur les
 * coordonnees exactes : deplacer un rectangle ne permet donc pas de retrouver la position precise d'un bien.
 */
final class CriteriaSql
{
    public const TEXT_QUERY = "websearch_to_tsquery('simple', emable_search_normalize(:q))";
    public const TEXT_MATCH = 'l.search_vector @@ '.self::TEXT_QUERY;
    public const RANK = 'ts_rank_cd(l.search_vector, '.self::TEXT_QUERY.')';
    public const AREA = 'COALESCE(p.living_area, p.land_area)';

    private const TIE_BREAK = 'l.published_at DESC, l.id DESC';

    private function __construct()
    {
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, ParameterType|ArrayParameterType>} where, parametres lies, types
     */
    public static function where(SearchCriteria $criteria, \DateTimeImmutable $now): array
    {
        $parts = [PublicListingPredicate::AVAILABLE];
        $params = ['now' => $now->format('Y-m-d H:i:s')];
        $types = [];

        if (null !== $criteria->operation) {
            $parts[] = 'l.operation = :op';
            $params['op'] = Operation::Sale === $criteria->operation ? 'sale' : 'rent';
        }
        if (null !== $criteria->type) {
            $parts[] = 't.code = :type';
            $params['type'] = $criteria->type;
        }
        if (null !== $criteria->city) {
            $parts[] = 'c.code = :city';
            $params['city'] = $criteria->city;
        }
        if (null !== $criteria->district) {
            $parts[] = 'd.code = :district';
            $params['district'] = $criteria->district;
        }
        if (null !== $criteria->region) {
            $parts[] = 'c.region_id IN (SELECT r.id FROM region r WHERE r.code = :region)';
            $params['region'] = $criteria->region;
        }
        if (null !== $criteria->priceMin || null !== $criteria->priceMax) {
            // Un filtre de prix ne porte que sur les annonces a prix fixe dans la devise de reference.
            $parts[] = 'l.price_currency = :currency';
            $params['currency'] = SearchCriteria::CURRENCY;
            $factor = 10 ** Money::FRACTION_DIGITS[SearchCriteria::CURRENCY];
            if (null !== $criteria->priceMin) {
                $parts[] = 'l.price_amount >= :price_min';
                $params['price_min'] = $criteria->priceMin * $factor;
                $types['price_min'] = ParameterType::INTEGER;
            }
            if (null !== $criteria->priceMax) {
                $parts[] = 'l.price_amount <= :price_max';
                $params['price_max'] = $criteria->priceMax * $factor;
                $types['price_max'] = ParameterType::INTEGER;
            }
        }
        if (null !== $criteria->areaMin) {
            $parts[] = self::AREA.' >= :area_min';
            $params['area_min'] = $criteria->areaMin;
            $types['area_min'] = ParameterType::INTEGER;
        }
        if (null !== $criteria->areaMax) {
            $parts[] = self::AREA.' <= :area_max';
            $params['area_max'] = $criteria->areaMax;
            $types['area_max'] = ParameterType::INTEGER;
        }
        if (null !== $criteria->rooms) {
            $parts[] = 'p.rooms >= :rooms';
            $params['rooms'] = $criteria->rooms;
            $types['rooms'] = ParameterType::INTEGER;
        }
        if (null !== $criteria->bedrooms) {
            $parts[] = 'p.bedrooms >= :bedrooms';
            $params['bedrooms'] = $criteria->bedrooms;
            $types['bedrooms'] = ParameterType::INTEGER;
        }
        if (null !== $criteria->bathrooms) {
            $parts[] = 'p.bathrooms >= :bathrooms';
            $params['bathrooms'] = $criteria->bathrooms;
            $types['bathrooms'] = ParameterType::INTEGER;
        }
        if ([] !== $criteria->amenities) {
            // ET : le bien doit porter TOUS les equipements demandes (un code inconnu ne correspond a rien).
            $parts[] = '(SELECT COUNT(DISTINCT a.id) FROM property_amenity pa JOIN amenity a ON a.id = pa.amenity_id WHERE pa.property_id = p.id AND a.code IN (:amenities)) = :amenity_count';
            $params['amenities'] = $criteria->amenities;
            $types['amenities'] = ArrayParameterType::STRING;
            $params['amenity_count'] = \count($criteria->amenities);
            $types['amenity_count'] = ParameterType::INTEGER;
        }
        if ($criteria->newBuild) {
            $parts[] = 'p.new_build = true';
        }
        if (null !== $criteria->sinceDays) {
            $parts[] = 'l.published_at >= :since';
            $params['since'] = $now->modify('-'.$criteria->sinceDays.' days')->format('Y-m-d H:i:s');
        }
        if (null !== $criteria->query) {
            $parts[] = self::TEXT_MATCH;
            $params['q'] = $criteria->query;
        }
        if (null !== $criteria->bbox) {
            $parts[] = 'p.latitude IS NOT NULL AND p.longitude IS NOT NULL AND round(p.latitude, 2) BETWEEN :bbox_south AND :bbox_north AND round(p.longitude, 2) BETWEEN :bbox_west AND :bbox_east';
            $params['bbox_south'] = self::degrees($criteria->bbox->south);
            $params['bbox_north'] = self::degrees($criteria->bbox->north);
            $params['bbox_west'] = self::degrees($criteria->bbox->west);
            $params['bbox_east'] = self::degrees($criteria->bbox->east);
        }

        return [implode(' AND ', $parts), $params, $types];
    }

    /** ORDER BY total : le tri choisi, puis la date de publication, puis l'identifiant (jamais de doublon ni de saut entre deux pages). */
    public static function orderBy(SortOrder $sort, bool $hasQuery): string
    {
        return match ($sort) {
            SortOrder::Relevance => $hasQuery ? self::RANK.' DESC, '.self::TIE_BREAK : self::TIE_BREAK,
            SortOrder::Newest => self::TIE_BREAK,
            SortOrder::PriceAsc => 'l.price_amount ASC NULLS LAST, '.self::TIE_BREAK,
            SortOrder::PriceDesc => 'l.price_amount DESC NULLS LAST, '.self::TIE_BREAK,
            SortOrder::AreaDesc => self::AREA.' DESC NULLS LAST, '.self::TIE_BREAK,
        };
    }

    private static function degrees(float $value): string
    {
        return number_format($value, 6, '.', '');
    }
}
