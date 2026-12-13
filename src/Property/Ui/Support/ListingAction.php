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
 * Les six dernieres sont les actions du proprietaire sur une annonce publiee (L3-m, OwnerListingActions).
 */
enum ListingAction: string
{
    case Submit = 'submit';
    case Archive = 'archive';
    case Delete = 'delete';
    case Restore = 'restore';
    case Duplicate = 'duplicate';
    case Reserve = 'reserve';
    case ReleaseReservation = 'release_reservation';
    case CancelReservation = 'cancel_reservation';
    case MarkSold = 'mark_sold';
    case MarkRented = 'mark_rented';
    case Renew = 'renew';

    /** Motif d'URL (route). */
    public const URL_REQUIREMENT = 'submit|archive|delete|restore|duplicate|reserve|release_reservation|cancel_reservation|mark_sold|mark_rented|renew';

    /**
     * Actions du proprietaire sur annonce publiee (L3-m), dans l'ordre d'affichage.
     *
     * @return list<self>
     */
    public static function ownerLifecycle(): array
    {
        return [self::Reserve, self::ReleaseReservation, self::MarkSold, self::MarkRented, self::CancelReservation, self::Renew];
    }

    public function isOwnerLifecycle(): bool
    {
        return \in_array($this, self::ownerLifecycle(), true);
    }

    /**
     * Demande confirmation (controleur Stimulus "confirm", message property.my.confirm.<valeur>) : archiver, annuler
     * un brouillon, et les actions d'issue de l'annonce (vendue, louee, reservation annulee).
     */
    public function needsConfirmation(): bool
    {
        return \in_array($this, [self::Archive, self::Delete, self::MarkSold, self::MarkRented, self::CancelReservation], true);
    }

    public function permission(): Permission
    {
        return match ($this) {
            self::Submit, self::Renew => Permission::ListingPublish,
            self::Archive, self::Delete, self::Restore => Permission::ListingDelete,
            self::Duplicate => Permission::ListingCreate,
            self::Reserve, self::ReleaseReservation, self::CancelReservation, self::MarkSold, self::MarkRented => Permission::ListingUpdate,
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
            self::Reserve => ListingTransition::Reserve,
            self::ReleaseReservation => ListingTransition::ReleaseReservation,
            self::CancelReservation => ListingTransition::CancelReservation,
            self::MarkSold => ListingTransition::MarkSold,
            self::MarkRented => ListingTransition::MarkRented,
            self::Renew => ListingTransition::Renew,
        };
    }

    public function csrfTokenId(string $listingId): string
    {
        return 'listing_'.$this->value.'_'.$listingId;
    }
}
