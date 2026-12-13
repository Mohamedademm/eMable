<?php

declare(strict_types=1);

namespace App\Admin\Moderation\Ui;

use App\Property\Domain\Listing;
use App\Property\Domain\ListingStatusHistory;
use App\Property\Media\Domain\ListingMedia;

/**
 * Donnees de la fiche de revue d'une annonce (lecture seule) : l'annonce, ses photos, les controles automatiques
 * (completude, liens externes, doublons probables), l'historique des decisions et les actions possibles.
 */
final readonly class ReviewSheet
{
    /**
     * @param list<ListingMedia>         $media
     * @param list<string>               $missingFields champs incomplets (hors liens externes)
     * @param list<Listing>              $duplicates    autres annonces actives du meme proprietaire, meme empreinte
     * @param list<ListingStatusHistory> $history
     * @param list<ModerationAction>     $actions       decisions permises dans l'etat actuel
     */
    public function __construct(
        public Listing $listing,
        public array $media,
        public array $missingFields,
        public bool $externalLinks,
        public array $duplicates,
        public array $history,
        public array $actions,
    ) {
    }

    public function isComplete(): bool
    {
        return [] === $this->missingFields && !$this->externalLinks;
    }
}
