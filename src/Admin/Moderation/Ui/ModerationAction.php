<?php

declare(strict_types=1);

namespace App\Admin\Moderation\Ui;

use App\Property\Domain\ListingTransition;

/**
 * Actions de l'ecran de moderation (L3-a) : chacune correspond a UNE transition du cycle de vie et a UNE methode de
 * ListingModerationService (seule porte d'ecriture). La valeur est le segment d'URL de la route POST.
 */
enum ModerationAction: string
{
    case TakeOver = 'take_over';
    case Publish = 'publish';
    case RequestCorrection = 'request_correction';
    case Reject = 'reject';
    case Suspend = 'suspend';
    case Reactivate = 'reactivate';

    public function transition(): ListingTransition
    {
        return match ($this) {
            self::TakeOver => ListingTransition::StartModeration,
            self::Publish => ListingTransition::Publish,
            self::RequestCorrection => ListingTransition::RequestCorrection,
            self::Reject => ListingTransition::Reject,
            self::Suspend => ListingTransition::Suspend,
            self::Reactivate => ListingTransition::Reactivate,
        };
    }

    public function needsReason(): bool
    {
        return $this->transition()->requiresReason();
    }

    /** Jeton CSRF PROPRE a l'action ET a l'annonce (un jeton de "Publier" ne vaut jamais pour "Rejeter" ni pour une autre annonce). */
    public function csrfTokenId(string $listingId): string
    {
        return 'moderation_'.$this->value.'_'.$listingId;
    }

    /** Actions de decision (pas la prise en charge) : apres elles on retourne a la file. */
    public function isDecision(): bool
    {
        return self::TakeOver !== $this;
    }
}
