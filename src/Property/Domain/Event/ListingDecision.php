<?php

declare(strict_types=1);

namespace App\Property\Domain\Event;

use App\Property\Domain\ListingTransition;

/**
 * Decision de moderation notifiee au proprietaire (L3-d) : publiee, correction demandee, rejetee, suspendue.
 * La valeur sert de suffixe aux cles de traduction ("email.moderation.<valeur>.*") et au type de notification.
 */
enum ListingDecision: string
{
    case Published = 'published';
    case CorrectionRequested = 'correction_requested';
    case Rejected = 'rejected';
    case Suspended = 'suspended';

    /**
     * Les autres transitions (prise en charge, reactivation, cycle de vie du proprietaire) ne sont pas des decisions notifiees.
     */
    public static function fromTransition(ListingTransition $transition): ?self
    {
        return match ($transition) {
            ListingTransition::Publish => self::Published,
            ListingTransition::RequestCorrection => self::CorrectionRequested,
            ListingTransition::Reject => self::Rejected,
            ListingTransition::Suspend => self::Suspended,
            default => null,
        };
    }

    /**
     * Seules les decisions defavorables portent un motif.
     */
    public function carriesReason(): bool
    {
        return self::Published !== $this;
    }
}
