<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\ReferenceData;

use App\Property\Domain\ReferenceId;
use Doctrine\DBAL\Connection;

/**
 * Charge les referentiels de maniere IDEMPOTENTE : identifiants deterministes (ReferenceId) et
 * INSERT ... ON CONFLICT (code) DO UPDATE des seuls noms. Rejouable a volonte (migration, commande, tests) :
 * jamais de doublon, jamais de changement des drapeaux geres a la main (active, ordre).
 */
final class ReferenceDataLoader
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array<string, int> nombre de lignes traitees par table
     */
    public function load(): array
    {
        $count = [];
        $c = $this->connection;

        $country = ReferenceData::COUNTRY;
        $countryId = ReferenceId::for('country', $country['code'])->toRfc4122();
        $c->executeStatement(
            'INSERT INTO country (id, code, name_fr, name_ar, name_en) VALUES (?, ?, ?, ?, ?) '
            .'ON CONFLICT (code) DO UPDATE SET name_fr = EXCLUDED.name_fr, name_ar = EXCLUDED.name_ar, name_en = EXCLUDED.name_en',
            [$countryId, $country['code'], $country['fr'], $country['ar'], $country['en']],
        );
        $count['country'] = 1;

        foreach (ReferenceData::REGIONS as $r) {
            $c->executeStatement(
                'INSERT INTO region (id, country_id, code, name_fr, name_ar, name_en) VALUES (?, ?, ?, ?, ?, ?) '
                .'ON CONFLICT (code) DO UPDATE SET name_fr = EXCLUDED.name_fr, name_ar = EXCLUDED.name_ar, name_en = EXCLUDED.name_en',
                [ReferenceId::for('region', $r['code'])->toRfc4122(), $countryId, $r['code'], $r['fr'], $r['ar'], $r['en']],
            );
        }
        $count['region'] = \count(ReferenceData::REGIONS);

        foreach (ReferenceData::CITIES as $r) {
            $c->executeStatement(
                'INSERT INTO city (id, region_id, code, name_fr, name_ar, name_en) VALUES (?, ?, ?, ?, ?, ?) '
                .'ON CONFLICT (code) DO UPDATE SET name_fr = EXCLUDED.name_fr, name_ar = EXCLUDED.name_ar, name_en = EXCLUDED.name_en',
                [ReferenceId::for('city', $r['code'])->toRfc4122(), ReferenceId::for('region', $r['region'])->toRfc4122(), $r['code'], $r['fr'], $r['ar'], $r['en']],
            );
        }
        $count['city'] = \count(ReferenceData::CITIES);

        foreach (ReferenceData::DISTRICTS as $r) {
            $c->executeStatement(
                'INSERT INTO district (id, city_id, code, name_fr, name_ar, name_en) VALUES (?, ?, ?, ?, ?, ?) '
                .'ON CONFLICT (code) DO UPDATE SET name_fr = EXCLUDED.name_fr, name_ar = EXCLUDED.name_ar, name_en = EXCLUDED.name_en',
                [ReferenceId::for('district', $r['code'])->toRfc4122(), ReferenceId::for('city', $r['city'])->toRfc4122(), $r['code'], $r['fr'], $r['ar'], $r['en']],
            );
        }
        $count['district'] = \count(ReferenceData::DISTRICTS);

        foreach (ReferenceData::PROPERTY_TYPES as $r) {
            $c->executeStatement(
                'INSERT INTO property_type (id, code, name_fr, name_ar, name_en, category, sort_order, active) VALUES (?, ?, ?, ?, ?, ?, ?, true) '
                .'ON CONFLICT (code) DO UPDATE SET name_fr = EXCLUDED.name_fr, name_ar = EXCLUDED.name_ar, name_en = EXCLUDED.name_en',
                [ReferenceId::for('property_type', $r['code'])->toRfc4122(), $r['code'], $r['fr'], $r['ar'], $r['en'], $r['category'], $r['sort']],
            );
        }
        $count['property_type'] = \count(ReferenceData::PROPERTY_TYPES);

        foreach (ReferenceData::AMENITIES as $r) {
            $c->executeStatement(
                'INSERT INTO amenity (id, code, name_fr, name_ar, name_en, sort_order, active) VALUES (?, ?, ?, ?, ?, ?, true) '
                .'ON CONFLICT (code) DO UPDATE SET name_fr = EXCLUDED.name_fr, name_ar = EXCLUDED.name_ar, name_en = EXCLUDED.name_en',
                [ReferenceId::for('amenity', $r['code'])->toRfc4122(), $r['code'], $r['fr'], $r['ar'], $r['en'], $r['sort']],
            );
        }
        $count['amenity'] = \count(ReferenceData::AMENITIES);

        return $count;
    }
}
