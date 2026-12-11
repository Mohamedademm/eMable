<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class HomePageTest extends WebTestCase
{
    public function testRootRedirectsToDefaultLocale(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');

        self::assertResponseRedirects('/fr');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function localeProvider(): iterable
    {
        yield 'francais' => ['fr', 'ltr'];
        yield 'arabe (RTL reel)' => ['ar', 'rtl'];
        yield 'anglais' => ['en', 'ltr'];
    }

    #[DataProvider('localeProvider')]
    public function testHomeRendersLangDirAndTranslatedContent(string $locale, string $dir): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/'.$locale);

        self::assertResponseIsSuccessful();
        $html = $crawler->filter('html');
        self::assertSame($locale, $html->attr('lang'));
        self::assertSame($dir, $html->attr('dir'));
        // Texte traduit present (aucune cle brute du type "hero.title" affichee).
        self::assertSelectorExists('h1');
        self::assertDoesNotMatchRegularExpression('/\b(hero|nav|meta)\.[a-z_]+\b/', $crawler->filter('h1')->text());
        // Lien d'evitement et selecteur de langue vers les 3 langues.
        self::assertSelectorExists('a.skip-link[href="#contenu"]');
        self::assertCount(3, $crawler->filter('.lang-switch a[hreflang]'));
    }

    public function testUnknownLocaleIs404(): void
    {
        $client = static::createClient();
        $client->request('GET', '/de');

        self::assertResponseStatusCodeSame(404);
    }

    public function testLanguageSwitcherDropsReservedAndNestedQueryParameters(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/fr?transaction=rent&_fragment=x&x[a]=1');

        $href = (string) $crawler->filter('.lang-switch a[hreflang="ar"]')->attr('href');
        self::assertStringStartsWith('/ar', $href);
        self::assertStringContainsString('transaction=rent', $href);
        self::assertStringNotContainsString('#', $href);
        self::assertStringNotContainsString('x%5Ba%5D', $href);
    }

    public function testSecurityHeadersAndNoncedInlineScripts(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/fr');
        $headers = $client->getResponse()->headers;

        $csp = (string) $headers->get('Content-Security-Policy');
        self::assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9+\\/=]+)'/", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertSame('DENY', $headers->get('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $headers->get('Referrer-Policy'));

        if (1 !== preg_match("/'nonce-([^']+)'/", $csp, $m)) {
            self::fail('Aucun nonce dans la CSP.');
        }
        $nonce = $m[1];
        $inlineScripts = $crawler->filter('script:not([src])');
        self::assertGreaterThan(0, $inlineScripts->count());
        foreach ($inlineScripts->each(static fn (Crawler $script): ?string => $script->attr('nonce')) as $scriptNonce) {
            self::assertSame($nonce, $scriptNonce, 'Chaque script inline doit porter le nonce CSP.');
        }
        // Aucun style inline (style-src 'self').
        self::assertCount(0, $crawler->filter('[style]'));
        // Aucun module data: (un import CSS depuis le JS en genere un, bloque par la CSP => Stimulus ne demarre pas).
        self::assertStringNotContainsString('data:application/javascript', (string) $client->getResponse()->getContent());
        self::assertSelectorExists('link[rel="stylesheet"][href*="/assets/styles/app"]');
    }

    public function testCspNonceIsFreshOnEveryRequest(): void
    {
        $client = static::createClient();
        $client->request('GET', '/fr');
        $first = (string) $client->getResponse()->headers->get('Content-Security-Policy');
        $client->request('GET', '/fr');
        $second = (string) $client->getResponse()->headers->get('Content-Security-Policy');

        self::assertStringContainsString("'nonce-", $first);
        self::assertNotSame($first, $second);
    }

    public function testLanguageSwitcherKeepsOnlyWhitelistedQueryAndRouteParamsWin(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/fr?transaction=rent&utm=x&_locale=en');

        $href = (string) $crawler->filter('.lang-switch a[hreflang="ar"]')->attr('href');
        self::assertSame('/ar?transaction=rent', $href);
    }

    public function testStyleguideIsNotIndexed(): void
    {
        $client = static::createClient();
        $client->request('GET', '/fr/styleguide');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('meta[name="robots"][content="noindex"]');
        self::assertSelectorNotExists('[style]');
    }
}
