<?php

declare(strict_types=1);

namespace App\Identity\Application;

use App\Shared\Domain\DomainError;

/** Erreurs du profil public d'agence (L4-j). Le code est une cle de traduction ; le message reste technique. */
final class OrganizationProfileError extends DomainError
{
    public static function descriptionTooLong(): self
    {
        return new self('identity.profile.description_too_long', 'The public description is too long.');
    }

    public static function areasTooLong(): self
    {
        return new self('identity.profile.areas_too_long', 'The served areas are too long.');
    }
}
