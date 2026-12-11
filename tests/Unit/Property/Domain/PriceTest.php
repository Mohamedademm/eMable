<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Domain;

use App\Property\Domain\Exception\PropertyError;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\PriceMode;
use App\Property\Domain\RentPeriod;
use App\Shared\Domain\Money\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PriceTest extends TestCase
{
    public function testFixedPriceKeepsAmountCurrencyAndPeriod(): void
    {
        $price = Price::fixed(Money::of(900_000, 'TND'), RentPeriod::Month);

        self::assertSame(PriceMode::Fixed, $price->mode);
        self::assertSame(900_000, $price->amount());
        self::assertSame('TND', $price->currency());
        self::assertSame(RentPeriod::Month, $price->period);
    }

    #[DataProvider('incoherentParts')]
    public function testIncoherentPartsAreRefused(PriceMode $mode, ?int $amount, ?string $currency, ?RentPeriod $period): void
    {
        try {
            Price::fromParts($mode, $amount, $currency, $period);
            self::fail('This price is incoherent and must be refused.');
        } catch (PropertyError $e) {
            self::assertSame('property.price.invalid', $e->getErrorCode());
        }
    }

    /**
     * @return iterable<string, array{PriceMode, ?int, ?string, ?RentPeriod}>
     */
    public static function incoherentParts(): iterable
    {
        yield 'fixed without amount' => [PriceMode::Fixed, null, 'TND', null];
        yield 'fixed without currency' => [PriceMode::Fixed, 1000, null, null];
        yield 'fixed with zero amount' => [PriceMode::Fixed, 0, 'TND', null];
        yield 'fixed with negative amount' => [PriceMode::Fixed, -5, 'TND', null];
        yield 'free with an amount' => [PriceMode::Free, 1000, 'TND', null];
        yield 'free with a currency only' => [PriceMode::Free, null, 'TND', null];
        yield 'on request with an amount' => [PriceMode::OnRequest, 1000, 'TND', null];
        yield 'on request with a period' => [PriceMode::OnRequest, null, null, RentPeriod::Month];
    }

    public function testFreeAndOnRequestAreExplicitAndCarryNoAmount(): void
    {
        foreach ([Price::free(), Price::onRequest()] as $price) {
            self::assertNull($price->amount());
            self::assertNull($price->currency());
            self::assertNull($price->period);
        }
        self::assertSame(PriceMode::Free, Price::free()->mode);
        self::assertSame(PriceMode::OnRequest, Price::onRequest()->mode);
        self::assertFalse(Price::free()->equals(Price::onRequest()));
    }

    public function testASalePriceCannotHaveAPeriodAndAFixedRentNeedsOne(): void
    {
        $this->expectCode('property.price.invalid', static fn () => Price::fixed(Money::of(1000, 'TND'), RentPeriod::Month)->assertCompatibleWith(Operation::Sale));
        $this->expectCode('property.price.invalid', static fn () => Price::fixed(Money::of(1000, 'TND'))->assertCompatibleWith(Operation::Rent));

        Price::fixed(Money::of(1000, 'TND'))->assertCompatibleWith(Operation::Sale);
        Price::fixed(Money::of(1000, 'TND'), RentPeriod::Day)->assertCompatibleWith(Operation::Rent);
        Price::onRequest()->assertCompatibleWith(Operation::Rent);
        Price::free()->assertCompatibleWith(Operation::Sale);
        $this->addToAssertionCount(4);
    }

    public function testEqualityComparesModeAmountCurrencyAndPeriod(): void
    {
        $a = Price::fixed(Money::of(1000, 'TND'), RentPeriod::Month);

        self::assertTrue($a->equals(Price::fixed(Money::of(1000, 'TND'), RentPeriod::Month)));
        self::assertFalse($a->equals(Price::fixed(Money::of(1001, 'TND'), RentPeriod::Month)));
        self::assertFalse($a->equals(Price::fixed(Money::of(1000, 'EUR'), RentPeriod::Month)));
        self::assertFalse($a->equals(Price::fixed(Money::of(1000, 'TND'), RentPeriod::Year)));
        self::assertFalse($a->equals(Price::free()));
    }

    private function expectCode(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Expected '.$code);
        } catch (PropertyError $e) {
            self::assertSame($code, $e->getErrorCode());
        }
    }
}
