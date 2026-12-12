<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

use App\Property\Domain\Listing;
use App\Property\Media\Domain\ListingMedia;

/**
 * Une ligne de "Mes annonces" : l'annonce, sa photo principale et les actions PERMISES a l'utilisateur
 * (etat du cycle de vie ET droit du Voter) : la page n'affiche que ce que le serveur accepterait.
 */
final readonly class ListingRow
{
    /**
     * @param list<string> $actions valeurs de ListingAction
     */
    public function __construct(
        public Listing $listing,
        public ?ListingMedia $primaryPhoto,
        public array $actions,
        public bool $canEdit,
    ) {
    }

    public function can(string $action): bool
    {
        return \in_array($action, $this->actions, true);
    }
}
