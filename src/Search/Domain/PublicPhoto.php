<?php

declare(strict_types=1);

namespace App\Search\Domain;

/** Photo d'une annonce visible : identifiant du media (servi par la route `property_media`), legende (= alt) et dimensions (CLS). */
final readonly class PublicPhoto
{
    public function __construct(
        public string $id,
        public ?string $caption,
        public int $width,
        public int $height,
        public bool $primary,
    ) {
    }
}
