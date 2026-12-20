<?php

declare(strict_types=1);

namespace App\Tests\Unit\Map;

use PHPUnit\Framework\TestCase;

/**
 * Aucun domaine externe dans ce que la carte sert (L4-g, L4-h, L4-r) : Leaflet et markercluster sont vendorises (AssetMapper) ; la carte ne
 * charge rien d'un tiers a l'execution (la CSP `img-src 'self' data:` / `connect-src 'self'` reste inchangee, aucune tuile).
 */
final class NoExternalAssetTest extends TestCase
{
    /**
     * URL tolerees, et SEULEMENT celles-ci (chacune est un TEXTE, jamais une ressource chargee) :
     *  - le commentaire d'en-tete que jsDelivr ajoute a chaque fichier qu'il construit (note sur l'usage de SRI) ;
     *  - l'identifiant d'espace de noms SVG (createElementNS) : une chaine d'identification, jamais une requete ;
     *  - le lien d'attribution par defaut de Leaflet (texte d'un controle que la carte desactive : attributionControl: false).
     */
    private const KNOWN_TEXT_ONLY = [
        'https://www.jsdelivr.com/using-sri-with-dynamic-files',
        'http://www.w3.org/2000/svg',
        'https://leafletjs.com',
    ];

    private static function root(): string
    {
        return \dirname(__DIR__, 3);
    }

    /**
     * @return list<string> fichiers servis par la carte : vendor Leaflet/markercluster, copies compilees, JS/CSS/gabarits propres a la carte
     */
    private static function servedFiles(): array
    {
        $root = self::root();
        $files = [];
        $collect = static function (string $directory, callable $accept) use (&$files): void {
            if (!is_dir($directory)) {
                return;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $accept($file->getPathname())) {
                    $files[] = $file->getPathname();
                }
            }
        };
        $isText = static fn (string $path): bool => 1 === preg_match('/\.(js|mjs|css|twig|json|html|svg)$/', $path);

        $collect($root.'/assets/vendor/leaflet', $isText);
        $collect($root.'/assets/vendor/leaflet.markercluster', $isText);
        // Sortie compilee d'AssetMapper (assets:install / asset-map:compile), si elle existe.
        $collect($root.'/public/assets', static fn (string $path): bool => $isText($path) && 1 === preg_match('/leaflet|public_map|emable-map/i', $path));
        $collect($root.'/templates/public/_map', $isText);
        $collect($root.'/assets/styles/vendor', $isText);
        $files[] = $root.'/assets/controllers/public_map_controller.js';

        return $files;
    }

    public function testVendoredLeafletReferencesNoExternalHost(): void
    {
        $files = self::servedFiles();
        self::assertGreaterThanOrEqual(6, \count($files), 'Leaflet, markercluster and the map files are all checked');
        $names = implode(' ', array_map('basename', $files));
        foreach (['leaflet.index.js', 'leaflet.markercluster.index.js', 'leaflet.min.css', 'MarkerCluster.Default.min.css', 'public_map_controller.js', '_map.html.twig'] as $expected) {
            self::assertStringContainsString($expected, $names, $expected.' is part of the scanned files');
        }

        $violations = [];
        foreach ($files as $file) {
            $content = (string) file_get_contents($file);
            // Une URL (http, https ou relative au protocole "//hote") jusqu'au premier caractere qui ne peut pas en faire partie.
            preg_match_all('~(?:https?:)?//[A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,}[^\s"\'<>)\\\\]*|https?://[^\s"\'<>)\\\\]+~', $content, $matches);
            foreach ($matches[0] as $url) {
                if (!\in_array($url, self::KNOWN_TEXT_ONLY, true)) {
                    $violations[] = basename($file).' -> '.$url;
                }
            }
            // Aucune ressource distante ni protocole d'import distant.
            self::assertSame(0, preg_match('~\b(?:import|from)\s*\(?\s*["\']https?:~', $content), basename($file).' imports a remote module');
            self::assertSame(0, preg_match('~@import\s+(?:url\()?["\']?(?:https?:)?//~i', $content), basename($file).' imports a remote stylesheet');
        }

        self::assertSame([], $violations, "External hosts found in the files the map serves:\n".implode("\n", $violations));
    }

    public function testImportmapPointsLeafletAtLocalFilesOnly(): void
    {
        $importmap = (string) file_get_contents(self::root().'/importmap.php');
        self::assertStringContainsString("'leaflet' =>", $importmap);
        self::assertStringContainsString("'leaflet.markercluster' =>", $importmap);
        // Aucune entree de l'importmap ne designe une URL distante (AssetMapper les servirait depuis assets/vendor).
        self::assertSame(0, preg_match('~https?://~', $importmap), 'importmap.php has no remote URL');
        foreach (['leaflet/leaflet.index.js', 'leaflet.markercluster/leaflet.markercluster.index.js', 'leaflet/dist/leaflet.min.css', 'leaflet/dist/images/marker-icon.png', 'leaflet/dist/images/layers.png'] as $vendored) {
            self::assertFileExists(self::root().'/assets/vendor/'.$vendored, $vendored.' is downloaded under assets/vendor');
        }
    }

    public function testTheMapDoesNotWeakenTheContentSecurityPolicyFile(): void
    {
        $subscriber = (string) file_get_contents(self::root().'/src/Shared/Infrastructure/Http/SecurityHeadersSubscriber.php');
        self::assertStringContainsString("\"img-src 'self' data:\"", $subscriber, 'img-src is unchanged: no tile provider domain');
        self::assertStringContainsString("\"connect-src 'self'\"", $subscriber);
        self::assertStringNotContainsString('tile.', $subscriber);
        self::assertStringNotContainsString('openstreetmap', $subscriber);
    }

    public function testNoTileProviderIsConfiguredByDefault(): void
    {
        $config = (string) file_get_contents(self::root().'/config/packages/map.yaml');
        self::assertMatchesRegularExpression("/^\s*app\.map\.tiles_url:\s*''\s*(#.*)?$/m", $config, 'tiles_url is EMPTY by default (decision of 2026-12-20)');
        self::assertStringNotContainsString('openstreetmap', strtolower($config));

        $controller = (string) file_get_contents(self::root().'/assets/controllers/public_map_controller.js');
        self::assertStringContainsString("startsWith('https://')", $controller, 'A tile layer exists only for an explicit configured HTTPS template');
        self::assertStringContainsString('attributionControl: false', $controller);
    }
}
