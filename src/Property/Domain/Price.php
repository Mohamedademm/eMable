<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Property\Domain\Exception\PropertyError;
use App\Shared\Domain\Money\Money;

/**
 * Prix coherent d'une annonce (L2-f, cahier §6). Valide au niveau domaine ICI et au niveau base
 * (CHECK listing_price_coherent) : memes regles aux deux endroits.
 *
 * - fixed      : montant > 0 + devise, et periode obligatoire pour une location ;
 * - on_request : ni montant, ni devise, ni periode ;
 * - free       : ni montant, ni devise, ni periode.
 * Une vente n'a jamais de periode.
 */
final readonly class Price
{
    private function __construct(
        public PriceMode $mode,
        public ?Money $money,
        public ?RentPeriod $period,
    ) {
    }

    public static function fixed(Money $money, ?RentPeriod $period = null): self
    {
        if (!$money->isPositive()) {
            throw PropertyError::invalidPrice('a fixed price must be strictly positive');
        }

        return new self(PriceMode::Fixed, $money, $period);
    }

    public static function onRequest(): self
    {
        return new self(PriceMode::OnRequest, null, null);
    }

    public static function free(): self
    {
        return new self(PriceMode::Free, null, null);
    }

    /**
     * Reconstitue un prix depuis les colonnes de la base (ou un formulaire) en reappliquant les regles.
     */
    public static function fromParts(PriceMode $mode, ?int $amount, ?string $currency, ?RentPeriod $period): self
    {
        if (PriceMode::Fixed === $mode) {
            if (null === $amount || null === $currency) {
                throw PropertyError::invalidPrice('a fixed price needs an amount and a currency');
            }

            return self::fixed(Money::of($amount, $currency), $period);
        }

        if (null !== $amount || null !== $currency || null !== $period) {
            throw PropertyError::invalidPrice('only a fixed price carries an amount, a currency or a period');
        }

        return PriceMode::Free === $mode ? self::free() : self::onRequest();
    }

    /**
     * A appeler a la creation et a chaque changement de prix ou d'operation.
     */
    public function assertCompatibleWith(Operation $operation): void
    {
        if (Operation::Sale === $operation && null !== $this->period) {
            throw PropertyError::invalidPrice('a sale price has no rent period');
        }
        if (Operation::Rent === $operation && PriceMode::Fixed === $this->mode && null === $this->period) {
            throw PropertyError::invalidPrice('a fixed rent needs a period');
        }
    }

    public function equals(self $other): bool
    {
        return $this->mode === $other->mode
            && $this->period === $other->period
            && (null === $this->money ? null === $other->money : (null !== $other->money && $this->money->equals($other->money)));
    }

    public function amount(): ?int
    {
        return $this->money?->amount;
    }

    public function currency(): ?string
    {
        return $this->money?->currency;
    }
}
