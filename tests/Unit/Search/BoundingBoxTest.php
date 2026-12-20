<?php

declare(strict_types=1);

namespace App\Tests\Unit\Search;

use App\Search\Domain\BoundingBox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BoundingBoxTest extends TestCase
{
    public function testAValidBoxIsParsedAndPrintedCanonically(): void
    {
        $box = BoundingBox::tryParse(' 10.0 , 36.5,10.5, 37 ');

        self::assertNotNull($box);
        self::assertSame(10.0, $box->west);
        self::assertSame(36.5, $box->south);
        self::assertSame('10,36.5,10.5,37', $box->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'three values' => ['10,36,11'];
        yield 'five values' => ['10,36,11,37,1'];
        yield 'not a number' => ['a,b,c,d'];
        yield 'NaN' => ['NaN,36,11,37'];
        yield 'exponent' => ['1e999,36,11,37'];
        yield 'infinite' => ['10,-INF,11,37'];
        yield 'inverted' => ['11,36,10,37'];
        yield 'empty box' => ['10,36,10,37'];
        yield 'flat' => ['10,36,11,36'];
        yield 'latitude out of range' => ['10,36,11,91'];
        yield 'longitude out of range' => ['-181,36,11,37'];
        yield 'huge' => ['-180,-90,180,90'];
        yield 'too long' => [str_repeat('1', 200)];
    }

    #[DataProvider('invalid')]
    public function testAnInvalidBoxIsRejectedNotCorrected(string $input): void
    {
        self::assertNull(BoundingBox::tryParse($input));
    }
}
