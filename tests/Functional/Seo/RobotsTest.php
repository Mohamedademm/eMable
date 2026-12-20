<?php

declare(strict_types=1);

namespace App\Tests\Functional\Seo;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * robots.txt et X-Robots-Tag (Lot 4.S, L4-l / L4-m) : les zones privees sont `noindex` PAR EN-TETE serveur (robots.txt n'empeche pas l'indexation).
 */
final class RobotsTest extends SeoWebTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function privateAreas(): iterable
    {
        foreach (['fr', 'ar', 'en'] as $locale) {
            yield $locale.' login' => ['/'.$locale.'/login'];
            yield $locale.' account' => ['/'.$locale.'/account'];
            yield $locale.' my-listings' => ['/'.$locale.'/my-listings'];
            yield $locale.' admin' => ['/'.$locale.'/admin'];
        }
        yield 'register' => ['/fr/register'];
        yield 'reset password' => ['/fr/reset-password'];
        yield 'organizations' => ['/fr/organizations'];
        yield 'account sub-page' => ['/fr/account/security'];
        yield 'admin sub-page' => ['/fr/admin/audit'];
        yield 'map data' => ['/fr/listings/map.json?bbox=10,36,11,37'];
        yield 'suggest' => ['/fr/search/suggest?term=tu'];
        yield 'reference lookup' => ['/fr/listings/ref/EM-2026-000001'];
        yield 'logout' => ['/logout'];
    }

    #[DataProvider('privateAreas')]
    public function testPrivateAreasAreNoindexByHeader(string $path): void
    {
        $this->getPath($path);

        // Redirection vers la connexion, 200, 403 ou 404 : peu importe, le robot doit recevoir `noindex` quelle que soit la reponse.
        self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'), $path.' (status '.$this->client->getResponse()->getStatusCode().')');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function publicPages(): iterable
    {
        yield 'home' => ['/fr'];
        yield 'catalog' => ['/fr/listings?op=buy'];
        yield 'city' => ['/fr/cities/tunis-ville'];
        yield 'sitemap index' => ['/sitemap.xml'];
        yield 'sitemap' => ['/sitemap/fr/pages-1.xml'];
        yield 'robots.txt' => ['/robots.txt'];
    }

    #[DataProvider('publicPages')]
    public function testPublicPagesAreNotMarkedNoindexByHeader(string $path): void
    {
        $this->getPath($path);

        self::assertResponseStatusCodeSame(200, $path);
        self::assertNull($this->client->getResponse()->headers->get('X-Robots-Tag'), $path);
    }

    public function testErrorResponsesAreNoindexAndIdentical(): void
    {
        $draft = $this->fixtures->listing(['status' => 'draft']);
        $gone = $this->fixtures->listing(['status' => 'sold']);

        $this->getPath('/fr/listings/'.$draft->getReference());
        self::assertResponseStatusCodeSame(404);
        $draftHeader = $this->client->getResponse()->headers->get('X-Robots-Tag');
        $this->getPath('/fr/listings/EM-2026-999999');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('noindex', $draftHeader);
        self::assertSame($draftHeader, $this->client->getResponse()->headers->get('X-Robots-Tag'), 'unknown and non-public references are indistinguishable');

        $this->getPath('/fr/listings/'.$gone->getReference());
        self::assertResponseStatusCodeSame(410);
        self::assertSame('noindex', $this->client->getResponse()->headers->get('X-Robots-Tag'));
    }

    public function testRobotsTxtListsTheSitemapAbsolutelyAndTheDisallowedAreas(): void
    {
        $this->getPath('/robots.txt');

        self::assertResponseStatusCodeSame(200);
        $response = $this->client->getResponse();
        self::assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));
        $lines = preg_split('/\R/', trim($this->body())) ?: [];

        self::assertContains('User-agent: *', $lines);
        self::assertContains('Sitemap: '.self::ORIGIN.'/sitemap.xml', $lines);
        self::assertSame(1, \count(array_filter($lines, static fn (string $l): bool => str_starts_with($l, 'Sitemap:'))));
        foreach (['fr', 'ar', 'en'] as $locale) {
            foreach (['admin', 'account', 'my-listings', 'login'] as $area) {
                self::assertContains('Disallow: /'.$locale.'/'.$area, $lines);
            }
            self::assertContains('Disallow: /'.$locale.'/listings/map.json', $lines);
        }
        self::assertContains('Disallow: /*?q=', $lines);
        self::assertContains('Disallow: /*&sort=', $lines);

        // Ne bloque ni les ressources de rendu, ni les pages publiques : seulement ce qui est liste ci-dessus.
        foreach ($lines as $line) {
            if (!str_starts_with($line, 'Disallow:')) {
                continue;
            }
            $rule = trim(substr($line, \strlen('Disallow:')));
            self::assertNotSame('/', $rule, 'never disallow everything');
            foreach (['/assets', '/media', '/fr/listings/EM', '/fr/cities', '/fr/agencies', '/sitemap'] as $needed) {
                self::assertFalse(str_starts_with($needed, $rule) && '' !== $rule, $line.' would block '.$needed);
            }
        }
        self::assertSame([], $response->headers->getCookies());
    }
}
