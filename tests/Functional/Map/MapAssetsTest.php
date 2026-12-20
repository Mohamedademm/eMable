<?php

declare(strict_types=1);

namespace App\Tests\Functional\Map;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Ce que le navigateur TELECHARGE pour la carte (L4-g) : chaque fichier est servi localement (200, bon type), et chaque image que la feuille de
 * style de Leaflet reference existe (aucun 404 silencieux : le chemin par defaut de Leaflet vers marker-icon.png est reconfigure par AssetMapper).
 */
final class MapAssetsTest extends WebTestCase
{
    public function testLeafletStylesheetImagesAreAllServedLocally(): void
    {
        $client = static::createClient();
        $mapper = static::getContainer()->get(AssetMapperInterface::class);

        $css = $mapper->getAsset('vendor/leaflet/dist/leaflet.min.css');
        self::assertNotNull($css);
        self::assertNotNull($css->content, 'The stylesheet is compiled by AssetMapper (url() rewritten to versioned paths)');
        preg_match_all('~url\(\s*["\']?([^"\')]+)["\']?\s*\)~', (string) $css->content, $matches);
        $images = array_values(array_filter(array_unique($matches[1]), static fn (string $url): bool => !str_starts_with($url, '#')));
        self::assertCount(3, $images, 'layers.png, layers-2x.png and marker-icon.png are the only images of the stylesheet');

        foreach ($images as $image) {
            self::assertStringStartsNotWith('http', $image);
            self::assertStringStartsNotWith('//', $image);
            self::assertStringStartsNotWith('data:', $image);
            $path = \dirname($css->publicPath).'/'.$image;
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(200, 'No 404 for '.$path);
            self::assertSame('image/png', $client->getResponse()->headers->get('Content-Type'), $path);
            self::assertInstanceOf(BinaryFileResponse::class, $client->getResponse());
            self::assertGreaterThan(100, filesize($client->getResponse()->getFile()->getPathname()) ?: 0, $path);
        }
    }

    public function testVendoredScriptsAndStylesheetsAreServedFromThisOrigin(): void
    {
        $client = static::createClient();
        $mapper = static::getContainer()->get(AssetMapperInterface::class);

        $expected = [
            'vendor/leaflet/leaflet.index.js' => 'text/javascript',
            'vendor/leaflet.markercluster/leaflet.markercluster.index.js' => 'text/javascript',
            'vendor/leaflet/dist/leaflet.min.css' => 'text/css',
            'vendor/leaflet.markercluster/dist/MarkerCluster.Default.min.css' => 'text/css',
            'styles/vendor/emable-map.css' => 'text/css',
            'controllers/public_map_controller.js' => 'text/javascript',
        ];
        foreach ($expected as $logical => $type) {
            $asset = $mapper->getAsset($logical);
            self::assertNotNull($asset, $logical.' is mapped');
            self::assertStringStartsWith('/assets/', $asset->publicPath);
            $client->request('GET', $asset->publicPath);
            self::assertResponseIsSuccessful($logical);
            self::assertStringStartsWith($type, (string) $client->getResponse()->headers->get('Content-Type'), $logical);
        }
    }

    public function testImportmapListsLeafletOnlyAsLocalAssets(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/fr/login');
        self::assertResponseIsSuccessful();

        $importmap = $crawler->filter('script[type="importmap"]');
        self::assertCount(1, $importmap);
        $decoded = json_decode($importmap->text('', false), true);
        self::assertIsArray($decoded);
        foreach (['leaflet', 'leaflet.markercluster'] as $name) {
            self::assertArrayHasKey($name, $decoded['imports']);
        }
        foreach ($decoded['imports'] as $name => $url) {
            // Pas de module data: (la CSP stricte l'interdit : une entree `type: css` de l'importmap en genererait un sur TOUTES les pages).
            self::assertMatchesRegularExpression('~^/assets/~', (string) $url, $name.' resolves to a local asset: '.substr((string) $url, 0, 80));
            self::assertStringNotContainsString('jsdelivr', (string) $url);
            self::assertStringNotContainsString('unpkg', (string) $url);
        }
    }
}
