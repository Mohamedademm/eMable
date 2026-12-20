<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Property\Domain\Operation;

/**
 * Le catalogue public lu dans son CONTENU : annonces disponibles seulement, jamais de contact ni d'adresse, texte echappe,
 * aucun cookie, aucune ressource en ligne, parametres hostiles sans trace technique.
 */
final class CatalogPageTest extends SearchWebTestCase
{
    public function testItListsAvailableListingsAndNothingElse(): void
    {
        $this->fixtures->listing(['title' => 'Villa disponible Marsa', 'city' => 'la-marsa', 'type' => 'villa', 'photos' => 1]);
        $this->fixtures->listing(['title' => 'Brouillon prive', 'status' => 'draft']);
        $this->fixtures->listing(['title' => 'Annonce suspendue', 'status' => 'suspended']);
        $this->fixtures->listing(['title' => 'Annonce expiree non traitee', 'status' => 'published', 'expiresInDays' => -2, 'publishedDaysAgo' => 8]);
        $this->fixtures->listing(['title' => 'Annonce reservee', 'status' => 'reserved']);
        $this->fixtures->listing(['title' => 'Annonce vendue', 'status' => 'sold']);

        $this->get('/fr/listings');
        $body = $this->body();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Villa disponible Marsa', $body);
        foreach (['Brouillon prive', 'Annonce suspendue', 'Annonce expiree non traitee', 'Annonce reservee', 'Annonce vendue'] as $hidden) {
            self::assertStringNotContainsString($hidden, $body, $hidden);
        }
        self::assertStringContainsString('La Marsa', $body);
        self::assertSelectorCount(1, 'article[data-card="public-listing"]');
        self::assertSelectorCount(1, 'h1');
        self::assertSelectorExists('[aria-live="polite"]');
        // Lien de fiche : reference + slug translittere (jamais l'identifiant interne).
        self::assertMatchesRegularExpression('#href="/fr/listings/EM-2026-\d{6}-villa-disponible-marsa"#', $body);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}"[^>]*listings|listings\/[0-9a-f]{8}-/', $body);
    }

    public function testContactAndAddressNeverAppearInThePage(): void
    {
        $this->fixtures->listing([
            'title' => 'Annonce avec secrets',
            'contactName' => 'Madame Secrete',
            'contactPhone' => '+21655123987',
            'contactEmail' => 'secret.proprietaire@example.test',
            'addressLine' => '12 rue du Jasmin Cache',
            'lat' => '36.806512',
            'lng' => '10.181533',
            'hideAddress' => false,
        ]);

        foreach (['/fr/listings', '/en/listings?q=secrets', '/ar/listings?view=list'] as $url) {
            $this->get($url);
            $body = $this->body();
            self::assertResponseIsSuccessful();
            foreach (['Madame Secrete', '55123987', 'secret.proprietaire', 'Jasmin Cache', '36.806512', '10.181533', '36.8065', '10.1815'] as $secret) {
                self::assertStringNotContainsString($secret, $body, $secret.' on '.$url);
            }
            self::assertDoesNotMatchRegularExpression('/mailto:|tel:/i', $body);
        }
    }

    public function testStoredXssInTheTitleIsEscaped(): void
    {
        $this->fixtures->listing(['title' => '<script>alert(1)</script><img src=x onerror=alert(2)>"\'']);

        $this->get('/fr/listings');

        self::assertStringNotContainsString('<script>alert(1)', $this->body());
        self::assertStringNotContainsString('<img src=x', $this->body());
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $this->body());
    }

    public function testPublicPagesSetNoCookieAndNoSharedCache(): void
    {
        $this->fixtures->listing();

        $this->get('/fr/listings');
        $response = $this->client->getResponse();

        self::assertSame([], $response->headers->getCookies(), 'No Set-Cookie on an anonymous public page');
        self::assertFalse($response->headers->has('Set-Cookie'));
        $cacheControl = (string) $response->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-cache', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
        self::assertStringNotContainsString('s-maxage', $cacheControl);
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testFilteredPagesAreNoindexAndTheCleanBaseIsIndexable(): void
    {
        $this->fixtures->listing(['city' => 'tunis-ville', 'type' => 'apartment']);

        $this->get('/fr/listings', ['op' => 'buy', 'type' => 'apartment', 'city' => 'tunis-ville']);
        self::assertSelectorNotExists('meta[name="robots"]');

        foreach ([['op' => 'buy', 'price_max' => '900000'], ['op' => 'buy', 'sort' => 'price_asc'], ['q' => 'bel'], ['op' => 'buy', 'view' => 'list'], ['op' => 'buy', 'page' => '2']] as $query) {
            $this->get('/fr/listings', $query);
            self::assertSelectorExists('meta[name="robots"][content="noindex,follow"]', json_encode($query) ?: '');
        }
    }

    public function testFiltersAreReflectedInTheFormAndOnlyKnownValuesAreEchoed(): void
    {
        $this->fixtures->listing(['type' => 'villa', 'city' => 'sfax-ville']);

        $this->get('/fr/listings', ['op' => 'rent', 'type' => 'villa', 'price_min' => '100', 'q' => '"><svg onload=alert(1)>', 'unknown' => '<b>x</b>']);
        $body = $this->body();

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('<svg onload', $body);
        self::assertStringNotContainsString('<b>x</b>', $body);
        self::assertSelectorExists('input[name="price_min"][value="100"]');
        self::assertSelectorExists('input[name="op"][value="rent"][checked]');
        self::assertSelectorExists('select[name="type"] option[value="villa"][selected]');
    }

    public function testPageBeyondTheCapIs404AndTheLastPageWorks(): void
    {
        $this->fixtures->listing();

        $this->get('/fr/listings', ['page' => '41']);
        self::assertResponseStatusCodeSame(404);

        $this->get('/fr/listings', ['page' => '40']);
        self::assertResponseIsSuccessful();

        $this->get('/fr/listings', ['page' => '99999999999999']);
        self::assertResponseIsSuccessful(); // numero illisible (plus de 6 chiffres) : page 1
        $this->get('/fr/listings', ['page' => '-4']);
        self::assertResponseIsSuccessful();
        $this->get('/fr/listings', ['page' => 'abc']);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileQueries(): iterable
    {
        yield 'wildcards' => ['%_\\'];
        yield 'quotes' => ["'\"`"];
        yield 'sql' => ["'); DROP TABLE listing;--"];
        yield 'tsquery operators' => ['& | ! ( ) :* <->'];
        yield 'unbalanced' => ['"((("'];
        yield 'long' => [str_repeat('é', 5000)];
        yield 'control' => ["\x01\x02\x1f"];
        yield 'arabic' => ['شَقَّة'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileQueries')]
    public function testHostileTextNeverGivesAServerErrorOrASqlTrace(string $text): void
    {
        $this->fixtures->listing();

        $this->get('/fr/listings', ['q' => $text]);
        $body = $this->body();

        self::assertResponseIsSuccessful();
        foreach (['SQLSTATE', 'syntax error', 'Doctrine', 'PDOException', 'tsquery', 'Stack trace', 'DBAL'] as $trace) {
            self::assertStringNotContainsString($trace, $body, $trace);
        }
    }

    public function testNoInlineScriptStyleOrHandlerInThePublicTemplates(): void
    {
        $violations = [];
        $root = \dirname(__DIR__, 3).'/templates/public';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $count = 0;
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || 'twig' !== $file->getExtension()) {
                continue;
            }
            ++$count;
            $source = (string) file_get_contents($file->getPathname());
            $withoutComments = (string) preg_replace('/\{#.*?#\}/s', '', $source);
            foreach (['/\sstyle\s*=/i' => 'style=', '/<style\b/i' => '<style', '/\son[a-z]+\s*=/i' => 'on*=', '/javascript:/i' => 'javascript:'] as $pattern => $label) {
                if (1 === preg_match($pattern, $withoutComments)) {
                    $violations[] = $file->getFilename().' '.$label;
                }
            }
            // Un <script> n'est accepte qu'avec un nonce.
            if (1 === preg_match('/<script\b(?![^>]*nonce=)/i', $withoutComments)) {
                $violations[] = $file->getFilename().' <script sans nonce';
            }
        }

        self::assertGreaterThan(0, $count);
        self::assertSame([], $violations);
    }

    public function testSuggestionsAreBoundedJsonWithoutInternalIds(): void
    {
        foreach (['tunis-ville', 'ariana-ville', 'sfax-ville'] as $city) {
            $this->fixtures->listing(['city' => $city]);
        }

        $this->get('/fr/search/suggest', ['term' => 'tun']);
        $data = json_decode($this->body(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(['items'], array_keys($data));
        self::assertLessThanOrEqual(8, \count($data['items']));
        self::assertSame('tunis-ville', $data['items'][0]['code'] ?? null);
        self::assertSame(['kind', 'code', 'label', 'context', 'city'], array_keys($data['items'][0]));
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-/', $this->body());

        $this->get('/fr/search/suggest', ['term' => ['a']]);
        self::assertSame(['items' => []], json_decode($this->body(), true));
        $this->get('/fr/search/suggest', ['term' => '%']);
        self::assertSame(['items' => []], json_decode($this->body(), true));
    }

    public function testTheMapViewEmbedsTheMapWithLocalStylesheetsAndTheListStaysTheReference(): void
    {
        $this->fixtures->listing(['title' => 'Villa visible sur la carte', 'city' => 'la-marsa', 'type' => 'villa']);

        $this->get('/fr/listings', ['view' => 'map']);
        $body = $this->body();

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, 'section[data-controller="public-map"]');
        self::assertSelectorCount(1, 'link[rel="stylesheet"][href^="/assets/vendor/leaflet/dist/leaflet.min-"]');
        self::assertSelectorCount(1, 'link[rel="stylesheet"][href^="/assets/vendor/leaflet.markercluster/dist/MarkerCluster.Default.min-"]');
        // La liste accessible reste presente sous la carte.
        self::assertSelectorCount(1, 'article[data-card="public-listing"]');
        self::assertStringContainsString('Villa visible sur la carte', $body);
        self::assertStringNotContainsString('data:application/javascript', $body);
        self::assertSelectorCount(0, '[style]');
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function pagesWithoutMap(): iterable
    {
        yield 'catalogue en grille' => ['/fr/listings', []];
        yield 'catalogue en liste' => ['/fr/listings', ['view' => 'list']];
        yield 'accueil' => ['/fr', []];
    }

    /**
     * @param array<string, string> $query
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pagesWithoutMap')]
    public function testLeafletIsNotLoadedOutsideTheMapView(string $url, array $query): void
    {
        $this->get($url, $query);
        $body = $this->body();

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(0, 'section[data-controller="public-map"]');
        self::assertStringNotContainsString('leaflet.min', $body);
        self::assertStringNotContainsString('MarkerCluster', $body);
        self::assertStringNotContainsString('data:application/javascript', $body);
    }

    public function testAnOperationFilterShowsOnlyThatOperation(): void
    {
        $this->fixtures->listing(['title' => 'A vendre ici', 'operation' => Operation::Sale]);
        $this->fixtures->listing(['title' => 'A louer ici', 'operation' => Operation::Rent, 'price' => 900_000]);

        $this->get('/fr/listings', ['op' => 'rent']);
        self::assertStringContainsString('A louer ici', $this->body());
        self::assertStringNotContainsString('A vendre ici', $this->body());
    }
}
