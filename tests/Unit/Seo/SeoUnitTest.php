<?php

declare(strict_types=1);

namespace App\Tests\Unit\Seo;

use App\Controller\Seo\SeoHost;
use App\Controller\Seo\SeoJsonLd;
use App\Shared\Infrastructure\Http\RobotsTagSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SeoUnitTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidHosts(): iterable
    {
        yield 'empty' => [''];
        yield 'no scheme' => ['www.example.tn'];
        yield 'javascript scheme' => ['javascript://example.tn'];
        yield 'path' => ['https://www.example.tn/fr'];
        yield 'query' => ['https://www.example.tn?x=1'];
        yield 'credentials' => ['https://user:pass@www.example.tn'];
        yield 'space' => ['https://www.example .tn'];
        yield 'crlf' => ["https://www.example.tn\r\nX-Evil: 1"];
        yield 'two hosts' => ['https://a.tn,https://b.tn'];
    }

    #[DataProvider('invalidHosts')]
    public function testAnInvalidCanonicalHostFailsClosed(string $configured): void
    {
        $this->expectException(\LogicException::class);

        new SeoHost($configured);
    }

    public function testCanonicalHostBuildsAbsoluteUrlsAndRefusesNonPaths(): void
    {
        $host = new SeoHost('https://www.example.tn/');

        self::assertSame('https://www.example.tn', $host->origin());
        self::assertSame('https://www.example.tn/fr?op=buy', $host->absolute('/fr?op=buy'));
        $this->expectException(\InvalidArgumentException::class);
        $host->absolute('//evil.example/x');
    }

    public function testJsonLdEncodesBreakoutCharactersAndOmitsAbsentValues(): void
    {
        $json = SeoJsonLd::encode(['name' => '</script><img src=x onerror=alert(1)> & \' "', 'absent' => null, 'blank' => '', 'list' => [], 'nested' => ['a' => null, 'b' => 0, 'c' => '0.000'], 'zero' => 0]);

        foreach (['<', '>', '&', "'"] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $json);
        }
        $decoded = json_decode($json, true, 16, \JSON_THROW_ON_ERROR);
        self::assertSame('</script><img src=x onerror=alert(1)> & \' "', $decoded['name']);
        self::assertSame(['name', 'nested', 'zero'], array_keys($decoded));
        self::assertSame(['b' => 0, 'c' => '0.000'], $decoded['nested'], 'zero values are real values, kept');
    }

    /**
     * @return iterable<int, array{string, bool}>
     */
    public static function paths(): iterable
    {
        yield ['/fr/login', true];
        yield ['/ar/account', true];
        yield ['/en/account/security/totp/start', true];
        yield ['/fr/my-listings/new', true];
        yield ['/fr/admin', true];
        yield ['/fr/admin/users', true];
        yield ['/fr/organization/members', true];
        yield ['/fr/listings/map.json', true];
        yield ['/fr/listings/ref/EM-2026-000001', true];
        yield ['/fr/search/suggest', true];
        yield ['/logout', true];
        yield ['/_error/404', true];
        yield ['/fr', false];
        yield ['/fr/listings', false];
        yield ['/fr/listings/EM-2026-000001-villa', false];
        yield ['/fr/listings/mapx.json', false];
        yield ['/fr/cities/tunis-ville', false];
        yield ['/fr/agencies/loginagency', false];
        yield ['/fr/accounting', false];
        yield ['/sitemap.xml', false];
        yield ['/robots.txt', false];
        yield ['/media/abc/large', false];
    }

    #[DataProvider('paths')]
    public function testPrivatePathDetection(string $path, bool $private): void
    {
        self::assertSame($private, RobotsTagSubscriber::isPrivate($path), $path);
    }
}
