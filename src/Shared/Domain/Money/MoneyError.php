<?php

declare(strict_types=1);

namespace App\Shared\Domain\Money;

use App\Shared\Domain\DomainError;

final class MoneyError extends DomainError
{
    public static function unknownCurrency(string $currency): self
    {
        return new self('money.unknown_currency', \sprintf('Unknown or unsupported ISO 4217 currency "%s".', $currency), ['currency' => $currency]);
    }

    public static function currencyMismatch(string $left, string $right): self
    {
        return new self('money.currency_mismatch', \sprintf('Currency mismatch: %s vs %s.', $left, $right), ['left' => $left, 'right' => $right]);
    }

    public static function overflow(): self
    {
        return new self('money.overflow', 'Integer overflow in money operation.');
    }

    public static function invalidAmount(string $amount): self
    {
        return new self('money.invalid_amount', 'Invalid decimal amount.', ['amount' => $amount]);
    }

    public static function invalidRatios(): self
    {
        return new self('money.invalid_ratios', 'Allocation ratios must be non-negative integers with a positive sum.');
    }
}
