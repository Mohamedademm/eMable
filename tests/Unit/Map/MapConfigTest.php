<?php

declare(strict_types=1);

namespace App\Tests\Unit\Map;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Parametres de la carte (config/packages/map.yaml) : plafond de production et absence de fournisseur de tuiles.
 */
final class MapConfigTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function config(): array
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 3).'/config/packages/map.yaml');
        self::assertIsArray($config);

        return $config;
    }

    public function testProductionPointCapIsFiveHundredAndTheTestCapIsSmaller(): void
    {
        $config = self::config();

        self::assertSame(500, $config['parameters']['app.map.max_points'], 'Contract L4-g: 500 points at most in production');
        self::assertSame(5, $config['when@test']['parameters']['app.map.max_points'], 'A small cap in test only, so that truncation is tested end to end');
    }

    public function testNoTileServerIsConfiguredAndTheDefaultViewIsTheCountry(): void
    {
        $config = self::config();

        self::assertSame('', $config['parameters']['app.map.tiles_url'], 'Decision of 2026-12-20: no third-party tiles');
        self::assertArrayNotHasKey('tiles_url', $config['when@test']['parameters'] ?? []);
        self::assertSame('7.5,30.2,11.6,37.6', $config['parameters']['app.map.bounds']);
    }
}
