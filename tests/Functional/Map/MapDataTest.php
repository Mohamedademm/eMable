<?php

declare(strict_types=1);

namespace App\Tests\Functional\Map;

use App\Property\Domain\Operation;

/**
 * Donnees de la carte publique (L4-g, L4-c) : GET /{locale}/listings/map.json. On lit le CORPS JSON.
 */
final class MapDataTest extends MapWebTestCase
{
    public function testHiddenAddressCoordinatesAreNeverMorePreciseThanTheZone(): void
    {
        // Positions EXACTES (6 decimales) volontairement tres precises, adresse masquee ET adresse publique : dans les deux cas une zone de ~1 km.
        $hidden = $this->fixtures->listing(['title' => 'Villa discrete', 'lat' => '36.806512', 'lng' => '10.181534', 'hideAddress' => true, 'addressLine' => '12 rue du Lac Secret', 'contactName' => 'Madame Confidentielle', 'contactPhone' => '+21655123987', 'contactEmail' => 'secret@example.test']);
        $shown = $this->fixtures->listing(['title' => 'Villa visible', 'lat' => '36.791249', 'lng' => '10.165777', 'hideAddress' => false, 'addressLine' => '7 avenue Cachee']);

        $json = $this->mapJson();
        self::assertResponseIsSuccessful();
        self::assertSame('application/json', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertEqualsCanonicalizing([$hidden->getReference(), $shown->getReference()], $this->references($json));

        // Le test compare TOUTES les paires lat/lng du corps JSON a celles de la base : aucune egalite exacte, et chaque valeur est sur la grille de 0,01 degre.
        $exact = $this->connection->fetchAllAssociative('SELECT latitude, longitude FROM property WHERE latitude IS NOT NULL');
        self::assertGreaterThanOrEqual(2, \count($exact));
        $pairs = 0;
        foreach ($json['items'] as $item) {
            self::assertIsFloat($item['lat']);
            self::assertIsFloat($item['lng']);
            self::assertEqualsWithDelta(round($item['lat'], 2), $item['lat'], 1e-9, 'Latitude is on the 0.01 degree grid');
            self::assertEqualsWithDelta(round($item['lng'], 2), $item['lng'], 1e-9, 'Longitude is on the 0.01 degree grid');
            foreach ($exact as $row) {
                self::assertNotEquals((float) $row['latitude'], $item['lat'], 'An exact latitude must never be published');
                self::assertNotEquals((float) $row['longitude'], $item['lng'], 'An exact longitude must never be published');
                ++$pairs;
            }
        }
        self::assertGreaterThanOrEqual(4, $pairs);

        $body = $this->body();
        foreach (['36.8065', '10.1815', '36.7912', '10.1657', 'Lac Secret', 'avenue Cachee', 'Confidentielle', '55123987', 'secret@example.test', 'addressLine', 'contact', 'phone', 'email'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $body, 'The map JSON never carries '.$forbidden);
        }
        // Contrat minimal : rien d'autre que ces cles par annonce (aucun identifiant interne, aucune donnee de contact).
        foreach ($json['items'] as $item) {
            self::assertSame(['lat', 'lng', 'price', 'ref', 'title', 'url'], $this->sorted(array_map(strval(...), array_keys($item))));
            self::assertStringStartsWith('/fr/listings/EM-2026-', $item['url']);
        }
    }

    public function testNonPublishedAndExpiredAreAbsent(): void
    {
        $visible = $this->fixtures->listing(['title' => 'Seule visible', 'lat' => '36.80', 'lng' => '10.18']);
        $expired = $this->fixtures->listing(['title' => 'Publiee mais expiree', 'lat' => '36.80', 'lng' => '10.18', 'publishedDaysAgo' => 120, 'expiresInDays' => -30]);
        $hiddenReferences = [$expired->getReference()];
        foreach (['draft', 'submitted', 'in_moderation', 'needs_correction', 'rejected', 'reserved', 'sold', 'suspended', 'expired', 'archived', 'deleted', 'cancelled'] as $status) {
            $hiddenReferences[] = $this->fixtures->listing(['status' => $status, 'title' => 'Statut '.$status, 'lat' => '36.80', 'lng' => '10.18'])->getReference();
        }
        $hiddenReferences[] = $this->fixtures->listing(['status' => 'rented', 'operation' => Operation::Rent, 'title' => 'Statut rented', 'lat' => '36.80', 'lng' => '10.18'])->getReference();

        $json = $this->mapJson();

        self::assertSame([$visible->getReference()], $this->references($json), 'Only the available listing is on the map, even when the expiry command has not run');
        foreach ($hiddenReferences as $reference) {
            self::assertStringNotContainsString($reference, $this->body());
        }
        self::assertSame(1, $json['count']);
        self::assertFalse($json['truncated']);
    }

    public function testInvalidBboxIsRejectedWith400Json(): void
    {
        $this->fixtures->listing(['lat' => '36.80', 'lng' => '10.18']);
        $cases = [
            'missing' => [],
            'empty' => ['bbox' => ''],
            'not numeric' => ['bbox' => 'a,b,c,d'],
            'NaN' => ['bbox' => 'NaN,NaN,NaN,NaN'],
            'infinite' => ['bbox' => '1e999,1e999,1e999,1e999'],
            'too few values' => ['bbox' => '10,36,11'],
            'too many values' => ['bbox' => '10,36,11,37,12'],
            'inverted longitude' => ['bbox' => '10.30,36.70,10.05,36.90'],
            'inverted latitude' => ['bbox' => '10.05,36.90,10.30,36.70'],
            'empty area' => ['bbox' => '10.2,36.8,10.2,36.8'],
            'latitude out of range' => ['bbox' => '10,89,11,91'],
            'longitude out of range' => ['bbox' => '179,36,181,37'],
            'enormous' => ['bbox' => '-180,-90,180,90'],
            'too wide' => ['bbox' => '0,30,25,35'],
            'array' => ['bbox' => ['10', '36', '11', '37']],
            'injection' => ['bbox' => "10,36,11,37'); DROP TABLE listing;--"],
            'very long' => ['bbox' => str_repeat('1,', 5000)],
        ];
        foreach ($cases as $label => $query) {
            $this->get('/fr/listings/map.json', $query);
            self::assertResponseStatusCodeSame(400, $label);
            self::assertSame('application/json', $this->client->getResponse()->headers->get('Content-Type'), $label);
            self::assertSame(['error' => 'invalid_bbox'], json_decode($this->body(), true), $label);
            self::assertStringNotContainsString('<', $this->body(), $label);
            self::assertStringNotContainsString('SELECT', $this->body(), $label);
        }
    }

    public function testPointCapSetsTruncated(): void
    {
        // En test le plafond est de 5 (config/packages/map.yaml, when@test) : 6 annonces suffisent a le declencher de bout en bout.
        $references = [];
        foreach ([6, 5, 4, 3, 2, 1] as $daysAgo) {
            $references[$daysAgo] = $this->fixtures->listing(['lat' => '36.80', 'lng' => '10.18', 'publishedDaysAgo' => $daysAgo])->getReference();
        }

        $json = $this->mapJson();
        self::assertResponseIsSuccessful();
        self::assertTrue($json['truncated'], 'More matching listings than the cap: truncated is true');
        self::assertSame(5, $json['count']);
        self::assertSame(5, $json['limit']);
        self::assertCount(5, $json['items']);
        // Les 5 plus recemment publiees : meme extrait a chaque appel (ordre total) ; la plus ancienne est omise.
        self::assertSame([$references[1], $references[2], $references[3], $references[4], $references[5]], $this->references($json));
        self::assertStringNotContainsString($references[6], $this->body());
        self::assertSame(800, $json['radius']);
        // Le message est celui de la cle "truncated" (invite a zoomer), traduit cote serveur : distinct du message de comptage.
        $translator = static::getContainer()->get(\Symfony\Contracts\Translation\TranslatorInterface::class);
        self::assertSame($translator->trans('public.map.truncated', ['count' => 5]), $json['message']);
        self::assertNotSame($translator->trans('public.map.count', ['count' => 5]), $json['message']);

        // Exactement le plafond : pas de troncature.
        $this->connection->executeStatement("UPDATE listing SET status = 'archived' WHERE reference = :reference", ['reference' => $references[6]]);
        $exact = $this->mapJson();
        self::assertFalse($exact['truncated']);
        self::assertSame(5, $exact['count']);
    }

    public function testBboxAndCatalogFiltersApplyAndOnlyLocatedListingsAppear(): void
    {
        $inTunis = $this->fixtures->listing(['title' => 'Villa a Tunis', 'lat' => '36.80', 'lng' => '10.18', 'type' => 'villa']);
        $rent = $this->fixtures->listing(['title' => 'Appartement loue', 'operation' => Operation::Rent, 'lat' => '36.81', 'lng' => '10.19']);
        $this->fixtures->listing(['title' => 'Villa a Sfax', 'lat' => '34.74', 'lng' => '10.76', 'city' => 'sfax-ville', 'type' => 'villa']);
        $this->fixtures->listing(['title' => 'Sans position']);

        self::assertEqualsCanonicalizing([$inTunis->getReference(), $rent->getReference()], $this->references($this->mapJson()));
        self::assertSame([$inTunis->getReference()], $this->references($this->mapJson(['type' => 'villa'])));
        self::assertSame([$rent->getReference()], $this->references($this->mapJson(['op' => 'rent'])));
        self::assertSame([], $this->references($this->mapJson(['bbox' => '9.0,35.0,9.5,35.5'])));
        // Sfax n'est pas dans le rectangle de Tunis, mais l'est dans le sien.
        self::assertSame(1, $this->mapJson(['bbox' => '10.5,34.5,11.0,35.0'])['count']);
        // Un filtre inconnu est ignore (jamais une erreur) ; page/tri/vue n'ont pas d'effet sur la carte.
        self::assertCount(2, $this->mapJson(['page' => '99', 'sort' => 'price_asc', 'view' => 'list', 'unknown' => 'x'])['items']);
    }

    public function testResponseIsPrivateNoindexAndCarriesNoCookieNorExternalHost(): void
    {
        $this->fixtures->listing(['lat' => '36.80', 'lng' => '10.18', 'title' => '</script><img src=x onerror=alert(1)>']);

        $json = $this->mapJson();
        $response = $this->client->getResponse();

        $cacheControl = (string) $response->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-cache', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
        self::assertStringNotContainsString('s-maxage', $cacheControl);
        self::assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertCount(0, $response->headers->getCookies(), 'No Set-Cookie on an anonymous public read');
        // Le titre piege reste une simple chaine : les chevrons sont echappes dans le JSON, jamais du HTML.
        self::assertStringNotContainsString('</script>', $this->body());
        self::assertSame('</script><img src=x onerror=alert(1)>', $json['items'][0]['title']);
        // La CSP n'est pas assouplie : aucune source d'images externe.
        $csp = (string) $response->headers->get('Content-Security-Policy');
        self::assertStringContainsString("img-src 'self' data:", $csp);
        self::assertStringNotContainsString('http', $csp);
    }

    public function testPriceMessageAndUrlsAreTranslatedAndLocal(): void
    {
        $this->fixtures->listing(['lat' => '36.80', 'lng' => '10.18', 'title' => 'Bel appartement']);

        $json = $this->mapJson([], [], 'ar');

        self::assertSame('/ar/listings/'.$json['items'][0]['ref'].'-bel-appartement', $json['items'][0]['url']);
        self::assertNotSame('', $json['items'][0]['price']);
        self::assertIsString($json['message']);
        self::assertNotSame('', $json['message']);
    }

    public function testMapQueryCountIsConstant(): void
    {
        $this->fixtures->listing(['lat' => '36.80', 'lng' => '10.18']);
        $one = $this->sqlCountOf(fn () => $this->get('/fr/listings/map.json', ['bbox' => self::TUNIS_BBOX]));
        for ($i = 0; $i < 12; ++$i) {
            $this->fixtures->listing(['lat' => '36.8'.($i % 9), 'lng' => '10.1'.($i % 9), 'photos' => 2]);
        }
        $many = $this->sqlCountOf(fn () => $this->get('/fr/listings/map.json', ['bbox' => self::TUNIS_BBOX, 'q' => 'appartement']));
        $all = $this->sqlCountOf(fn () => $this->get('/fr/listings/map.json', ['bbox' => self::TUNIS_BBOX]));

        self::assertSame($one, $all, 'The number of SQL queries does not depend on the number of points');
        self::assertLessThanOrEqual(2, $one);
        self::assertLessThanOrEqual(2, $many);
    }

    /**
     * @param list<string> $keys
     *
     * @return list<string>
     */
    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }
}
