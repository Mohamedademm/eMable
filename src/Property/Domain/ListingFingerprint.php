<?php

declare(strict_types=1);

namespace App\Property\Domain;

/**
 * Empreinte de detection de doublons (L2-h) : type + quartier (a defaut ville) + surface arrondie a 5 m2
 * + operation + prix. Deux annonces de meme empreinte chez le meme proprietaire sont des doublons probables.
 */
final class ListingFingerprint
{
    private const AREA_STEP = 5;

    public static function compute(Property $property, Operation $operation, Price $price): string
    {
        $area = $property->getLivingArea() ?? $property->getLandArea() ?? 0;
        $place = $property->getDistrict()?->getId() ?? $property->getCity()->getId();

        return hash('sha256', implode('|', [
            $property->getType()->getCode(),
            $place->toRfc4122(),
            (string) (int) (round($area / self::AREA_STEP) * self::AREA_STEP),
            $operation->value,
            $price->mode->value,
            (string) ($price->amount() ?? ''),
            $price->currency() ?? '',
            $price->period->value ?? '',
        ]));
    }
}
