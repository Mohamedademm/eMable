<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

/**
 * Anti-aspiration raisonnable (L4-n) : sliding window par IP ; 429 + Retry-After + page lisible ; audit en agregat.
 */
final class SearchThrottleTest extends SearchWebTestCase
{
    public function testSearchAndReferenceLookupAreRateLimited(): void
    {
        $this->fixtures->listing(['title' => 'Annonce de test']);

        // Catalogue : 60 par minute.
        for ($i = 0; $i < 60; ++$i) {
            $this->get('/fr/listings');
            self::assertResponseIsSuccessful('request '.($i + 1));
        }
        $this->get('/fr/listings');
        self::assertResponseStatusCodeSame(429);
        $retryAfter = (int) $this->client->getResponse()->headers->get('Retry-After');
        self::assertGreaterThanOrEqual(1, $retryAfter);
        self::assertLessThanOrEqual(60, $retryAfter);
        // La page lisible (error429) est celle du Lot 3.D ; le noyau de test est en debug (page d'exception de Symfony) : son contenu n'est pas verifie ici.
    }

    public function testTextSearchHasItsOwnStricterLimit(): void
    {
        $this->fixtures->listing(['title' => 'Annonce de test']);

        for ($i = 0; $i < 20; ++$i) {
            $this->get('/fr/listings', ['q' => 'annonce']);
            self::assertResponseIsSuccessful('request '.($i + 1));
        }
        $this->get('/fr/listings', ['q' => 'annonce']);
        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThanOrEqual(1, (int) $this->client->getResponse()->headers->get('Retry-After'));
        // Le catalogue sans texte reste servi (son quota est a part).
        $this->get('/fr/listings');
        self::assertResponseIsSuccessful();
    }

    public function testSuggestionsAreRateLimitedAndAForgedForwardedHeaderDoesNotResetTheCounter(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $this->get('/fr/search/suggest', ['term' => 'tu'], ['HTTP_X_FORWARDED_FOR' => '203.0.113.'.($i + 1)]);
            self::assertResponseIsSuccessful('request '.($i + 1));
        }
        $this->get('/fr/search/suggest', ['term' => 'tu'], ['HTTP_X_FORWARDED_FOR' => '198.51.100.77']);
        self::assertResponseStatusCodeSame(429);

        // Une autre adresse (reelle) a son propre compteur.
        $this->get('/fr/search/suggest', ['term' => 'tu'], ['REMOTE_ADDR' => '10.20.30.40']);
        self::assertResponseIsSuccessful();
    }

    public function testBlockedRequestsAreAuditedOncePerWindowNotOnePerRequest(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->get('/fr/listings/ref/EM-2026-000001');
        }
        for ($i = 0; $i < 5; ++$i) {
            $this->get('/fr/listings/ref/EM-2026-000001');
            self::assertResponseStatusCodeSame(429);
        }

        self::assertSame(1, $this->auditCount('search.throttled'));
        $context = (string) $this->connection->fetchOne("SELECT context FROM audit_log WHERE action = 'search.throttled'");
        self::assertStringContainsString('reference', $context);
        self::assertStringNotContainsString('127.0.0.1', $context, 'The address is not written in the context');
    }
}
