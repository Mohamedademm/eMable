<?php

declare(strict_types=1);

namespace App\Property\Media\Infrastructure\Image;

/**
 * Image re-encodee par GD : octets propres (aucune metadonnee d'origine), type et dimensions finaux.
 */
final readonly class ProcessedImage
{
    public function __construct(
        public string $bytes,
        public string $mimeType,
        public int $width,
        public int $height,
    ) {
    }
}
