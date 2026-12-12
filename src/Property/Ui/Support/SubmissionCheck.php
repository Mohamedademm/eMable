<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

use App\Property\Application\ListingTransitionService;
use App\Property\Domain\Listing;
use App\Property\Infrastructure\Doctrine\Repository\ListingRepository;

/**
 * Controle avant soumission (cahier §5.4 etape 2, §6) : exhaustivite (une cle de champ par manque, y compris
 * "au moins une photo" et "pas de lien externe") et doublons (L2-h). Lecture seule : ne change aucun etat.
 *
 * La regle d'exhaustivite (dont "au moins un media") vit UNE seule fois, dans ListingTransitionService, qui
 * l'applique aussi a la soumission : ce controle l'affiche sans la reecrire.
 */
final class SubmissionCheck
{
    public function __construct(
        private readonly ListingRepository $listings,
        private readonly ListingTransitionService $transitions,
    ) {
    }

    public function inspect(Listing $listing): SubmissionReport
    {
        $missing = $this->transitions->missingForSubmission($listing);

        // L'empreinte est derivee de l'etat courant (bien + prix) : la recalculer est idempotent.
        $listing->refreshFingerprint();

        return new SubmissionReport($missing, $this->listings->findActiveDuplicatesOf($listing));
    }
}
