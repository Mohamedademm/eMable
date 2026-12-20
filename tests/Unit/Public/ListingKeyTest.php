<?php

declare(strict_types=1);

namespace App\Tests\Unit\Public;

use App\Controller\Public\Support\ListingKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListingKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function keys(): iterable
    {
        yield 'reference only' => ['EM-2026-000001', 'EM-2026-000001'];
        yield 'with slug' => ['EM-2026-000001-bel-appartement', 'EM-2026-000001'];
        yield 'lowercase' => ['em-2026-000001-bel', 'EM-2026-000001'];
        yield 'CRLF in the slug is ignored' => ["EM-2026-000001-a\r\nSet-Cookie: x=1", 'EM-2026-000001'];
        yield 'html in the slug is ignored' => ['EM-2026-000001-<script>alert(1)</script>', 'EM-2026-000001'];
        yield 'NUL in the slug is ignored' => ["EM-2026-000001-\0", 'EM-2026-000001'];
        yield 'extra digits are not a reference' => ['EM-2026-0000011', null];
        yield 'short reference' => ['EM-26-1', null];
        yield 'prefix with garbage before' => ['x-EM-2026-000001', null];
        yield 'reference after a newline' => ["foo\nEM-2026-000001", null];
        yield 'empty' => ['', null];
        yield 'too long' => ['EM-2026-000001-'.str_repeat('a', 300), null];
        yield 'map.json is not a listing' => ['map.json', null];
    }

    #[DataProvider('keys')]
    public function testOnlyAStrictReferenceIsExtracted(string $key, ?string $expected): void
    {
        self::assertSame($expected, ListingKey::reference($key));
    }
}
