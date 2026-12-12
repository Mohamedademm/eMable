<?php

declare(strict_types=1);

namespace App\Property\Ui\Twig;

use App\Property\Domain\Price;
use App\Property\Domain\PriceMode;
use App\Shared\Domain\Money\Money;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Affichage du prix d'une annonce dans la langue de la requete : jamais de montant brut, jamais de texte en dur.
 * (le montant est stocke en plus petite unite entiere, D11 ; il est converti ici UNIQUEMENT pour l'affichage.).
 */
final class ListingExtension extends AbstractExtension
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function getFilters(): array
    {
        return [new TwigFilter('listing_price', $this->price(...))];
    }

    public function price(Price $price): string
    {
        if (PriceMode::Free === $price->mode) {
            return $this->translator->trans('listing.price_free');
        }
        if (PriceMode::OnRequest === $price->mode || null === $price->money) {
            return $this->translator->trans('listing.price_on_request');
        }

        $amount = $price->money->amount / (10 ** Money::FRACTION_DIGITS[$price->money->currency]);
        $key = null === $price->period ? 'listing.price' : 'listing.price_per.'.$price->period->value;

        return $this->translator->trans($key, ['amount' => $amount]);
    }
}
