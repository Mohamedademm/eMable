<?php

declare(strict_types=1);

namespace App\Property\Media\Application;

/**
 * Message asynchrone : produire les miniatures d'une photo. Ne porte que l'identifiant (jamais de contenu).
 */
final readonly class GenerateThumbnails
{
    public function __construct(public string $mediaId)
    {
    }
}
