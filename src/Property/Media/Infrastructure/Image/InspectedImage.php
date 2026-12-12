<?php

declare(strict_types=1);

namespace App\Property\Media\Infrastructure\Image;

/**
 * Resultat du controle d'un fichier envoye : type reel et dimensions lus dans l'en-tete (sans decoder l'image).
 */
final readonly class InspectedImage
{
    public function __construct(
        public string $mimeType,
        public int $width,
        public int $height,
    ) {
    }
}
