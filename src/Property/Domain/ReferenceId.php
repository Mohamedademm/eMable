<?php

declare(strict_types=1);

namespace App\Property\Domain;

use Symfony\Component\Uid\Uuid;

/**
 * Identifiant DETERMINISTE (UUID v5) des donnees de referentiel : le meme code donne le meme identifiant
 * dans tous les environnements, ce qui rend le chargement initial idempotent (ON CONFLICT) et les references stables.
 */
final class ReferenceId
{
    private const NAMESPACE = '3f1d6a52-8b0e-4c47-9a53-2d7e1b9c40aa';

    public static function for(string $kind, string $code): Uuid
    {
        return Uuid::v5(Uuid::fromString(self::NAMESPACE), $kind.':'.$code);
    }
}
