<?php

declare(strict_types=1);

namespace App\Tests\Functional\Map;

use App\Tests\Functional\Search\SearchWebTestCase;

/**
 * Base des tests de la carte publique (Lot 4.C) : memes donnees de test que la recherche, et lecture du CORPS JSON (pas seulement du code HTTP).
 */
abstract class MapWebTestCase extends SearchWebTestCase
{
    /** Rectangle qui contient le centre de Tunis (arrondi 0,01 degre) : de 36,70 a 36,90 de latitude, de 10,05 a 10,30 de longitude. */
    protected const TUNIS_BBOX = '10.05,36.70,10.30,36.90';

    /**
     * @param array<string, string|list<string>> $query
     * @param array<string, string>              $server
     *
     * @return array<string, mixed>
     */
    protected function mapJson(array $query = [], array $server = [], string $locale = 'fr'): array
    {
        $this->get('/'.$locale.'/listings/map.json', $query + ['bbox' => self::TUNIS_BBOX], $server);
        $decoded = json_decode($this->body(), true);
        self::assertIsArray($decoded, 'The body is a JSON document: '.substr($this->body(), 0, 200));

        return $decoded;
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return list<string> references, dans l'ordre
     */
    protected function references(array $json): array
    {
        self::assertIsArray($json['items'] ?? null);

        return array_values(array_map(static fn (array $item): string => $item['ref'], $json['items']));
    }
}
