<?php

declare(strict_types=1);

namespace App\Property\Domain\Exception;

use App\Shared\Domain\DomainError;

/**
 * Erreurs metier du module Property. Le code (getErrorCode) est la cle de traduction a afficher ;
 * ne jamais afficher getMessage() a l'utilisateur.
 */
final class PropertyError extends DomainError
{
    public static function transitionForbidden(string $from, string $transition): self
    {
        return new self('property.listing.transition_forbidden', \sprintf('Transition "%s" is not allowed from status "%s".', $transition, $from), ['from' => $from, 'transition' => $transition]);
    }

    public static function reasonRequired(string $transition): self
    {
        return new self('property.listing.reason_required', \sprintf('Transition "%s" needs a reason.', $transition), ['transition' => $transition]);
    }

    public static function operationMismatch(string $transition, string $operation): self
    {
        return new self('property.listing.operation_mismatch', \sprintf('Transition "%s" does not apply to a "%s" listing.', $transition, $operation), ['transition' => $transition, 'operation' => $operation]);
    }

    public static function actorRequired(string $transition): self
    {
        return new self('property.listing.actor_required', \sprintf('Transition "%s" needs an authenticated actor.', $transition), ['transition' => $transition]);
    }

    public static function contentLocked(string $status): self
    {
        return new self('property.listing.content_locked', \sprintf('Content cannot be edited in status "%s".', $status), ['status' => $status]);
    }

    public static function priceLocked(string $status): self
    {
        return new self('property.listing.price_locked', \sprintf('Price cannot be changed in status "%s".', $status), ['status' => $status]);
    }

    public static function invalidPrice(string $detail): self
    {
        return new self('property.price.invalid', 'Incoherent price: '.$detail);
    }

    public static function invalidText(string $field): self
    {
        return new self('property.listing.text_invalid', \sprintf('Invalid text for "%s".', $field), ['field' => $field]);
    }

    public static function invalidCoordinates(): self
    {
        return new self('property.location.invalid_coordinates', 'Latitude/longitude must both be set and within range.');
    }

    public static function districtOutsideCity(): self
    {
        return new self('property.location.district_outside_city', 'The district does not belong to the selected city.');
    }

    public static function invalidDetail(string $field): self
    {
        return new self('property.detail.invalid', \sprintf('Invalid value for "%s".', $field), ['field' => $field]);
    }

    public static function incomplete(string ...$fields): self
    {
        return new self('property.listing.incomplete', 'Listing is incomplete: '.implode(', ', $fields), ['fields' => implode(',', $fields)]);
    }

    public static function duplicate(): self
    {
        return new self('property.listing.duplicate', 'An identical active listing already exists for this owner.');
    }

    public static function activeListingExists(string $operation): self
    {
        return new self('property.listing.active_exists', \sprintf('The property already has an active "%s" listing.', $operation), ['operation' => $operation]);
    }

    public static function concurrentModification(): self
    {
        return new self('property.listing.concurrent_modification', 'The listing was modified by someone else; reload and retry.');
    }

    public static function unknownReference(string $kind, string $code): self
    {
        return new self('property.reference.unknown', \sprintf('Unknown %s "%s".', $kind, $code), ['kind' => $kind, 'code' => $code]);
    }
}
