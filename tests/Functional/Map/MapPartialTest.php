<?php

declare(strict_types=1);

namespace App\Tests\Functional\Map;

use App\Search\Domain\SearchCriteriaParser;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * Gabarit de la carte (templates/public/_map) : CSP stricte (L4-r), configuration serveur, repli sans JavaScript. Analyse DOM, pas de regex sur le HTML.
 */
final class MapPartialTest extends KernelTestCase
{
    /**
     * @param array<string, mixed> $query
     */
    private function render(array $query = [], string $locale = 'fr'): string
    {
        self::bootKernel();
        $twig = static::getContainer()->get(Environment::class);

        return $twig->render('public/_map/_map.html.twig', ['criteria' => (new SearchCriteriaParser())->parse($query), 'locale' => $locale]);
    }

    /**
     * @return array<string, mixed>
     */
    private function config(Crawler $dom): array
    {
        $value = $dom->filter('section[data-controller="public-map"]')->attr('data-public-map-config-value');
        self::assertNotNull($value);
        $decoded = json_decode($value, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testMarkupHasNoInlineStyleScriptHandlerOrJavascriptUrl(): void
    {
        $html = $this->render(['q' => '"><script>alert(1)</script><img src=x onerror=alert(1)>', 'type' => 'villa']);
        $dom = new Crawler($html);

        self::assertCount(0, $dom->filter('script'), 'No script element');
        self::assertCount(0, $dom->filter('[style]'), 'No style attribute');
        foreach ($dom->filter('*') as $element) {
            foreach ($element->attributes ?? [] as $attribute) {
                self::assertStringStartsNotWith('on', strtolower($attribute->nodeName), 'No on* handler: '.$attribute->nodeName);
                self::assertStringNotContainsStringIgnoringCase('javascript:', (string) $attribute->nodeValue, $attribute->nodeName);
            }
        }
        // La saisie hostile reste une donnee echappee dans l'attribut JSON, jamais du balisage.
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertSame('"><script>alert(1)</script><img src=x onerror=alert(1)>', $this->config($dom)['filters']['q']);
    }

    public function testTemplateSourceHasNoInlineStyleScriptOrHandler(): void
    {
        $directory = \dirname(__DIR__, 3).'/templates/public/_map';
        $files = glob($directory.'/*.twig') ?: [];
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            // Sans les commentaires Twig (qui peuvent citer ces interdits).
            $source = (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents($file));
            self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $source, basename($file));
            self::assertDoesNotMatchRegularExpression('/<script/i', $source, basename($file));
            self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $source, basename($file));
            self::assertDoesNotMatchRegularExpression('/javascript:/i', $source, basename($file));
            self::assertDoesNotMatchRegularExpression('/\|\s*raw\b/', $source, basename($file));
        }
    }

    public function testConfigurationComesFromTheServerAndCarriesOnlyFilters(): void
    {
        $dom = new Crawler($this->render([
            'op' => 'buy', 'type' => 'villa', 'amenity' => ['pool', 'garden'], 'q' => 'jardin',
            'sort' => 'price_asc', 'page' => '3', 'per_page' => '48', 'view' => 'map', 'ref' => 'EM-2026-000001', 'bbox' => '10.05,36.70,10.30,36.90',
        ], 'ar'));
        $config = $this->config($dom);

        self::assertSame('/ar/listings/map.json', $config['url']);
        self::assertSame('/ar/listings', $config['listUrl']);
        // Filtres du catalogue SANS tri, page, vue, reference ni rectangle (le rectangle est celui de la carte).
        self::assertSame(['amenity' => ['garden', 'pool'], 'op' => 'buy', 'q' => 'jardin', 'type' => 'villa'], $config['filters']);
        self::assertSame([10.05, 36.7, 10.3, 36.9], $config['bounds']);
        self::assertSame([7.5, 30.2, 11.6, 37.6], $config['defaultBounds']);
        self::assertSame('', $config['tilesUrl'], 'No tile provider: neutral local background (decision of 2026-12-20)');
        self::assertSame(500, $config['maxPoints']);
        self::assertSame(800, $config['radius']);
    }

    public function testWithoutBboxTheMapStartsOnTheConfiguredCountryAndFiltersAreAnObject(): void
    {
        $html = $this->render();
        $config = $this->config(new Crawler($html));

        self::assertSame($config['defaultBounds'], $config['bounds']);
        // Aucun filtre : un OBJET JSON vide ({}), jamais une liste vide ([]) : le JavaScript lit des paires nom/valeur.
        self::assertStringContainsString('&quot;filters&quot;:{}', $html);
    }

    public function testFallbackWithoutJavascriptAndAccessibleStructure(): void
    {
        $dom = new Crawler($this->render(['op' => 'rent']));

        self::assertCount(1, $dom->filter('noscript'), 'The no-JavaScript message exists');
        self::assertCount(1, $dom->filter('section.listing-map h2#listing-map-title'));
        self::assertSame('listing-map-title', $dom->filter('section.listing-map')->attr('aria-labelledby'));
        $canvas = $dom->filter('[data-public-map-target="canvas"]');
        self::assertCount(1, $canvas);
        self::assertSame('ltr', $canvas->attr('dir'), 'Cartographic convention: map in ltr even in an RTL page');
        self::assertNotNull($canvas->getNode(0)?->attributes?->getNamedItem('hidden'), 'The canvas is hidden until JavaScript shows it');
        self::assertSame('region', $canvas->attr('role'));
        self::assertNotSame('', trim((string) $canvas->attr('aria-label')));
        $status = $dom->filter('[data-public-map-target="status"]');
        self::assertSame('status', $status->attr('role'));
        self::assertSame('polite', $status->attr('aria-live'));
        // La liste est la reference : un lien (sans JavaScript) mene a la liste filtree.
        self::assertSame('/fr/listings?op=rent', $dom->filter('a[data-public-map-target="listLink"]')->attr('href'));
    }

    public function testStylesheetsAreLocalAndLeafletImagesAreServedFromAssets(): void
    {
        $dom = new Crawler($this->render());
        $hrefs = $dom->filter('link[rel="stylesheet"]')->each(static fn (Crawler $link): string => (string) $link->attr('href'));

        self::assertCount(3, $hrefs);
        foreach ($hrefs as $href) {
            self::assertMatchesRegularExpression('~^/assets/[A-Za-z0-9/_.@-]+\.css$~', $href, 'A local, versioned asset: '.$href);
        }
        self::assertStringContainsString('leaflet.min', $hrefs[0]);
        self::assertStringContainsString('MarkerCluster.Default.min', $hrefs[1]);
        self::assertStringContainsString('emable-map', $hrefs[2]);
    }
}
