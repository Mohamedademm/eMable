<?php

declare(strict_types=1);

namespace App\Shared\Domain\Money;

/**
 * Montant monetaire immuable (D11) : entier dans la plus petite unite de la devise
 * (millimes pour le TND, 3 decimales) + code ISO 4217. Jamais de float :
 * conversions depuis/vers des chaines decimales, operations entieres verifiees
 * (depassement => MoneyError::overflow).
 *
 * Invariant : PHP_INT_MIN est exclu pour que negate()/abs restent surs.
 */
final readonly class Money
{
    /**
     * Devises acceptees et nombre de decimales (ISO 4217). Liste fermee volontairement :
     * ajouter une devise = decision explicite.
     */
    public const FRACTION_DIGITS = [
        'TND' => 3,
        'LYD' => 3,
        'KWD' => 3,
        'BHD' => 3,
        'OMR' => 3,
        'JOD' => 3,
        'EUR' => 2,
        'USD' => 2,
        'GBP' => 2,
        'CHF' => 2,
        'CAD' => 2,
        'MAD' => 2,
        'DZD' => 2,
        'EGP' => 2,
        'SAR' => 2,
        'AED' => 2,
        'QAR' => 2,
        'JPY' => 0,
    ];

    private const BASIS_POINTS = 10_000;

    private function __construct(
        public int $amount,
        public string $currency,
    ) {
    }

    /**
     * @param int $minorAmount montant dans la plus petite unite (ex. millimes)
     */
    public static function of(int $minorAmount, string $currency): self
    {
        if (\PHP_INT_MIN === $minorAmount) {
            throw MoneyError::overflow();
        }

        return new self($minorAmount, self::assertCurrency($currency));
    }

    public static function zero(string $currency): self
    {
        return self::of(0, $currency);
    }

    /**
     * "1250.500" TND => 1250500 millimes. Refuse plus de decimales que la devise
     * n'en autorise (aucun arrondi silencieux).
     */
    public static function fromDecimal(string $decimal, string $currency): self
    {
        $currency = self::assertCurrency($currency);
        $digits = self::FRACTION_DIGITS[$currency];

        if (1 !== preg_match('/^(-)?(\d+)(?:\.(\d+))?$/D', $decimal, $m)) {
            throw MoneyError::invalidAmount($decimal);
        }

        $negative = '-' === $m[1];
        $fraction = $m[3] ?? '';
        if (\strlen($fraction) > $digits) {
            throw MoneyError::invalidAmount($decimal);
        }

        $minor = ltrim($m[2].str_pad($fraction, $digits, '0'), '0');
        if ('' === $minor) {
            return new self(0, $currency);
        }

        $max = (string) \PHP_INT_MAX;
        if (\strlen($minor) > \strlen($max) || (\strlen($minor) === \strlen($max) && strcmp($minor, $max) > 0)) {
            throw MoneyError::overflow();
        }

        $value = (int) $minor;

        return new self($negative ? -$value : $value, $currency);
    }

    public static function fractionDigits(string $currency): int
    {
        return self::FRACTION_DIGITS[self::assertCurrency($currency)];
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self(self::checked($this->amount + $other->amount), $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self(self::checked($this->amount - $other->amount), $this->currency);
    }

    public function multiply(int $factor): self
    {
        return new self(self::checked($this->amount * $factor), $this->currency);
    }

    public function negate(): self
    {
        return new self(-$this->amount, $this->currency);
    }

    /**
     * Applique un taux en points de base (1 % = 100 pb), arrondi au plus proche,
     * demi-unite eloignee de zero. Ex. commission 2,5 % => applyBasisPoints(250).
     */
    public function applyBasisPoints(int $basisPoints): self
    {
        $product = self::checked($this->amount * $basisPoints);
        $quotient = intdiv($product, self::BASIS_POINTS);
        $remainder = $product % self::BASIS_POINTS;

        if (abs($remainder) * 2 >= self::BASIS_POINTS) {
            $quotient += $product < 0 ? -1 : 1;
        }

        return new self($quotient, $this->currency);
    }

    /**
     * Repartit le montant selon des ratios entiers sans perdre ni creer d'unite :
     * la somme des parts vaut toujours le montant initial.
     *
     * @return list<self>
     */
    public function allocate(int ...$ratios): array
    {
        $total = 0;
        foreach ($ratios as $ratio) {
            if ($ratio < 0) {
                throw MoneyError::invalidRatios();
            }
            $total = self::checked($total + $ratio);
        }
        if (0 === $total) {
            throw MoneyError::invalidRatios();
        }

        $shares = [];
        $allocated = 0;
        foreach ($ratios as $ratio) {
            $share = intdiv(self::checked($this->amount * $ratio), $total);
            $shares[] = $share;
            $allocated += $share;
        }

        $remainder = $this->amount - $allocated;
        $step = $remainder < 0 ? -1 : 1;
        $count = \count($shares);
        for ($i = 0; 0 !== $remainder; $i = ($i + 1) % $count) {
            if (0 === $ratios[$i]) {
                continue;
            }
            $shares[$i] += $step;
            $remainder -= $step;
        }

        $result = [];
        foreach ($shares as $share) {
            $result[] = new self($share, $this->currency);
        }

        return $result;
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->amount === $other->amount;
    }

    /**
     * @return int -1, 0 ou 1
     */
    public function compare(self $other): int
    {
        $this->assertSameCurrency($other);

        return $this->amount <=> $other->amount;
    }

    public function greaterThan(self $other): bool
    {
        return 1 === $this->compare($other);
    }

    public function lessThan(self $other): bool
    {
        return -1 === $this->compare($other);
    }

    public function isZero(): bool
    {
        return 0 === $this->amount;
    }

    public function isPositive(): bool
    {
        return $this->amount > 0;
    }

    public function isNegative(): bool
    {
        return $this->amount < 0;
    }

    /**
     * 1250500 TND => "1250.500" (pour l'affichage, passer par le formateur Intl).
     */
    public function toDecimalString(): string
    {
        $digits = self::FRACTION_DIGITS[$this->currency];
        $absolute = (string) abs($this->amount);
        $sign = $this->amount < 0 ? '-' : '';

        if (0 === $digits) {
            return $sign.$absolute;
        }

        $absolute = str_pad($absolute, $digits + 1, '0', \STR_PAD_LEFT);

        return $sign.substr($absolute, 0, -$digits).'.'.substr($absolute, -$digits);
    }

    private static function assertCurrency(string $currency): string
    {
        if (!\array_key_exists($currency, self::FRACTION_DIGITS)) {
            throw MoneyError::unknownCurrency($currency);
        }

        return $currency;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw MoneyError::currencyMismatch($this->currency, $other->currency);
        }
    }

    /**
     * En PHP, un depassement d'entier produit un float : on le refuse.
     */
    private static function checked(int|float $value): int
    {
        if (!\is_int($value) || \PHP_INT_MIN === $value) {
            throw MoneyError::overflow();
        }

        return $value;
    }
}
