<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Property\Domain\Exception\PropertyError;

/**
 * Caracteristiques physiques d'un bien (surfaces en m2, nombre de pieces...). Tout est optionnel
 * pour un brouillon ; la completude est verifiee a la soumission (ListingCompleteness).
 */
final readonly class PropertyDetails
{
    public function __construct(
        public ?int $livingArea = null,
        public ?int $landArea = null,
        public ?int $rooms = null,
        public ?int $bedrooms = null,
        public ?int $bathrooms = null,
        public ?int $floor = null,
        public ?int $yearBuilt = null,
        public bool $newBuild = false,
    ) {
        self::assertRange('livingArea', $livingArea, 1, 1_000_000);
        self::assertRange('landArea', $landArea, 1, 100_000_000);
        self::assertRange('rooms', $rooms, 0, 99);
        self::assertRange('bedrooms', $bedrooms, 0, 99);
        self::assertRange('bathrooms', $bathrooms, 0, 99);
        self::assertRange('floor', $floor, -5, 200);
        self::assertRange('yearBuilt', $yearBuilt, 1800, 2100);
    }

    private static function assertRange(string $field, ?int $value, int $min, int $max): void
    {
        if (null !== $value && ($value < $min || $value > $max)) {
            throw PropertyError::invalidDetail($field);
        }
    }
}
