<?php

declare(strict_types=1);

namespace App\Property\Domain;

/**
 * Etats du cycle de vie d'une annonce (cahier §5.1). La valeur est stockee en base
 * (CHECK listing_status_valid) et sert de cle de traduction "listing.status.<valeur>".
 */
enum ListingStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case InModeration = 'in_moderation';
    case NeedsCorrection = 'needs_correction';
    case Rejected = 'rejected';
    case Published = 'published';
    case Reserved = 'reserved';
    case Sold = 'sold';
    case Rented = 'rented';
    case Suspended = 'suspended';
    case Expired = 'expired';
    case Archived = 'archived';
    case Deleted = 'deleted';
    case Cancelled = 'cancelled';

    /**
     * Etats qui occupent l'emplacement "une annonce active par (bien, operation)" :
     * contrainte unique partielle uniq_listing_active_per_operation (les etats finaux ou retires la liberent).
     *
     * @return list<self>
     */
    public static function activeSlot(): array
    {
        return [self::Draft, self::Submitted, self::InModeration, self::NeedsCorrection, self::Published, self::Reserved, self::Suspended];
    }

    public function occupiesActiveSlot(): bool
    {
        return \in_array($this, self::activeSlot(), true);
    }

    /**
     * Visible du public (fiche accessible) : publiee ou reservee (affichee comme telle).
     */
    public function isPubliclyVisible(): bool
    {
        return self::Published === $this || self::Reserved === $this;
    }

    /**
     * Retournee par les recherches de biens "disponibles" : publiee uniquement.
     * Reservee, vendue, louee, expiree... sont exclues (cahier §6).
     */
    public function isAvailable(): bool
    {
        return self::Published === $this;
    }

    /**
     * Titre/description/bien modifiables par l'auteur : uniquement avant controle ou apres demande de correction.
     */
    public function isContentEditable(): bool
    {
        return self::Draft === $this || self::NeedsCorrection === $this;
    }

    /**
     * Le prix peut changer (et est alors historise) tant que l'annonce vit : brouillon, correction, publiee, reservee.
     */
    public function isPriceEditable(): bool
    {
        return \in_array($this, [self::Draft, self::NeedsCorrection, self::Published, self::Reserved], true);
    }

    /**
     * Les brouillons et annonces supprimees ne sont jamais montres a un moderateur.
     */
    public function isVisibleToModerators(): bool
    {
        return self::Draft !== $this && self::Deleted !== $this;
    }
}
