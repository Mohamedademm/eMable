<?php

declare(strict_types=1);

namespace App\Tests\Functional\Map;

/**
 * Anti-aspiration de la carte (L4-n) : 30 requetes par minute et par IP ; 429 + Retry-After ; un en-tete d'IP forge ne remet pas le compteur a zero.
 */
final class MapThrottleTest extends MapWebTestCase
{
    public function testMapDataIsRateLimited(): void
    {
        $this->fixtures->listing(['lat' => '36.80', 'lng' => '10.18']);

        for ($i = 0; $i < 30; ++$i) {
            $this->get('/fr/listings/map.json', ['bbox' => self::TUNIS_BBOX], ['HTTP_X_FORWARDED_FOR' => '203.0.113.'.($i + 1)]);
            self::assertResponseIsSuccessful('request '.($i + 1));
        }
        $this->get('/fr/listings/map.json', ['bbox' => self::TUNIS_BBOX], ['HTTP_X_FORWARDED_FOR' => '198.51.100.77']);
        self::assertResponseStatusCodeSame(429);
        $retryAfter = (int) $this->client->getResponse()->headers->get('Retry-After');
        self::assertGreaterThanOrEqual(1, $retryAfter);
        // Fenetre glissante d'une minute : au plus 61 s (arrondi a la seconde entiere suivante).
        self::assertLessThanOrEqual(61, $retryAfter);
        // Un refus ne revele rien : pas de point dans la reponse.
        self::assertStringNotContainsString('EM-2026-', $this->body());

        // Une autre adresse (reelle) a son propre compteur ; le catalogue a le sien.
        $this->get('/fr/listings/map.json', ['bbox' => self::TUNIS_BBOX], ['REMOTE_ADDR' => '10.20.30.40']);
        self::assertResponseIsSuccessful();
        $this->get('/fr/listings');
        self::assertResponseIsSuccessful();
    }

    public function testAnInvalidRectangleStillConsumesTheQuota(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $this->get('/fr/listings/map.json');
            self::assertResponseStatusCodeSame(400);
        }
        $this->get('/fr/listings/map.json');
        self::assertResponseStatusCodeSame(429);
    }
}
