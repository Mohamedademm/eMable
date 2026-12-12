<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

use App\Identity\Domain\Permission;
use App\Property\Domain\ListingStatus;
use App\Property\Domain\ListingTransition;

/**
 * Actions POST de "Mes annonces" et du recapitulatif. La valeur est le segment d'URL (/my-listings/{id}/{action}),
 * le suffixe du jeton CSRF et la cle de traduction (property.my.action.<valeur>).
 * Chacune correspond a UNE transition du cycle de vie (sauf la duplication, qui cree un nouveau brouillon).
 */
enum ListingAction: string
{
    case Submit = 'submit';
    case Archive = 'archive';
    case Delete = 'delete';
    case Restore = 'restore';
    case Duplicate = 'duplicate';

    /** Motif d'URL (route). */
    public const URL_REQUIREMENT = 'submit|archive|delete|restore|duplicate';

    public function permission(): Permission
    {
        return match ($this) {
            self::Submit => Permission::ListingPublish,
            self::Archive, self::Delete, self::Restore => Permission::ListingDelete,
            self::Duplicate => Permission::ListingCreate,
        };
    }

    /**
     * Transition appliquee (null pour la duplication). Soumettre = "soumettre" depuis un brouillon,
     * "resoumettre" depuis une annonce a corriger.
     */
    public function transition(ListingStatus $from): ?ListingTransition
    {
        return match ($this) {
            self::Submit => ListingStatus::NeedsCorrection === $from ? ListingTransition::Resubmit : ListingTransition::Submit,
            self::Archive => ListingTransition::Archive,
            self::Delete => ListingTransition::Delete,
            self::Restore => ListingTransition::Restore,
            self::Duplicate => null,
        };
    }

    public function csrfTokenId(string $listingId): string
    {
        return 'listing_'.$this->value.'_'.$listingId;
    }
}
