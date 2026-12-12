<?php

declare(strict_types=1);

namespace App\Property\Media\Domain;

use App\Shared\Domain\DomainError;

/**
 * Erreurs metier des medias. Le code (getErrorCode) est la cle de traduction a afficher ;
 * ne jamais afficher getMessage() a l'utilisateur.
 */
final class MediaError extends DomainError
{
    public static function empty(): self
    {
        return new self('property.media.empty', 'The uploaded file is empty.');
    }

    public static function tooLarge(): self
    {
        return new self('property.media.too_large', \sprintf('The file exceeds %d bytes.', MediaPolicy::MAX_BYTES), ['max_bytes' => MediaPolicy::MAX_BYTES]);
    }

    public static function typeNotAllowed(): self
    {
        return new self('property.media.type_not_allowed', 'The real type of the file is not an allowed image type.', ['allowed' => implode(',', array_keys(MediaPolicy::ALLOWED_TYPES))]);
    }

    public static function unreadable(): self
    {
        return new self('property.media.unreadable', 'The image is damaged or cannot be decoded.');
    }

    public static function dimensionsTooLarge(): self
    {
        return new self('property.media.dimensions_too_large', 'The image dimensions exceed the allowed limits.', ['max_side' => MediaPolicy::MAX_SIDE, 'max_pixels' => MediaPolicy::MAX_PIXELS]);
    }

    public static function limitReached(): self
    {
        return new self('property.media.limit_reached', \sprintf('A listing holds at most %d photos.', MediaPolicy::MAX_PER_LISTING), ['max' => MediaPolicy::MAX_PER_LISTING]);
    }

    public static function locked(string $status): self
    {
        return new self('property.media.locked', \sprintf('Photos cannot be changed in status "%s".', $status), ['status' => $status]);
    }

    public static function notFound(): self
    {
        return new self('property.media.not_found', 'Unknown photo for this listing.');
    }

    public static function orderInvalid(): self
    {
        return new self('property.media.order_invalid', 'The new order must list every photo of the listing exactly once.');
    }

    public static function captionInvalid(): self
    {
        return new self('property.media.caption_invalid', 'The caption is too long, contains control characters or an external link.', ['max' => MediaPolicy::CAPTION_MAX]);
    }

    public static function storageFailed(): self
    {
        return new self('property.media.storage_failed', 'The file could not be stored.');
    }
}
