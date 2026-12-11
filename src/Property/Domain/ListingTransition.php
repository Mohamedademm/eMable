<?php

declare(strict_types=1);

namespace App\Property\Domain;

use App\Identity\Domain\Permission;

/**
 * Transitions du cycle de vie (cahier §5.1) : SOURCE UNIQUE de verite des etats de depart,
 * de l'etat d'arrivee, de la permission requise et du caractere "systeme".
 *
 * La valeur est le nom stable de la transition (audit "property.listing.<valeur>", historique).
 * Tout nouvel etat ou transition se declare ICI et nulle part ailleurs.
 */
enum ListingTransition: string
{
    case Submit = 'submit';
    case StartModeration = 'start_moderation';
    case Publish = 'publish';
    case RequestCorrection = 'request_correction';
    case Reject = 'reject';
    case Resubmit = 'resubmit';
    case Suspend = 'suspend';
    case Reactivate = 'reactivate';
    case Reserve = 'reserve';
    case ReleaseReservation = 'release_reservation';
    case CancelReservation = 'cancel_reservation';
    case MarkSold = 'mark_sold';
    case MarkRented = 'mark_rented';
    case Expire = 'expire';
    case Renew = 'renew';
    case Archive = 'archive';
    case Restore = 'restore';
    case Delete = 'delete';

    /**
     * @return list<ListingStatus> etats depuis lesquels la transition est permise
     */
    public function sources(): array
    {
        return match ($this) {
            self::Submit, self::Delete => [ListingStatus::Draft],
            self::StartModeration => [ListingStatus::Submitted],
            self::Publish, self::RequestCorrection => [ListingStatus::InModeration],
            self::Reject => [ListingStatus::Submitted, ListingStatus::InModeration],
            self::Resubmit => [ListingStatus::NeedsCorrection],
            self::Suspend, self::Reserve, self::Expire => [ListingStatus::Published],
            self::Reactivate => [ListingStatus::Suspended],
            self::ReleaseReservation, self::CancelReservation => [ListingStatus::Reserved],
            self::MarkSold, self::MarkRented => [ListingStatus::Published, ListingStatus::Reserved],
            self::Renew => [ListingStatus::Expired],
            self::Archive => [
                ListingStatus::NeedsCorrection, ListingStatus::Rejected, ListingStatus::Published,
                ListingStatus::Suspended, ListingStatus::Expired, ListingStatus::Sold,
                ListingStatus::Rented, ListingStatus::Cancelled,
            ],
            self::Restore => [ListingStatus::Archived],
        };
    }

    public function target(): ListingStatus
    {
        return match ($this) {
            self::Submit, self::Resubmit, self::Renew => ListingStatus::Submitted,
            self::StartModeration => ListingStatus::InModeration,
            self::Publish, self::Reactivate, self::ReleaseReservation => ListingStatus::Published,
            self::RequestCorrection => ListingStatus::NeedsCorrection,
            self::Reject => ListingStatus::Rejected,
            self::Suspend => ListingStatus::Suspended,
            self::Reserve => ListingStatus::Reserved,
            self::CancelReservation => ListingStatus::Cancelled,
            self::MarkSold => ListingStatus::Sold,
            self::MarkRented => ListingStatus::Rented,
            self::Expire => ListingStatus::Expired,
            self::Archive => ListingStatus::Archived,
            self::Restore => ListingStatus::Draft,
            self::Delete => ListingStatus::Deleted,
        };
    }

    /**
     * Permission verifiee par ListingVoter (cle de RoleCatalog) :
     * - moderation (plateforme) : listing.moderate ;
     * - demande de publication / expiration manuelle : listing.publish (manager d'agence ; le particulier est proprietaire) ;
     * - vie courante de l'annonce (reservation, vente, location) : listing.update ;
     * - retrait du catalogue (archive, restauration, suppression du brouillon) : listing.delete.
     */
    public function requiredPermission(): Permission
    {
        return match ($this) {
            self::StartModeration, self::Publish, self::RequestCorrection, self::Reject,
            self::Suspend, self::Reactivate => Permission::ListingModerate,
            self::Submit, self::Resubmit, self::Renew, self::Expire => Permission::ListingPublish,
            self::Reserve, self::ReleaseReservation, self::CancelReservation,
            self::MarkSold, self::MarkRented => Permission::ListingUpdate,
            self::Archive, self::Restore, self::Delete => Permission::ListingDelete,
        };
    }

    /**
     * Executable sans utilisateur (controle automatique a la reception, tache d'expiration).
     */
    public function isSystemAllowed(): bool
    {
        return self::StartModeration === $this || self::Expire === $this;
    }

    /**
     * Une decision defavorable doit etre motivee (motif affiche a l'auteur, cahier §4.5).
     */
    public function requiresReason(): bool
    {
        return \in_array($this, [self::RequestCorrection, self::Reject, self::Suspend], true);
    }

    /**
     * Soumission : controle d'exhaustivite et de doublons avant d'entrer dans la file de moderation.
     */
    public function isSubmission(): bool
    {
        return \in_array($this, [self::Submit, self::Resubmit, self::Renew], true);
    }

    public function auditAction(): string
    {
        return 'property.listing.'.$this->value;
    }
}
