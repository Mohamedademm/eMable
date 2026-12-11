<?php

declare(strict_types=1);

namespace App\Identity\Domain;

use App\Identity\Domain\Exception\IdentityError;

/**
 * Normalisation unique des e-mails : trim + minuscules. Toutes les colonnes e-mail
 * stockent la forme normalisee, ce qui rend l'unicite insensible a la casse.
 */
final class EmailAddress
{
    public const MAX_LENGTH = 180;

    /**
     * @return non-empty-string
     */
    public static function normalize(string $email): string
    {
        $normalized = mb_strtolower(trim($email));

        if ('' === $normalized
            || mb_strlen($normalized) > self::MAX_LENGTH
            || false === filter_var($normalized, \FILTER_VALIDATE_EMAIL)
        ) {
            throw IdentityError::invalidEmail();
        }

        return $normalized;
    }
}
