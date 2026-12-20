<?php

declare(strict_types=1);

namespace App\Identity\Application;

/** Logo range dans le stockage des medias : cle opaque produite par l'application et type reel du fichier. */
final readonly class StoredLogo
{
    public function __construct(
        public string $key,
        public string $mimeType,
    ) {
    }
}
