<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain;

use App\Shared\Domain\Money\Money;
use App\Shared\Domain\Money\MoneyError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testTndUsesMillimes(): void
    {
        $money = Money::fromDecimal('1250.5', 'TND');

        self::assertSame(1_250_500, $money->amount);
        self::assertSame('TND', $money->currency);
        self::assertSame(3, Money::fractionDigits('TND'));
        self::assertSame('1250.500', $money->toDecimalString());
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function decimalProvider(): iterable
    {
        yield 'integer' => ['42', 'TND', 42_000];
        yield 'millimes' => ['0.005', 'TND', 5];
        yield 'negative' => ['-0.005', 'TND', -5];
        yield 'leading zeros' => ['007.10', 'EUR', 710];
        yield 'zero' => ['0.000', 'TND', 0];
        yield 'jpy no decimals' => ['100', 'JPY', 100];
    }

    #[DataProvider('decimalProvider')]
    public function testFromDecimal(string $decimal, string $currency, int $expected): void
    {
        self::assertSame($expected, Money::fromDecimal($decimal, $currency)->amount);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidDecimalProvider(): iterable
    {
        yield 'too many decimals (no silent rounding)' => ['1.0005', 'TND'];
        yield 'decimals on JPY' => ['1.5', 'JPY'];
        yield 'float notation' => ['1e3', 'TND'];
        yield 'comma' => ['12,5', 'TND'];
        yield 'spaces' => [' 1', 'TND'];
        yield 'empty' => ['', 'TND'];
        yield 'trailing newline' => ["1\n", 'TND'];
    }

    #[DataProvider('invalidDecimalProvider')]
    public function testFromDecimalRejectsInvalidInput(string $decimal, string $currency): void
    {
        $this->expectException(MoneyError::class);
        Money::fromDecimal($decimal, $currency);
    }

    public function testInvalidAmountCarriesErrorCode(): void
    {
        try {
            Money::fromDecimal('abc', 'TND');
            self::fail('MoneyError expected');
        } catch (MoneyError $e) {
            self::assertSame('money.invalid_amount', $e->getErrorCode());
        }
    }

    public function testUnknownCurrencyIsRejected(): void
    {
        $this->expectException(MoneyError::class);
        Money::of(100, 'tnd');
    }

    public function testFromDecimalDetectsOverflow(): void
    {
        $this->expectException(MoneyError::class);
        Money::fromDecimal('9223372036854775.808', 'TND');
    }

    public function testFromDecimalAcceptsIntMax(): void
    {
        self::assertSame(\PHP_INT_MAX, Money::fromDecimal('9223372036854775.807', 'TND')->amount);
    }

    public function testIntMinIsRejectedSoNegateIsSafe(): void
    {
        $this->expectException(MoneyError::class);
        Money::of(\PHP_INT_MIN, 'TND');
    }

    public function testAddAndSubtract(): void
    {
        $a = Money::of(1_500, 'TND');
        $b = Money::of(250, 'TND');

        self::assertSame(1_750, $a->add($b)->amount);
        self::assertSame(1_250, $a->subtract($b)->amount);
        self::assertSame(1_500, $a->amount, 'immutability');
    }

    public function testCurrencyMismatchIsRejected(): void
    {
        $this->expectException(MoneyError::class);
        Money::of(1, 'TND')->add(Money::of(1, 'EUR'));
    }

    public function testAdditionOverflowIsRejected(): void
    {
        $this->expectException(MoneyError::class);
        Money::of(\PHP_INT_MAX, 'TND')->add(Money::of(1, 'TND'));
    }

    public function testMultiplicationOverflowIsRejected(): void
    {
        $this->expectException(MoneyError::class);
        Money::of(\PHP_INT_MAX, 'TND')->multiply(2);
    }

    public function testMultiplyAndNegate(): void
    {
        self::assertSame(-3_000, Money::of(1_000, 'TND')->multiply(3)->negate()->amount);
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function basisPointsProvider(): iterable
    {
        yield '2.5 % commission' => [1_000_000, 250, 25_000];
        yield 'half up' => [1, 5_000, 1];
        yield 'half away from zero (negative)' => [-1, 5_000, -1];
        yield 'below half' => [3, 1_666, 0];
        yield 'zero rate' => [123, 0, 0];
    }

    #[DataProvider('basisPointsProvider')]
    public function testApplyBasisPointsRoundsWithoutFloat(int $amount, int $basisPoints, int $expected): void
    {
        self::assertSame($expected, Money::of($amount, 'TND')->applyBasisPoints($basisPoints)->amount);
    }

    public function testAllocateNeverLosesAUnit(): void
    {
        $shares = Money::of(100, 'TND')->allocate(1, 1, 1);

        self::assertSame([34, 33, 33], array_map(static fn (Money $m): int => $m->amount, $shares));
    }

    public function testAllocateNegativeAmount(): void
    {
        $shares = Money::of(-100, 'TND')->allocate(1, 1, 1);

        self::assertSame([-34, -33, -33], array_map(static fn (Money $m): int => $m->amount, $shares));
    }

    public function testAllocateSkipsZeroRatios(): void
    {
        $shares = Money::of(5, 'TND')->allocate(0, 1, 1);

        self::assertSame([0, 3, 2], array_map(static fn (Money $m): int => $m->amount, $shares));
    }

    public function testAllocateRejectsInvalidRatios(): void
    {
        $this->expectException(MoneyError::class);
        Money::of(100, 'TND')->allocate(0, 0);
    }

    public function testAllocateRejectsNegativeRatio(): void
    {
        $this->expectException(MoneyError::class);
        Money::of(100, 'TND')->allocate(2, -1);
    }

    public function testComparisons(): void
    {
        $small = Money::of(1, 'TND');
        $big = Money::of(2, 'TND');

        self::assertTrue($big->greaterThan($small));
        self::assertTrue($small->lessThan($big));
        self::assertSame(0, $small->compare(Money::of(1, 'TND')));
        self::assertTrue($small->equals(Money::of(1, 'TND')));
        self::assertFalse($small->equals(Money::of(1, 'EUR')));
        self::assertTrue(Money::zero('TND')->isZero());
        self::assertTrue($big->isPositive());
        self::assertTrue($big->negate()->isNegative());
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function formatProvider(): iterable
    {
        yield 'tnd' => [1_250_500, 'TND', '1250.500'];
        yield 'millime' => [5, 'TND', '0.005'];
        yield 'negative millime' => [-5, 'TND', '-0.005'];
        yield 'eur cents' => [7, 'EUR', '0.07'];
        yield 'jpy' => [100, 'JPY', '100'];
        yield 'int max' => [\PHP_INT_MAX, 'TND', '9223372036854775.807'];
    }

    #[DataProvider('formatProvider')]
    public function testToDecimalString(int $amount, string $currency, string $expected): void
    {
        self::assertSame($expected, Money::of($amount, $currency)->toDecimalString());
    }
}
